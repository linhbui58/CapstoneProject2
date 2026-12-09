<?php

require_once __DIR__ . '/transaction_risk.php';
require_once __DIR__ . '/mail_helper.php';

/**
 * Fetch all rows as associative arrays from an executed mysqli_stmt
 * without requiring mysqlnd's get_result().
 */
function stmtFetchAllAssoc(mysqli_stmt $stmt): array
{
    if (method_exists($stmt, 'get_result')) {
        $result = $stmt->get_result();
        if ($result instanceof mysqli_result) {
            return $result->fetch_all(MYSQLI_ASSOC);
        }
    }

    $meta = $stmt->result_metadata();
    if (!$meta) {
        return [];
    }

    $row = [];
    $params = [];
    while ($field = $meta->fetch_field()) {
        $row[$field->name] = null;
        $params[] = &$row[$field->name];
    }
    $meta->free();

    if (!$stmt->bind_result(...$params)) {
        return [];
    }

    $rows = [];
    while ($stmt->fetch()) {
        $copy = [];
        foreach ($row as $key => $val) {
            $copy[$key] = $val;
        }
        $rows[] = $copy;
    }

    return $rows;
}

/**
 * Load a single transaction with donor, campaign, and risk signals using a prepared statement.
 */
function fetchTransactionWithRisk(mysqli $db, int $transactionId): ?array
{
    if ($transactionId <= 0) {
        return null;
    }

    $sql = "
        SELECT t.*, d.amount, d.channel, d.payment_provider, d.frequency, d.message, d.is_anonymous,
               d.created_at AS donation_date, d.id AS donation_id,
               d.donor_id, u.name AS donor_name, u.email AS donor_email, u.phone AS donor_phone,
               c.title AS campaign_title, c.id AS campaign_id,
               c.target_amount, c.raised_amount,
               verifier.name AS verified_by_name,
               " . transactionRiskSelectFields() . "
        FROM transactions t
        JOIN donations d ON t.donation_id = d.id
        JOIN users u ON d.donor_id = u.id
        LEFT JOIN campaigns c ON d.campaign_id = c.id
        LEFT JOIN users verifier ON t.verified_by = verifier.id
        WHERE t.id = ?
        LIMIT 1
    ";

    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare transaction lookup: ' . $db->error);
    }
    if (!$stmt->bind_param('i', $transactionId) || !$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to load transaction: ' . $error);
    }

    $rows = stmtFetchAllAssoc($stmt);
    $stmt->close();

    return $rows[0] ?? null;
}

/**
 * Load verification history for a transaction using a prepared statement.
 */
function fetchTransactionHistory(mysqli $db, int $transactionId): array
{
    $stmt = $db->prepare("
        SELECT vh.*, u.name AS staff_name, u.role AS staff_role
        FROM verification_history vh
        JOIN users u ON vh.performed_by = u.id
        WHERE vh.transaction_id = ?
        ORDER BY vh.created_at ASC
    ");
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare verification history lookup: ' . $db->error);
    }
    if (!$stmt->bind_param('i', $transactionId) || !$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to load verification history: ' . $error);
    }

    $rows = stmtFetchAllAssoc($stmt);
    $stmt->close();

    return $rows;
}

/**
 * Atomically verify or reject a pending transaction while preserving the
 * Donation -> Receive -> Verify -> Record workflow.
 */
