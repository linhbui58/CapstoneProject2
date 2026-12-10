<?php
$pageTitle  = 'Flagged Transactions Review';
$activePage = 'flagged_transactions';
require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/verification_helper.php';
requireRole('manager');

$db  = getApplicationDB();
$uid = (int) $user['id'];
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$detailId = (int) ($_GET['id'] ?? 0);

// Handle Manager review decision (verify / reject) on a pending flagged transaction
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $postId    = (int) ($_POST['transaction_id'] ?? 0);
    if (!is_string($csrfToken) || !hash_equals($_SESSION['csrf_token'], $csrfToken)) {
        setFlash('danger', 'Invalid security token. Refresh the page and try again.');
        redirect(SITE_URL . '/manager/flagged_transactions.php' . ($postId > 0 ? '?id=' . $postId : ''));
    }

    $txn = fetchTransactionWithRisk($db, $postId);
    if (!$txn) {
        setFlash('danger', 'Transaction not found.');
        redirect(SITE_URL . '/manager/flagged_transactions.php');
    }

    $action = $_POST['action'] ?? '';
    $rejectionReason = is_string($_POST['rejection_reason'] ?? null) ? trim($_POST['rejection_reason']) : '';
    $managerNote = is_string($_POST['manager_note'] ?? null) ? trim($_POST['manager_note']) : '';
    $staffNotes = $managerNote !== '' ? 'Manager review: ' . $managerNote : 'Verified by Manager after risk review';
    $checklist = is_array($_POST['checklist'] ?? null) ? $_POST['checklist'] : [];

    $result = processTransactionVerification($db, $txn, $uid, $action, $rejectionReason, $staffNotes, $checklist);
    setFlash($result['flash_type'], $result['message']);
    redirect(SITE_URL . '/manager/flagged_transactions.php?id=' . $postId);
}

