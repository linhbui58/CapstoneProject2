<?php
$pageTitle  = 'Transaction Management';
$activePage = 'transactions';
require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/verification_helper.php';
requireRole('finance_staff');

$db = getApplicationDB();
$filter_status = trim((string) ($_GET['status'] ?? ''));
if (!in_array($filter_status, ['pending_verification', 'verified', 'rejected'], true)) {
    $filter_status = '';
}
$filter_risk = strtolower(trim((string) ($_GET['risk'] ?? '')));
if (!in_array($filter_risk, ['high', 'medium', 'low'], true)) {
    $filter_risk = '';
}
$search = trim((string) ($_GET['search'] ?? ''));

$where = [];
$types = '';
$params = [];

if ($filter_status !== '') {
    $where[] = 't.verification_status = ?';
    $types .= 's';
    $params[] = $filter_status;
}
if ($search !== '') {
    $where[] = '(t.reference_code LIKE ? OR u.name LIKE ? OR c.title LIKE ?)';
    $types .= 'sss';
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

$sql = "
    SELECT t.*, d.amount, d.channel, d.payment_provider, d.is_anonymous,
           d.created_at AS donation_date, d.id AS donation_id,
           u.name AS donor_name, u.email AS donor_email,
           c.title AS campaign_title,
           verifier.name AS verified_by_name,
           " . transactionRiskSelectFields() . "
    FROM transactions t
    JOIN donations d ON t.donation_id = d.id
    JOIN users u ON d.donor_id = u.id
    LEFT JOIN campaigns c ON d.campaign_id = c.id
    LEFT JOIN users verifier ON t.verified_by = verifier.id
    $whereSql
    ORDER BY t.created_at DESC
";

$stmt = $db->prepare($sql);
if (!$stmt) {
    throw new RuntimeException('Unable to prepare transactions query: ' . $db->error);
}
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$fetchedRows = stmtFetchAllAssoc($stmt);
$stmt->close();

$rows = [];
foreach ($fetchedRows as $row) {
    $risk = calculateTransactionRisk($row);
    $row['_risk'] = $risk;
    if ($filter_risk !== '' && strtolower($risk['level']) !== $filter_risk) {
        continue;
    }
    $rows[] = $row;
}
$total_rows = count($rows);

$counts = [];
foreach (['pending_verification', 'verified', 'rejected'] as $s2) {
    $r = $db->query("SELECT COUNT(*) AS cnt FROM transactions WHERE verification_status='$s2'");
    $counts[$s2] = $r ? (int) $r->fetch_assoc()['cnt'] : 0;
}
$total_all = array_sum($counts);

$ch_icons = ['bank_transfer'=>'bi-bank2','e_wallet'=>'bi-phone-fill','credit_card'=>'bi-credit-card-fill','paypal'=>'bi-paypal','cash'=>'bi-cash-stack'];
$ch_colors = ['bank_transfer'=>['#dbeafe','#1447c0'],'e_wallet'=>['#dcfce7','#15803d'],'credit_card'=>['#ede9fe','#7c3aed'],'paypal'=>['#fff7ed','#c2410c'],'cash'=>['#fef9c3','#854d0e']];
?>

<!-- Page header -->
<div style="display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:22px;gap:16px;flex-wrap:wrap;">
    <div>
        <h1 style="font-size:1.25rem;font-weight:700;color:#0f172a;margin:0 0 3px;">Transaction Management</h1>
        <p style="color:#64748b;font-size:.79rem;margin:0;">View, filter, and audit all donation transactions with advisory risk levels</p>
    </div>
    <div style="display:flex;gap:9px;flex-shrink:0;flex-wrap:wrap;">
        <a href="<?= SITE_URL ?>/includes/export_excel.php?type=finance_transactions<?= $filter_status ? '&amp;status=' . urlencode($filter_status) : '' ?><?= $search ? '&amp;search=' . urlencode($search) : '' ?>"
           style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border:1.5px solid #15803d;color:#15803d;border-radius:9px;font-weight:700;font-size:.8rem;background:white;text-decoration:none;white-space:nowrap;">
            <i class="bi bi-file-earmark-excel"></i>Export Excel
        </a>
        <a href="<?= SITE_URL ?>/finance_staff/create_transaction.php"
           style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;background:linear-gradient(135deg,#1447c0,#0d2157);color:white;border-radius:9px;font-weight:700;font-size:.8rem;box-shadow:0 3px 10px rgba(20,71,192,.25);text-decoration:none;white-space:nowrap;">
            <i class="bi bi-plus-lg"></i>Create Transaction
        </a>
        <a href="<?= SITE_URL ?>/finance_staff/pending.php"
           style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;background:linear-gradient(135deg,#f59e0b,#d97706);color:white;border-radius:9px;font-weight:700;font-size:.8rem;box-shadow:0 3px 10px rgba(245,158,11,.25);text-decoration:none;white-space:nowrap;">
            <i class="bi bi-shield-check"></i>Verification Center
            <?php if ($counts['pending_verification'] > 0): ?>
            <span style="background:rgba(0,0,0,.18);color:white;padding:1px 7px;border-radius:20px;font-size:.7rem;font-weight:800;"><?= $counts['pending_verification'] ?></span>
            <?php endif; ?>
        </a>
    </div>
</div>

<!-- Main card -->
<div style="background:white;border:1px solid #e2e8f0;border-radius:16px;box-shadow:0 2px 12px rgba(0,0,0,.05);overflow:hidden;">

    <!-- Top bar: tabs + search -->
    <div style="padding:14px 20px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">

        <!-- Status pill tabs -->
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
            <?php
            $tabs = [
                ['',                     'All',      $total_all,                      '#0f172a', '#f1f5f9', '#e2e8f0'],
                ['pending_verification', 'Pending',  $counts['pending_verification'], '#854d0e', '#fef9c3', '#fde68a'],
                ['verified',             'Verified', $counts['verified'],             '#15803d', '#dcfce7', '#bbf7d0'],
                ['rejected',             'Rejected', $counts['rejected'],             '#991b1b', '#fee2e2', '#fecaca'],
            ];
            foreach ($tabs as [$val, $label, $cnt, $color, $bg, $border]):
                $active = $filter_status === $val;
            ?>
            <a href="?status=<?= urlencode($val) ?><?= $filter_risk ? '&risk=' . urlencode($filter_risk) : '' ?><?= $search ? '&search=' . urlencode($search) : '' ?>"
               style="display:inline-flex;align-items:center;gap:5px;padding:5px 12px;border-radius:20px;font-size:.76rem;font-weight:700;border:1.5px solid <?= $active ? $border : '#e2e8f0' ?>;background:<?= $active ? $bg : 'transparent' ?>;color:<?= $active ? $color : '#64748b' ?>;text-decoration:none;">
                <?= $label ?>
                <span style="background:<?= $active ? $border : '#f1f5f9' ?>;color:<?= $active ? $color : '#94a3b8' ?>;padding:1px 6px;border-radius:10px;font-size:.67rem;font-weight:800;"><?= $cnt ?></span>
            </a>
            <?php endforeach; ?>
        </div>

        <!-- Search + filter -->
        <form method="GET" style="display:flex;align-items:center;gap:7px;flex-wrap:wrap;">
            <div style="display:flex;align-items:center;border:1.5px solid #e2e8f0;border-radius:9px;overflow:hidden;height:36px;background:white;">
                <i class="bi bi-search" style="padding:0 10px;color:#94a3b8;font-size:.82rem;flex-shrink:0;"></i>
                <input type="text" name="search"
                       style="border:none;outline:none;font-size:.81rem;color:#0f172a;width:185px;background:transparent;height:100%;padding-right:12px;"
                       placeholder="Search ID, donor, campaign..."
                       value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <select name="status" onchange="this.form.submit()"
                    style="height:36px;border:1.5px solid #e2e8f0;border-radius:9px;padding:0 10px;font-size:.81rem;color:#475569;background:white;outline:none;cursor:pointer;">
                <option value="" <?= !$filter_status ? 'selected' : '' ?>>All Status</option>
                <option value="pending_verification" <?= $filter_status === 'pending_verification' ? 'selected' : '' ?>>Pending</option>
                <option value="verified" <?= $filter_status === 'verified' ? 'selected' : '' ?>>Verified</option>
                <option value="rejected" <?= $filter_status === 'rejected' ? 'selected' : '' ?>>Rejected</option>
            </select>
            <select name="risk" onchange="this.form.submit()"
                    style="height:36px;border:1.5px solid #e2e8f0;border-radius:9px;padding:0 10px;font-size:.81rem;color:#475569;background:white;outline:none;cursor:pointer;">
                <option value="" <?= !$filter_risk ? 'selected' : '' ?>>All Risk</option>
                <option value="high" <?= $filter_risk === 'high' ? 'selected' : '' ?>>High Risk</option>
                <option value="medium" <?= $filter_risk === 'medium' ? 'selected' : '' ?>>Medium Risk</option>
                <option value="low" <?= $filter_risk === 'low' ? 'selected' : '' ?>>Low Risk</option>
            </select>
            <button type="submit" style="height:36px;padding:0 14px;background:#1447c0;color:white;border:none;border-radius:9px;font-size:.8rem;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:5px;white-space:nowrap;">
                <i class="bi bi-funnel-fill" style="font-size:.78rem;"></i>Filter
            </button>
            <?php if ($search || $filter_status || $filter_risk): ?>
            <a href="<?= SITE_URL ?>/finance_staff/transactions.php"
               style="height:36px;padding:0 12px;border:1.5px solid #e2e8f0;border-radius:9px;font-size:.8rem;color:#64748b;background:white;display:flex;align-items:center;gap:4px;text-decoration:none;white-space:nowrap;">
                <i class="bi bi-x-lg" style="font-size:.72rem;"></i>Clear
            </a>
            <?php endif; ?>
        </form>
    </div>

    <!-- Table -->
    <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;">
            <thead>
                <tr style="background:#f8fafc;">
                    <?php foreach (['TX ID', 'Donor', 'Campaign', 'Amount', 'Channel', 'Risk', 'Date', 'Status', 'Verified By', 'Action'] as $h): ?>
                    <th style="padding:10px 14px;text-align:left;font-size:.66rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#94a3b8;border-bottom:1px solid #f1f5f9;white-space:nowrap;"><?= $h ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <?php if ($total_rows > 0):
                foreach ($rows as $t):
                    $s = $t['verification_status'];
                    [$sc, $sbg, $sbd, $sl, $sico] = match ($s) {
                        'verified' => ['#15803d', '#dcfce7', '#bbf7d0', 'Verified', 'bi-check-circle-fill'],
                        'rejected' => ['#991b1b', '#fee2e2', '#fecaca', 'Rejected', 'bi-x-circle-fill'],
                        default    => ['#854d0e', '#fef9c3', '#fde68a', 'Pending', 'bi-clock-fill'],
                    };
                    $ch    = $t['channel'] ?? '';
                    $ch_ic = $ch_icons[$ch] ?? 'bi-credit-card';
                    [$ch_bg, $ch_co] = $ch_colors[$ch] ?? ['#f1f5f9', '#475569'];
                    $risk = $t['_risk'];
                    $isAnon = !empty($t['is_anonymous']);
                    $donorName = $isAnon ? 'Anonymous Donor' : $t['donor_name'];
                    $donorEmail = $isAnon ? maskPrivateEmail($t['donor_email']) : $t['donor_email'];
            ?>
                <tr style="border-bottom:1px solid #f9fafb;transition:background .12s;"
                    onmouseover="this.style.background='#fafbff'" onmouseout="this.style.background='white'">

                    <td style="padding:13px 14px;">
                        <a href="<?= SITE_URL ?>/finance_staff/verify.php?id=<?= (int) $t['id'] ?>"
                           style="font-family:ui-monospace,monospace;font-size:.77rem;font-weight:700;color:#1447c0;text-decoration:none;letter-spacing:.02em;">
                            TX-<?= str_pad((string) $t['id'], 4, '0', STR_PAD_LEFT) ?>
                        </a>
                    </td>

                    <td style="padding:13px 14px;min-width:150px;">
                        <div style="display:flex;align-items:center;gap:9px;">
                            <div style="width:30px;height:30px;border-radius:50%;background:linear-gradient(135deg,#3b82f6,#1447c0);display:flex;align-items:center;justify-content:center;font-size:.7rem;font-weight:800;color:white;flex-shrink:0;">
                                <?= strtoupper(substr($donorName, 0, 1)) ?>
                            </div>
                            <div>
                                <div style="font-size:.79rem;font-weight:600;color:#0f172a;line-height:1.3;"><?= htmlspecialchars($donorName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                                <div style="font-size:.69rem;color:#94a3b8;"><?= htmlspecialchars($donorEmail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                            </div>
                        </div>
                    </td>

                    <td style="padding:13px 14px;max-width:150px;">
                        <div style="font-size:.77rem;color:#475569;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                            <?= htmlspecialchars($t['campaign_title'] ?? 'General Donation', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                        </div>
                    </td>

                    <td style="padding:13px 14px;white-space:nowrap;">
                        <span style="font-size:.84rem;font-weight:800;color:#15803d;"><?= number_format((float) $t['amount']) ?></span>
                        <span style="font-size:.69rem;color:#94a3b8;margin-left:2px;">VND</span>
                    </td>

                    <td style="padding:13px 14px;">
                        <span style="display:inline-flex;align-items:center;gap:5px;background:<?= $ch_bg ?>;color:<?= $ch_co ?>;padding:4px 9px;border-radius:7px;font-size:.71rem;font-weight:700;white-space:nowrap;">
                            <i class="bi <?= $ch_ic ?>" style="font-size:.72rem;"></i>
                            <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $ch)), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </td>

                    <td style="padding:13px 14px;white-space:nowrap;">
                        <span style="display:inline-flex;align-items:center;gap:4px;background:<?= $risk['background'] ?>;color:<?= $risk['color'] ?>;border:1px solid <?= $risk['border'] ?>;padding:3px 9px;border-radius:20px;font-size:.69rem;font-weight:700;"
                              title="<?= htmlspecialchars(implode(' ', $risk['reasons']), ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($risk['level'], ENT_QUOTES, 'UTF-8') ?> · <?= (int) $risk['score'] ?>
                        </span>
                    </td>

                    <td style="padding:13px 14px;font-size:.76rem;color:#64748b;white-space:nowrap;">
                        <?= formatDate($t['transaction_date'] ?: $t['donation_date']) ?>
                    </td>

                    <td style="padding:13px 14px;">
                        <span style="display:inline-flex;align-items:center;gap:5px;background:<?= $sbg ?>;color:<?= $sc ?>;border:1px solid <?= $sbd ?>;padding:4px 10px;border-radius:20px;font-size:.71rem;font-weight:700;white-space:nowrap;">
                            <i class="bi <?= $sico ?>" style="font-size:.68rem;"></i>
                            <?= htmlspecialchars($sl, ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </td>

                    <td style="padding:13px 14px;font-size:.76rem;color:#64748b;">
                        <?php if ($t['verified_by_name']): ?>
                        <div style="display:flex;align-items:center;gap:6px;">
                            <div style="width:22px;height:22px;border-radius:50%;background:#f1f5f9;display:flex;align-items:center;justify-content:center;font-size:.62rem;font-weight:700;color:#475569;flex-shrink:0;">
                                <?= strtoupper(substr($t['verified_by_name'], 0, 1)) ?>
                            </div>
                            <span style="font-size:.74rem;"><?= htmlspecialchars(explode(' ', $t['verified_by_name'])[0], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                        </div>
                        <?php else: ?>
                        <span style="color:#e2e8f0;font-size:.8rem;">—</span>
                        <?php endif; ?>
                    </td>

                    <td style="padding:13px 14px;">
                        <a href="<?= SITE_URL ?>/finance_staff/verify.php?id=<?= (int) $t['id'] ?>"
                           style="display:inline-flex;align-items:center;gap:5px;padding:6px 12px;border-radius:8px;font-size:.75rem;font-weight:600;text-decoration:none;white-space:nowrap;
                           <?= $s === 'pending_verification'
                               ? 'background:linear-gradient(135deg,#1447c0,#0d2157);color:white;box-shadow:0 2px 8px rgba(20,71,192,.25);'
                               : 'background:#f8fafc;color:#475569;border:1px solid #e2e8f0;' ?>">
                            <?php if ($s === 'pending_verification'): ?>
                                <i class="bi bi-shield-check" style="font-size:.8rem;"></i>Verify
                            <?php else: ?>
                                <i class="bi bi-eye" style="font-size:.78rem;"></i>View Details
                            <?php endif; ?>
                        </a>
                    </td>
                </tr>
            <?php endforeach; else: ?>
                <tr>
                    <td colspan="10" style="padding:52px 20px;text-align:center;">
                        <i class="bi bi-inbox" style="font-size:2.5rem;color:#e2e8f0;display:block;margin-bottom:12px;"></i>
                        <div style="font-size:.84rem;font-weight:600;color:#94a3b8;margin-bottom:4px;">No transactions found</div>
                        <div style="font-size:.76rem;color:#cbd5e1;">Try adjusting your search or filter criteria</div>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Footer -->
    <div style="padding:12px 20px;border-top:1px solid #f8fafc;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;background:#fafafa;">
        <span style="font-size:.74rem;color:#94a3b8;">
            Showing <strong style="color:#475569;"><?= $total_rows ?></strong> of <strong style="color:#475569;"><?= $total_all ?></strong> transactions
            <?php if ($search): ?> · Search: "<strong style="color:#1447c0;"><?= htmlspecialchars($search, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong>"<?php endif; ?>
            <?php if ($filter_status): ?> · Status: <strong style="color:#1447c0;"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $filter_status)), ENT_QUOTES, 'UTF-8') ?></strong><?php endif; ?>
            <?php if ($filter_risk): ?> · Risk: <strong style="color:#1447c0;"><?= htmlspecialchars(ucfirst($filter_risk), ENT_QUOTES, 'UTF-8') ?></strong><?php endif; ?>
        </span>
        <?php if ($search || $filter_status || $filter_risk): ?>
        <a href="<?= SITE_URL ?>/finance_staff/transactions.php"
           style="font-size:.74rem;color:#1447c0;font-weight:600;text-decoration:none;display:flex;align-items:center;gap:4px;">
            <i class="bi bi-x-circle" style="font-size:.78rem;"></i>Clear all filters
        </a>
        <?php endif; ?>
    </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
