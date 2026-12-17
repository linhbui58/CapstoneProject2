<?php

/**
 * Shared SQL select expressions for transaction risk evaluation.
 * Requires aliases `t` (transactions) and `d` (donations) in the outer query.
 */
function transactionRiskSelectFields(): string
{
    return "
        (SELECT COUNT(*)
         FROM transactions other
         WHERE other.id <> t.id
           AND t.reference_code IS NOT NULL
           AND TRIM(t.reference_code) <> ''
           AND other.reference_code = t.reference_code) AS duplicate_reference_count,
        (SELECT COUNT(*)
         FROM transactions other
         JOIN donations other_donation ON other_donation.id = other.donation_id
         WHERE other.id <> t.id
           AND other_donation.donor_id = d.donor_id
           AND other_donation.amount = d.amount
           AND ABS(TIMESTAMPDIFF(MINUTE, other_donation.created_at, d.created_at)) <= 1440) AS same_donor_amount_24h_count,
        (SELECT COUNT(*)
         FROM transactions other
         JOIN donations other_donation ON other_donation.id = other.donation_id
         WHERE other.id <> t.id
           AND other_donation.donor_id = d.donor_id
           AND ABS(TIMESTAMPDIFF(MINUTE, other_donation.created_at, d.created_at)) <= 60) AS donor_1h_count,
        (SELECT AVG(vd.amount)
         FROM donations vd
         WHERE vd.donor_id = d.donor_id
           AND vd.id <> d.id
           AND vd.status = 'verified') AS donor_verified_avg
    ";
}

/**
 * Calculate an advisory risk score (0-100) and level (Low / Medium / High) for a transaction.
 * This the function only produces review signals; it never auto-approves or auto-rejects donations.
 */
function calculateTransactionRisk(array $transaction): array
{
    $score = 0;
    $reasons = [];
    $signals = [];

    $addSignal = static function (string $label, int $points, string $detail) use (&$score, &$reasons, &$signals): void {
        $score += $points;
        $reasons[] = $detail;
        $signals[] = [
            'label' => $label,
            'points' => $points,
            'detail' => $detail,
        ];
    };

    if ((int) ($transaction['duplicate_reference_count'] ?? 0) > 0) {
        $addSignal(
            'Duplicate Reference',
            60,
            'The reference code is also recorded on another transaction.'
        );
    }

    $donationAmount = $transaction['amount'] ?? null;
    $transferredAmount = $transaction['amount_transferred'] ?? null;
    if (is_numeric($donationAmount) && is_numeric($transferredAmount)
        && (int) round((float) $donationAmount * 100) !== (int) round((float) $transferredAmount * 100)) {
        $addSignal(
            'Amount Mismatch',
            50,
            'The transferred amount differs from the donation record.'
        );
    }

    if ((int) ($transaction['same_donor_amount_24h_count'] ?? 0) > 0) {
        $addSignal(
            'Potential Duplicate (24h)',
            25,
            'The same donor has another donation for this exact amount within 24 hours.'
        );
    }

    if ((int) ($transaction['donor_1h_count'] ?? 0) >= 2) {
        $addSignal(
            'Rapid Submission Burst',
            20,
            'The same donor submitted 3 or more transactions within a 60-minute window.'
        );
    }

    $channel = (string) ($transaction['channel'] ?? '');
    $referenceCode = trim((string) ($transaction['reference_code'] ?? ''));
    if (in_array($channel, ['bank_transfer', 'e_wallet'], true) && $referenceCode === '') {
        $addSignal(
            'Missing Reference Code',
            20,
            'No transfer reference code was provided for this bank transfer or e-wallet transaction.'
        );
    }

    $donorAvg = $transaction['donor_verified_avg'] ?? null;
    if (is_numeric($donationAmount) && is_numeric($donorAvg) && (float) $donorAvg > 0
        && (float) $donationAmount >= 5000000
        && (float) $donationAmount >= ((float) $donorAvg * 5)) {
        $addSignal(
            'Unusual Amount Spike',
            20,
            'Donation amount is at least 5x higher than this donor\'s historical verified average.'
        );
    }

    if (is_numeric($donationAmount) && (float) $donationAmount >= 50000000) {
        $addSignal(
            'High-Value Contribution',
            15,
            'Large contribution (50,000,000 VND or above); manual statement confirmation recommended.'
        );
    }

    $provider = (string) ($transaction['payment_provider'] ?? 'legacy');
    if (in_array($channel, ['bank_transfer', 'e_wallet'], true)
        && $provider === 'legacy'
        && ($transferredAmount === null || $transferredAmount === '')) {
        $addSignal(
            'Unconfirmed Transfer Amount',
            10,
            'Transferred amount has not been recorded on the transaction yet; verify against bank statement.'
        );
    }

    $score = min(100, $score);
    if ($score >= 60) {
        $level = 'High';
        $colors = ['#991b1b', '#fee2e2', '#fecaca'];
    } elseif ($score >= 25) {
        $level = 'Medium';
        $colors = ['#854d0e', '#fef9c3', '#fde68a'];
    } else {
        $level = 'Low';
        $colors = ['#15803d', '#dcfce7', '#bbf7d0'];
    }

    if ($reasons === []) {
        $reasons[] = 'No configured risk patterns were detected; this does not confirm the transaction is legitimate.';
    }

    return [
        'score' => $score,
        'level' => $level,
        'color' => $colors[0],
        'background' => $colors[1],
        'border' => $colors[2],
        'reasons' => $reasons,
        'signals' => $signals,
        'advisory_note' => 'Advisory signal only; authorized staff must review evidence and decide.',
    ];
}

/**
 * Count pending transactions currently flagged as Medium or High risk.
 */
function countPendingFlaggedTransactions(mysqli $db): int
{
    $sql = "SELECT t.id, t.reference_code, t.amount_transferred, d.amount, d.channel, d.payment_provider,
                   " . transactionRiskSelectFields() . "
            FROM transactions t
            JOIN donations d ON t.donation_id = d.id
            WHERE t.verification_status = 'pending_verification'";
    $result = $db->query($sql);
    if (!$result) {
        return 0;
    }

    $flagged = 0;
    while ($row = $result->fetch_assoc()) {
        $risk = calculateTransactionRisk($row);
        if (in_array($risk['level'], ['Medium', 'High'], true)) {
            $flagged++;
        }
    }

    return $flagged;
}

function maskPrivateEmail(?string $email): string
{
    $email = trim((string) $email);
    if ($email === '' || !str_contains($email, '@')) {
        return 'Private';
    }
    [$local, $domain] = explode('@', $email, 2);
    $visible = mb_substr($local, 0, min(2, mb_strlen($local, 'UTF-8')), 'UTF-8');
    return $visible . '***@' . $domain;
}

function maskPrivatePhone(?string $phone): string
{
    $phone = trim((string) $phone);
    if ($phone === '') {
        return '—';
    }
    $len = strlen($phone);
    if ($len <= 4) {
        return str_repeat('*', $len);
    }
    return str_repeat('*', $len - 4) . substr($phone, -4);
}