// ── Detail View ──────────────────────────────────────────
if ($detailId > 0) {
    $txn = fetchTransactionWithRisk($db, $detailId);
    if (!$txn) {
        setFlash('danger', 'Transaction not found.');
        redirect(SITE_URL . '/manager/flagged_transactions.php');
    }
    $risk = calculateTransactionRisk($txn);
    $history = fetchTransactionHistory($db, $detailId);
    $isAnon = !empty($txn['is_anonymous']);
    $donorName = $isAnon ? 'Anonymous Donor' : $txn['donor_name'];
    $donorEmail = $isAnon ? maskPrivateEmail($txn['donor_email']) : $txn['donor_email'];
    $status = $txn['verification_status'];
    $statusBadge = match ($status) {
        'verified' => ['#15803d', '#dcfce7', '#bbf7d0', 'Verified'],
        'rejected' => ['#991b1b', '#fee2e2', '#fecaca', 'Rejected'],
        default    => ['#854d0e', '#fef9c3', '#fde68a', 'Pending Verification'],
    };
    ?>
    <div style="display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:20px;gap:16px;flex-wrap:wrap;">
        <div>
            <h1 style="font-size:1.25rem;font-weight:700;color:#0f172a;margin:0 0 4px;">
                <i class="bi bi-shield-exclamation me-2" style="color:<?= $risk['color'] ?>;"></i>
                Transaction Risk Review · <code>TX-<?= str_pad((string) $txn['id'], 4, '0', STR_PAD_LEFT) ?></code>
            </h1>
            <p style="color:#64748b;font-size:.79rem;margin:0;">Inspect flagged signals and verification history. Risk assessment is advisory only.</p>
        </div>
        <a href="<?= SITE_URL ?>/manager/flagged_transactions.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Back to Flagged List
        </a>
    </div>

    <div class="row g-4">
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm mb-3" style="border-left:4px solid <?= $risk['color'] ?> !important;">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span style="font-weight:800;color:<?= $risk['color'] ?>;">
                            <?= htmlspecialchars($risk['level'], ENT_QUOTES, 'UTF-8') ?> Risk · <?= (int) $risk['score'] ?>/100
                        </span>
                        <span class="badge" style="background:<?= $statusBadge[1] ?>;color:<?= $statusBadge[0] ?>;border:1px solid <?= $statusBadge[2] ?>;">
                            <?= htmlspecialchars($statusBadge[3], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>
                    <?php if (!empty($risk['signals'])): ?>
                        <ul class="mb-2 ps-3 small text-secondary">
                            <?php foreach ($risk['signals'] as $sig): ?>
                                <li><strong><?= htmlspecialchars($sig['label'], ENT_QUOTES, 'UTF-8') ?> (+<?= (int) $sig['points'] ?>):</strong> <?= htmlspecialchars($sig['detail'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="small text-muted mb-2"><?= htmlspecialchars($risk['reasons'][0], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                    <div class="small text-muted"><?= htmlspecialchars($risk['advisory_note'], ENT_QUOTES, 'UTF-8') ?></div>
                </div>
            </div>

            <div class="card border-0 shadow-sm mb-3">
                <div class="card-header bg-white fw-semibold">Transaction &amp; Donor Details</div>
                <div class="card-body">
                    <div class="row g-3 small">
                        <div class="col-sm-6">
                            <div class="text-muted">Donor</div>
                            <div class="fw-semibold"><?= htmlspecialchars($donorName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                            <div class="text-muted"><?= htmlspecialchars($donorEmail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                        </div>
                        <div class="col-sm-6">
                            <div class="text-muted">Campaign</div>
                            <div class="fw-semibold"><?= htmlspecialchars($txn['campaign_title'] ?? 'General Donation', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                        </div>
                        <div class="col-sm-4">
                            <div class="text-muted">Donation Amount</div>
                            <div class="fw-bold text-success"><?= formatCurrency($txn['amount']) ?></div>
                        </div>
                        <div class="col-sm-4">
                            <div class="text-muted">Amount Transferred</div>
                            <div class="fw-semibold"><?= $txn['amount_transferred'] !== null ? formatCurrency($txn['amount_transferred']) : 'Not recorded' ?></div>
                        </div>
                        <div class="col-sm-4">
                            <div class="text-muted">Reference Code</div>
                            <code><?= htmlspecialchars($txn['reference_code'] ?: 'N/A', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></code>
                        </div>
                        <div class="col-sm-4">
                            <div class="text-muted">Channel / Provider</div>
                            <div class="fw-semibold"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', (string) $txn['channel'])) . ' (' . strtoupper((string) ($txn['payment_provider'] ?? 'legacy')) . ')', ENT_QUOTES, 'UTF-8') ?></div>
                        </div>
                        <div class="col-sm-4">
                            <div class="text-muted">Bank / Account</div>
                            <div class="fw-semibold"><?= htmlspecialchars(($txn['bank_name'] ?: '—') . ' / ' . ($txn['account_number'] ?: '—'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                        </div>
                        <div class="col-sm-4">
                            <div class="text-muted">Submitted</div>
                            <div class="fw-semibold"><?= formatDateTime($txn['created_at']) ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-semibold">Verification History</div>
                <div class="list-group list-group-flush">
                    <?php if (empty($history)): ?>
                        <div class="list-group-item text-muted small">No verification history recorded yet.</div>
                    <?php else: foreach ($history as $h): ?>
                        <div class="list-group-item">
                            <div class="d-flex justify-content-between">
                                <strong class="small"><?= htmlspecialchars(ucfirst($h['action']), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($h['staff_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong>
                                <span class="text-muted small"><?= formatDateTime($h['created_at']) ?></span>
                            </div>
                            <?php if (!empty($h['notes'])): ?>
                                <div class="small text-secondary mt-1"><?= htmlspecialchars($h['notes'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-semibold">Manager Decision</div>
                <div class="card-body">
                    <?php if ($status !== 'pending_verification'): ?>
                        <div class="alert alert-secondary mb-0">
                            This transaction is already <strong><?= htmlspecialchars($statusBadge[3], ENT_QUOTES, 'UTF-8') ?></strong>.
                            <?php if (!empty($txn['verified_by_name'])): ?>
                                Processed by <?= htmlspecialchars($txn['verified_by_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> on <?= formatDateTime($txn['verified_at']) ?>.
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="alert alert-warning py-2 small">
                            Human authorization required. Approving updates verified campaign totals and donor records; rejecting requires a reason sent to the donor.
                        </div>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="transaction_id" value="<?= (int) $txn['id'] ?>">
                            <fieldset class="mb-3">
                                <legend class="form-label small fw-semibold">Review all five criteria before approving</legend>
                                <?php foreach ([
                                    'amount_match' => 'Donation amount matches transferred amount',
                                    'ref_code_valid' => 'Reference code is valid and not duplicated',
                                    'donor_info' => 'Donor information has been reviewed',
                                    'txn_date_valid' => 'Transaction date is valid',
                                    'channel_match' => 'Payment channel matches recorded payment information',
                                ] as $key => $label): ?>
                                    <label class="form-check small mb-1">
                                        <input class="form-check-input" type="checkbox" name="checklist[<?= $key ?>]" value="1">
                                        <span class="form-check-label"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                            <div class="mb-3">
                                <label class="form-label small fw-semibold" for="manager_note">Manager Audit Note (optional for Verify)</label>
                                <input class="form-control form-control-sm" id="manager_note" name="manager_note" maxlength="500"
                                       placeholder="e.g., Bank statement verified with Finance team">
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-semibold text-danger" for="rejection_reason">Rejection Reason (required if Rejecting)</label>
                                <textarea class="form-control form-control-sm" id="rejection_reason" name="rejection_reason" rows="3" maxlength="1000"
                                          placeholder="Explain why this flagged transaction is rejected..."></textarea>
                            </div>
                            <div class="d-flex gap-2">
                                <button type="submit" name="action" value="verified" class="btn btn-success flex-fill"
                                        onclick="return confirm('Confirm VERIFY this flagged transaction?')">
                                    <i class="bi bi-check-circle me-1"></i>Verify &amp; Record
                                </button>
                                <button type="submit" name="action" value="rejected" class="btn btn-outline-danger flex-fill"
                                        onclick="return confirm('Confirm REJECT this flagged transaction?')">
                                    <i class="bi bi-x-circle me-1"></i>Reject
                                </button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
    require_once dirname(__DIR__) . '/includes/footer.php';
    exit;
}

// ── List View ────────────────────────────────────────────
$riskFilter = strtolower(trim((string) ($_GET['risk'] ?? 'flagged')));
if (!in_array($riskFilter, ['flagged', 'high', 'medium', 'all'], true)) {
    $riskFilter = 'flagged';
}
$statusFilter = trim((string) ($_GET['status'] ?? 'pending_verification'));
if (!in_array($statusFilter, ['all', 'pending_verification', 'verified', 'rejected'], true)) {
    $statusFilter = 'pending_verification';
}

$whereSql = $statusFilter !== 'all' ? 'WHERE t.verification_status = ?' : '';
$stmt = $db->prepare("
    SELECT t.*, d.amount, d.channel, d.payment_provider, d.is_anonymous,
           d.created_at AS donation_date, d.id AS donation_id,
           u.name AS donor_name, u.email AS donor_email,
           c.title AS campaign_title,
           " . transactionRiskSelectFields() . "
    FROM transactions t
    JOIN donations d ON t.donation_id = d.id
    JOIN users u ON d.donor_id = u.id
    LEFT JOIN campaigns c ON d.campaign_id = c.id
    $whereSql
    ORDER BY t.created_at DESC
");
if (!$stmt) {
    throw new RuntimeException('Unable to prepare flagged transactions query: ' . $db->error);
}
if ($statusFilter !== 'all') {
    $stmt->bind_param('s', $statusFilter);
}
$stmt->execute();
$fetchedRows = stmtFetchAllAssoc($stmt);
$stmt->close();

$items = [];
$counts = ['high' => 0, 'medium' => 0, 'low' => 0];
foreach ($fetchedRows as $row) {
    $risk = calculateTransactionRisk($row);
    $row['_risk'] = $risk;
    $lvl = strtolower($risk['level']);
    if (isset($counts[$lvl])) {
        $counts[$lvl]++;
    }
    $include = match ($riskFilter) {
        'high'    => $lvl === 'high',
        'medium'  => $lvl === 'medium',
        'all'     => true,
        default   => in_array($lvl, ['high', 'medium'], true),
    };
    if ($include) {
        $items[] = $row;
    }
}

usort($items, static fn(array $a, array $b): int => $b['_risk']['score'] <=> $a['_risk']['score']);
?>

<div style="display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:20px;gap:16px;flex-wrap:wrap;">
    <div>
        <h1 style="font-size:1.25rem;font-weight:700;color:#0f172a;margin:0 0 3px;display:flex;align-items:center;gap:9px;">
            <i class="bi bi-shield-exclamation" style="color:#dc2626;font-size:1rem;"></i>Flagged Transactions Review
        </h1>
        <p style="color:#64748b;font-size:.79rem;margin:0;">
            Advisory AI/rules risk screening for Manager oversight. Risk scores never auto-approve or auto-reject donations.
        </p>
    </div>
    <a href="<?= SITE_URL ?>/manager/donations.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-cash-stack me-1"></i>All Donations
    </a>
</div>

<div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-bottom:18px;">
    <div style="background:#fee2e2;border:1px solid #fecaca;border-radius:12px;padding:14px 16px;">
        <div style="font-size:1.4rem;font-weight:800;color:#991b1b;"><?= $counts['high'] ?></div>
        <div style="font-size:.72rem;font-weight:700;color:#991b1b;text-transform:uppercase;">High Risk (≥60)</div>
    </div>
    <div style="background:#fef9c3;border:1px solid #fde68a;border-radius:12px;padding:14px 16px;">
        <div style="font-size:1.4rem;font-weight:800;color:#854d0e;"><?= $counts['medium'] ?></div>
        <div style="font-size:.72rem;font-weight:700;color:#854d0e;text-transform:uppercase;">Medium Risk (25–59)</div>
    </div>
    <div style="background:#dcfce7;border:1px solid #bbf7d0;border-radius:12px;padding:14px 16px;">
        <div style="font-size:1.4rem;font-weight:800;color:#15803d;"><?= $counts['low'] ?></div>
        <div style="font-size:.72rem;font-weight:700;color:#15803d;text-transform:uppercase;">Low Risk (&lt;25)</div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2 py-3">
        <div class="d-flex flex-wrap gap-2">
            <?php foreach ([
                'flagged' => 'Flagged (High + Medium)',
                'high'    => 'High Risk Only',
                'medium'  => 'Medium Risk Only',
                'all'     => 'All Risk Levels',
            ] as $key => $lbl): ?>
                <a href="?risk=<?= $key ?>&status=<?= urlencode($statusFilter) ?>"
                   class="btn btn-sm <?= $riskFilter === $key ? 'btn-dark' : 'btn-outline-secondary' ?>">
                    <?= $lbl ?>
                </a>
            <?php endforeach; ?>
        </div>
        <form method="GET" class="d-flex align-items-center gap-2">
            <input type="hidden" name="risk" value="<?= htmlspecialchars($riskFilter, ENT_QUOTES, 'UTF-8') ?>">
            <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="pending_verification" <?= $statusFilter === 'pending_verification' ? 'selected' : '' ?>>Pending Verification</option>
                <option value="verified" <?= $statusFilter === 'verified' ? 'selected' : '' ?>>Verified</option>
                <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
            </select>
        </form>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>TX ID</th>
                    <th>Donor</th>
                    <th>Campaign</th>
                    <th>Amount</th>
                    <th>Risk Score</th>
                    <th>Flagged Reasons</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($items)): ?>
                <tr>
                    <td colspan="8" class="text-center text-muted py-5">
                        <i class="bi bi-shield-check fs-2 d-block mb-2 text-success"></i>
                        No transactions match the selected risk and status filters.
                    </td>
                </tr>
            <?php else: foreach ($items as $t):
                $risk = $t['_risk'];
                $isAnon = !empty($t['is_anonymous']);
                $donorName = $isAnon ? 'Anonymous Donor' : $t['donor_name'];
            ?>
                <tr>
                    <td><code>TX-<?= str_pad((string) $t['id'], 4, '0', STR_PAD_LEFT) ?></code><br><small class="text-muted"><?= htmlspecialchars($t['reference_code'] ?: 'No Ref', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></small></td>
                    <td><?= htmlspecialchars($donorName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                    <td class="small"><?= htmlspecialchars($t['campaign_title'] ?? 'General Donation', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                    <td class="fw-bold text-success text-nowrap"><?= formatCurrency($t['amount']) ?></td>
                    <td class="text-nowrap">
                        <span class="badge" style="background:<?= $risk['background'] ?>;color:<?= $risk['color'] ?>;border:1px solid <?= $risk['border'] ?>;">
                            <?= htmlspecialchars($risk['level'], ENT_QUOTES, 'UTF-8') ?> · <?= (int) $risk['score'] ?>/100
                        </span>
                    </td>
                    <td class="small" style="max-width:300px;">
                        <ul class="mb-0 ps-3">
                            <?php foreach ($risk['reasons'] as $r): ?>
                                <li><?= htmlspecialchars($r, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </td>
                    <td class="small"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $t['verification_status'])), ENT_QUOTES, 'UTF-8') ?></td>
                    <td>
                        <a href="?id=<?= (int) $t['id'] ?>" class="btn btn-sm btn-outline-primary text-nowrap">
                            <i class="bi bi-search me-1"></i>Review
                        </a>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