function processTransactionVerification(
    mysqli $db,
    array $txn,
    int $staffUserId,
    string $action,
    string $rejectionReason = '',
    string $staffNotes = ''
): array {
    $transactionId = (int) ($txn['id'] ?? 0);
    if ($transactionId <= 0 || !in_array($action, ['verified', 'rejected'], true)) {
        return ['success' => false, 'flash_type' => 'danger', 'message' => 'Invalid verification action.'];
    }

    $rejectionReason = trim($rejectionReason);
    if ($action === 'rejected' && $rejectionReason === '') {
        return ['success' => false, 'flash_type' => 'danger', 'message' => 'A rejection reason is required.'];
    }

    if ($action === 'verified' && in_array($txn['channel'] ?? '', ['paypal', 'credit_card'], true)) {
        return [
            'success' => false,
            'flash_type' => 'danger',
            'message' => 'Gateway-processed donations can only be verified after their payment provider confirms payment.',
        ];
    }

    $transactionStarted = false;
    try {
        if (!$db->begin_transaction()) {
            throw new RuntimeException('Unable to start verification transaction: ' . $db->error);
        }
        $transactionStarted = true;

        $lock = $db->prepare('SELECT verification_status FROM transactions WHERE id = ? FOR UPDATE');
        if (!$lock || !$lock->bind_param('i', $transactionId) || !$lock->execute()) {
            throw new RuntimeException('Unable to lock transaction: ' . ($lock ? $lock->error : $db->error));
        }
        $lock->bind_result($lockedStatus);
        $lockFound = $lock->fetch();
        $lock->close();

        if (!$lockFound || $lockedStatus !== 'pending_verification') {
            $db->rollback();
            return ['success' => false, 'flash_type' => 'warning', 'message' => 'This transaction has already been processed.'];
        }

        $oldStatus = $lockedStatus;
        $newStatus = $action;
        $rejectionValue = $action === 'rejected' ? $rejectionReason : null;

        $txnUpdate = $db->prepare(
            "UPDATE transactions
             SET verification_status = ?, verified_by = ?, verified_at = NOW(), rejection_reason = ?
             WHERE id = ? AND verification_status = 'pending_verification'"
        );
        if (!$txnUpdate
            || !$txnUpdate->bind_param('sisi', $newStatus, $staffUserId, $rejectionValue, $transactionId)
            || !$txnUpdate->execute()
            || $txnUpdate->affected_rows !== 1) {
            throw new RuntimeException('Unable to update transaction: ' . ($txnUpdate ? $txnUpdate->error : $db->error));
        }
        $txnUpdate->close();

        $donationId = (int) $txn['donation_id'];
        $donUpdate = $db->prepare("UPDATE donations SET status = ? WHERE id = ? AND status = 'pending'");
        if (!$donUpdate
            || !$donUpdate->bind_param('si', $newStatus, $donationId)
            || !$donUpdate->execute()
            || $donUpdate->affected_rows !== 1) {
            throw new RuntimeException('Unable to update donation: ' . ($donUpdate ? $donUpdate->error : $db->error));
        }
        $donUpdate->close();

        $donationAmount = (float) $txn['amount'];
        $donorId = (int) $txn['donor_id'];

        if ($action === 'verified') {
            if (!empty($txn['campaign_id'])) {
                $campaignId = (int) $txn['campaign_id'];
                $campUpdate = $db->prepare('UPDATE campaigns SET raised_amount = raised_amount + ? WHERE id = ?');
                if (!$campUpdate || !$campUpdate->bind_param('di', $donationAmount, $campaignId) || !$campUpdate->execute()) {
                    throw new RuntimeException('Unable to update campaign total: ' . ($campUpdate ? $campUpdate->error : $db->error));
                }
                $campUpdate->close();
            }

            $profUpdate = $db->prepare('UPDATE donor_profiles SET total_donated = total_donated + ? WHERE user_id = ?');
            if (!$profUpdate || !$profUpdate->bind_param('di', $donationAmount, $donorId) || !$profUpdate->execute()) {
                throw new RuntimeException('Unable to update donor total: ' . ($profUpdate ? $profUpdate->error : $db->error));
            }
            $profUpdate->close();

            $donorFirst = explode(' ', (string) $txn['donor_name'])[0];
            $campaignName = !empty($txn['campaign_title']) ? (string) $txn['campaign_title'] : 'our fundraising campaign';
            $newRaised = (float) ($txn['raised_amount'] ?? 0) + $donationAmount;
            $targetAmount = (float) ($txn['target_amount'] ?? 0);
            $newPercent = $targetAmount > 0 ? round(($newRaised / $targetAmount) * 100, 1) : 0;

            if (!empty($txn['campaign_id']) && !empty($txn['campaign_title'])) {
                $notificationMessage = "Dear {$donorFirst}, your donation of " . formatCurrency($donationAmount)
                    . " to \"{$campaignName}\" has been verified and recorded. "
                    . "Thanks to supporters like you, this campaign has now reached {$newPercent}% of its fundraising goal. "
                    . 'Your generosity makes a real difference. Thank you!';
            } else {
                $notificationMessage = 'Dear ' . $donorFirst . ', your donation of ' . formatCurrency($donationAmount)
                    . ' has been verified and recorded successfully. Thank you for your generous contribution.';
            }
            $notificationType = 'confirmation';
            $flashMessage = 'Transaction verified successfully!';
        } else {
            $notificationMessage = 'Your donation of ' . formatCurrency($donationAmount) . ' was rejected. Reason: ' . $rejectionReason;
            $notificationType = 'rejection';
            $flashMessage = 'Transaction has been rejected.';
        }

        $historyNotes = $action === 'rejected'
            ? 'Rejection reason: ' . $rejectionReason
            : ($staffNotes !== '' ? $staffNotes : 'Transaction verified');
        $historyInsert = $db->prepare(
            'INSERT INTO verification_history (transaction_id, action, performed_by, old_status, new_status, notes)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        if (!$historyInsert
            || !$historyInsert->bind_param('isisss', $transactionId, $action, $staffUserId, $oldStatus, $newStatus, $historyNotes)
            || !$historyInsert->execute()) {
            throw new RuntimeException('Unable to save verification history: ' . ($historyInsert ? $historyInsert->error : $db->error));
        }
        $historyInsert->close();

        $notificationTitle = $action === 'verified' ? 'Donation Verified' : 'Donation Rejected';
        $notifInsert = $db->prepare('INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, ?)');
        if (!$notifInsert
            || !$notifInsert->bind_param('isss', $donorId, $notificationTitle, $notificationMessage, $notificationType)
            || !$notifInsert->execute()) {
            throw new RuntimeException('Unable to notify donor: ' . ($notifInsert ? $notifInsert->error : $db->error));
        }
        $notifInsert->close();

        if (!$db->commit()) {
            throw new RuntimeException('Unable to commit verification transaction: ' . $db->error);
        }
        $transactionStarted = false;

        $flashType = $action === 'verified' ? 'success' : 'warning';
        if ($action === 'verified') {
            if (!empty($txn['donor_email'])) {
                $safeCampaignTitle = !empty($txn['campaign_title']) ? (string) $txn['campaign_title'] : 'General Donation';
                $safeRefCode = !empty($txn['reference_code']) ? (string) $txn['reference_code'] : (string) $transactionId;

                if (!empty($txn['campaign_id'])) {
                    generateImpactSummary($db, $donorId, (int) $txn['campaign_id'], $donationAmount);
                }

                $emailSent = sendThankYouEmail(
                    (string) $txn['donor_email'],
                    (string) $txn['donor_name'],
                    $donationAmount,
                    $safeCampaignTitle,
                    $safeRefCode,
                    $donorId,
                    $transactionId
                );

                if (!$emailSent) {
                    $flashType = 'warning';
                    $flashMessage .= ' The donation was verified, but the email could not be sent (SMTP blocked or failed).';
                }
            } else {
                $flashType = 'warning';
                $flashMessage .= ' The donation was recorded, but the donor has no email address on file.';
            }
        }

        return ['success' => true, 'flash_type' => $flashType, 'message' => $flashMessage];
    } catch (Throwable $exception) {
        if ($transactionStarted) {
            $db->rollback();
        }
        error_log('Donation verification failed: ' . $exception->getMessage());
        return ['success' => false, 'flash_type' => 'danger', 'message' => 'Unable to process this transaction. Please try again.'];
    }
}
