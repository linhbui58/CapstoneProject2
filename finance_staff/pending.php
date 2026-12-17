<?php
$pageTitle  = 'Donation Verification Center';
$activePage = 'verify';
require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/transaction_risk.php';
requireRole('finance_staff');
require_once dirname(__DIR__) . '/includes/payos.php';

$db = getApplicationDB();
$payOsSync = ['checked' => 0, 'queued' => 0, 'failed' => 0];
try {
    $payOsOrdersResult = $db->query(
        "SELECT d.id, d.amount
         FROM donations d
         LEFT JOIN transactions t ON t.donation_id = d.id
         WHERE d.channel = 'bank_transfer'
           AND d.payment_provider = 'payos'
           AND d.status = 'pending'
           AND t.id IS NULL
           AND d.created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
         ORDER BY d.created_at DESC
         LIMIT 5"
    );
    if (!$payOsOrdersResult) {
        throw new RuntimeException('Unable to find recent PayOS orders: ' . $db->error);
    }

    $payOsOrders = [];
    while ($order = $payOsOrdersResult->fetch_assoc()) {
        $payOsOrders[] = $order;
    }
    $payOsOrdersResult->free();
    $payOsConfig = $payOsOrders !== [] ? getPayOsConfig() : [];

    foreach ($payOsOrders as $order) {
        $payOsSync['checked']++;
        $donationId = (int) $order['id'];
        try {
            $paymentResponse = getPayOsPaymentRequest($payOsConfig, $donationId);
            $paymentData = $paymentResponse['data'] ?? null;
            if (!is_array($paymentData) || (int) ($paymentData['orderCode'] ?? 0) !== $donationId) {
                throw new RuntimeException('payOS status did not match the donation order.');
            }

            if (($paymentData['status'] ?? '') !== 'PAID') {
                continue;
            }
            $paidAmount = $paymentData['amountPaid'] ?? null;
            if (!is_numeric($paidAmount) || !is_finite((float) $paidAmount)
                || number_format((float) $paidAmount, 2, '.', '') !== number_format((float) $order['amount'], 2, '.', '')) {
                error_log('PayOS amount mismatch while syncing donation ' . $donationId . '.');
                $payOsSync['failed']++;
                continue;
            }

            $paymentTransactions = $paymentData['transactions'] ?? [];
            $paymentTransaction = is_array($paymentTransactions[0] ?? null) ? $paymentTransactions[0] : [];
            $transactionDate = $paymentTransaction['transactionDateTime'] ?? '';
            $eventDate = is_string($transactionDate)
                ? DateTimeImmutable::createFromFormat(
                    '!Y-m-d H:i:s',
                    $transactionDate,
                    new DateTimeZone('Asia/Ho_Chi_Minh')
                )
                : false;
            $dateErrors = DateTimeImmutable::getLastErrors();
            if (!$eventDate || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count']))
                || $eventDate->format('Y-m-d H:i:s') !== $transactionDate) {
                $eventDate = new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh'));
            }

            $referenceCode = $paymentTransaction['reference'] ?? 'PAYOS-' . $donationId;
            $bankName = $paymentTransaction['counterAccountBankName'] ?? 'PayOS bank transfer';
            if (!is_string($referenceCode) || !is_string($bankName)) {
                throw new RuntimeException('payOS returned invalid transaction details.');
            }
            if (recordPayOsPayment(
                $db,
                $donationId,
                (float) $paidAmount,
                $eventDate->format('Y-m-d H:i:s'),
                $referenceCode,
                $bankName
            )) {
                $payOsSync['queued']++;
            }
        } catch (Throwable $exception) {
            $payOsSync['failed']++;
            error_log('PayOS sync failed for donation ' . $donationId . ': ' . $exception->getMessage());
            break;
        }
    }
} catch (Throwable $exception) {
    $payOsSync['failed']++;
    error_log('Recent PayOS reconciliation failed: ' . $exception->getMessage());
}

$riskFilter = strtolower(trim((string) ($_GET['risk'] ?? '')));
if (!in_array($riskFilter, ['high', 'medium', 'low'], true)) {
    $riskFilter = '';
}
$search = trim((string) ($_GET['search'] ?? ''));
$sort = strtolower(trim((string) ($_GET['sort'] ?? 'date_asc')));
$dateSortExpression = 'COALESCE(t.transaction_date, t.created_at, d.created_at)';
$sortOptions = [
    'date_asc' => $dateSortExpression . ' ASC',
    'date_desc' => $dateSortExpression . ' DESC',
    'name_asc' => "CASE WHEN d.is_anonymous = 1 THEN 'Anonymous Donor' ELSE u.name END ASC",
    'name_desc' => "CASE WHEN d.is_anonymous = 1 THEN 'Anonymous Donor' ELSE u.name END DESC",
    'amount_asc' => 'd.amount ASC',
    'amount_desc' => 'd.amount DESC',
];
if (!isset($sortOptions[$sort])) {
    $sort = 'date_asc';
}
$sortOrder = $sortOptions[$sort];

$sql = "
    SELECT t.*, d.amount, d.channel, d.payment_provider, d.message, d.is_anonymous,
           d.created_at AS donation_date, d.id AS donation_id,
           $dateSortExpression AS effective_transaction_date,
           u.name AS donor_name, u.email AS donor_email, u.phone AS donor_phone,
           c.title AS campaign_title,
           " . transactionRiskSelectFields() . "
    FROM transactions t
    JOIN donations d ON t.donation_id = d.id
    JOIN users u ON d.donor_id = u.id
    LEFT JOIN campaigns c ON d.campaign_id = c.id
    WHERE t.verification_status = 'pending_verification'
    ORDER BY $sortOrder, t.id ASC
";

$pendingResult = $db->query($sql);
if (!$pendingResult) {
    throw new RuntimeException('Unable to load pending transactions: ' . $db->error);
}
$allPending = [];
$riskCounts = ['all' => 0, 'high' => 0, 'medium' => 0, 'low' => 0];

while ($row = $pendingResult->fetch_assoc()) {
    $risk = calculateTransactionRisk($row);
    $row['_risk'] = $risk;
    $levelKey = strtolower($risk['level']);
    $riskCounts['all']++;
    if (isset($riskCounts[$levelKey])) {
        $riskCounts[$levelKey]++;
    }

    if ($riskFilter !== '' && $levelKey !== $riskFilter) {
        continue;
    }
    if ($search !== '') {
        $needle = mb_strtolower($search, 'UTF-8');
        $haystack = mb_strtolower(
            implode(' ', [
                (string) ($row['reference_code'] ?? ''),
                $row['is_anonymous'] ? 'anonymous donor' : (string) ($row['donor_name'] ?? ''),
                (string) ($row['campaign_title'] ?? 'general donation'),
                (string) ($row['bank_name'] ?? ''),
            ]),
            'UTF-8'
        );
        if (!str_contains($haystack, $needle)) {
            continue;
        }
    }
    $allPending[] = $row;
}

$count = count($allPending);

$ch_icons  = ['bank_transfer'=>'bi-bank2','e_wallet'=>'bi-phone-fill','credit_card'=>'bi-credit-card-fill','paypal'=>'bi-paypal','cash'=>'bi-cash-stack'];
$ch_labels = ['bank_transfer'=>'Bank Transfer','e_wallet'=>'E-Wallet','credit_card'=>'Credit Card','paypal'=>'PayPal','cash'=>'Cash'];
$ch_colors = ['bank_transfer'=>['#dbeafe','#1447c0'],'e_wallet'=>['#dcfce7','#15803d'],'credit_card'=>['#ede9fe','#7c3aed'],'paypal'=>['#fff7ed','#c2410c'],'cash'=>['#fef9c3','#854d0e']];
?>

<style>
.vc-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 18px;
}
.vc-card {
    background: white;
    border: 1px solid #e2e8f0;
    border-radius: 16px;
    overflow: hidden;
    box-shadow: 0 2px 10px rgba(0,0,0,.05);
    transition: all .2s;
    display: flex;
    flex-direction: column;
}
.vc-card:hover {
    box-shadow: 0 8px 28px rgba(0,0,0,.1);
    transform: translateY(-2px);
}
</style>

<!-- Page header -->
<div style="display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:20px;gap:16px;flex-wrap:wrap;">
    <div>
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:4px;flex-wrap:wrap;">
            <h1 style="font-size:1.25rem;font-weight:700;color:#0f172a;margin:0;">Donation Verification Center</h1>
            <?php if ($riskCounts['all'] > 0): ?>
            <span style="background:linear-gradient(135deg,#f59e0b,#d97706);color:white;padding:3px 10px;border-radius:20px;font-size:.72rem;font-weight:800;box-shadow:0 2px 8px rgba(245,158,11,.3);">
                <?= $riskCounts['all'] ?> pending
            </span>
            <?php endif; ?>
            <?php if ($riskCounts['high'] > 0): ?>
            <span style="background:#fee2e2;color:#991b1b;border:1px solid #fecaca;padding:3px 10px;border-radius:20px;font-size:.72rem;font-weight:800;">
                <i class="bi bi-exclamation-triangle-fill me-1"></i><?= $riskCounts['high'] ?> high risk
            </span>
            <?php endif; ?>
        </div>
        <p style="color:#64748b;font-size:.79rem;margin:0;">
            Donation → Receive → Verify → Record. Risk flags are advisory warnings only and never auto-approve or auto-reject transactions.
        </p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="<?= SITE_URL ?>/finance_staff/history.php"
           style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border:1.5px solid #e2e8f0;border-radius:9px;color:#64748b;font-size:.8rem;font-weight:600;background:white;text-decoration:none;white-space:nowrap;">
            <i class="bi bi-clock-history"></i>History
        </a>
        <a href="<?= SITE_URL ?>/finance_staff/transactions.php"
           style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border:1.5px solid #e2e8f0;border-radius:9px;color:#64748b;font-size:.8rem;font-weight:600;background:white;text-decoration:none;white-space:nowrap;">
            <i class="bi bi-list-check"></i>All Transactions
        </a>
    </div>
</div>

<?php if ($payOsSync['checked'] > 0 || $payOsSync['failed'] > 0): ?>
<div class="alert <?= $payOsSync['failed'] > 0 ? 'alert-warning' : 'alert-info' ?> py-2" role="status">
    Checked <?= (int) $payOsSync['checked'] ?> recent PayOS order(s);
    <?= (int) $payOsSync['queued'] ?> paid payment(s) queued for finance verification.
    <?php if ($payOsSync['failed'] > 0): ?>
        <?= (int) $payOsSync['failed'] ?> order(s) could not be reconciled; check the application error log.
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- Filter & Search Bar -->
<div style="background:white;border:1px solid #e2e8f0;border-radius:14px;padding:12px 16px;margin-bottom:18px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
        <?php
        $riskTabs = [
            ['',       'All Pending', $riskCounts['all'],    '#0f172a', '#f1f5f9', '#cbd5e1'],
            ['high',   'High Risk',   $riskCounts['high'],   '#991b1b', '#fee2e2', '#fecaca'],
            ['medium', 'Medium Risk', $riskCounts['medium'], '#854d0e', '#fef9c3', '#fde68a'],
            ['low',    'Low Risk',    $riskCounts['low'],    '#15803d', '#dcfce7', '#bbf7d0'],
        ];
        foreach ($riskTabs as [$val, $label, $cnt, $color, $bg, $border]):
            $active = $riskFilter === $val;
        ?>
        <a href="?risk=<?= urlencode($val) ?><?= $search !== '' ? '&search=' . urlencode($search) : '' ?><?= $sort !== 'date_asc' ? '&sort=' . urlencode($sort) : '' ?>"
           style="display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:20px;font-size:.75rem;font-weight:700;border:1.5px solid <?= $active ? $border : '#e2e8f0' ?>;background:<?= $active ? $bg : 'white' ?>;color:<?= $active ? $color : '#64748b' ?>;text-decoration:none;">
            <?= $label ?>
            <span style="background:<?= $active ? 'rgba(255,255,255,.75)' : '#f1f5f9' ?>;color:<?= $active ? $color : '#64748b' ?>;padding:1px 7px;border-radius:10px;font-size:.66rem;font-weight:800;"><?= $cnt ?></span>
        </a>
        <?php endforeach; ?>
    </div>

    <form method="GET" style="display:flex;align-items:center;gap:7px;flex-wrap:wrap;">
        <?php if ($riskFilter !== ''): ?>
            <input type="hidden" name="risk" value="<?= htmlspecialchars($riskFilter, ENT_QUOTES, 'UTF-8') ?>">
        <?php endif; ?>
        <div style="display:flex;align-items:center;border:1.5px solid #e2e8f0;border-radius:9px;overflow:hidden;height:36px;background:white;">
            <i class="bi bi-search" style="padding:0 10px;color:#94a3b8;font-size:.82rem;"></i>
            <input type="text" name="search"
                   style="border:none;outline:none;font-size:.8rem;color:#0f172a;width:200px;background:transparent;height:100%;padding-right:10px;"
                   placeholder="Reference, donor, bank..."
                   value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <select name="sort" aria-label="Sort pending transactions" onchange="this.form.submit()"
                style="height:36px;padding:0 10px;border:1.5px solid #e2e8f0;border-radius:9px;background:white;color:#475569;font-size:.78rem;">
            <option value="date_asc" <?= $sort === 'date_asc' ? 'selected' : '' ?>>Oldest transaction</option>
            <option value="date_desc" <?= $sort === 'date_desc' ? 'selected' : '' ?>>Newest transaction</option>
            <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Donor name A–Z</option>
            <option value="name_desc" <?= $sort === 'name_desc' ? 'selected' : '' ?>>Donor name Z–A</option>
            <option value="amount_asc" <?= $sort === 'amount_asc' ? 'selected' : '' ?>>Amount: low to high</option>
            <option value="amount_desc" <?= $sort === 'amount_desc' ? 'selected' : '' ?>>Amount: high to low</option>
        </select>
        <button type="submit" style="height:36px;padding:0 14px;background:#1447c0;color:white;border:none;border-radius:9px;font-size:.78rem;font-weight:600;cursor:pointer;">
            Filter
        </button>
        <?php if ($riskFilter !== '' || $search !== ''): ?>
            <a href="<?= SITE_URL ?>/finance_staff/pending.php"
               style="height:36px;padding:0 12px;border:1.5px solid #e2e8f0;border-radius:9px;font-size:.78rem;color:#64748b;background:white;display:inline-flex;align-items:center;text-decoration:none;">
                Clear
            </a>
        <?php endif; ?>
    </form>
</div>

<?php if ($count === 0): ?>
<!-- Empty state -->
<div style="background:white;border:1px solid #e2e8f0;border-radius:16px;padding:64px 20px;text-align:center;box-shadow:0 2px 8px rgba(0,0,0,.04);">
    <div style="width:72px;height:72px;background:linear-gradient(135deg,#dcfce7,#bbf7d0);border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;">
        <i class="bi bi-check-all" style="font-size:1.8rem;color:#16a34a;"></i>
    </div>
    <div style="font-size:1.05rem;font-weight:700;color:#0f172a;margin-bottom:6px;">
        <?= ($riskFilter !== '' || $search !== '') ? 'No matching pending transactions' : 'All caught up!' ?>
    </div>
    <div style="font-size:.82rem;color:#64748b;margin-bottom:20px;">
        <?= ($riskFilter !== '' || $search !== '') ? 'Try clearing your risk or search filters.' : 'No transactions are currently pending verification.' ?>
    </div>
    <a href="<?= SITE_URL ?>/finance_staff/transactions.php"
       style="display:inline-flex;align-items:center;gap:6px;padding:9px 20px;background:#eff6ff;border:1.5px solid #dbeafe;color:#1447c0;border-radius:9px;font-size:.82rem;font-weight:700;text-decoration:none;">
        <i class="bi bi-list-check"></i>View All Transactions
    </a>
</div>

<?php else: ?>
<!-- Cards grid -->
<div class="vc-grid">
    <?php foreach ($allPending as $t):
        $ch    = $t['channel'] ?? '';
        $ch_ic = $ch_icons[$ch]  ?? 'bi-credit-card';
        $ch_lb = $ch_labels[$ch] ?? ucfirst(str_replace('_', ' ', $ch));
        [$ch_bg, $ch_co] = $ch_colors[$ch] ?? ['#f1f5f9', '#475569'];
        $isAnon = !empty($t['is_anonymous']);
        $displayDonor = $isAnon ? 'Anonymous Donor' : $t['donor_name'];
        $displayEmail = $isAnon ? maskPrivateEmail($t['donor_email']) : $t['donor_email'];
        $initials = strtoupper(substr($isAnon ? 'A' : $t['donor_name'], 0, 1));
        $risk = $t['_risk'];
        $provider = strtoupper((string) ($t['payment_provider'] ?? 'legacy'));
    ?>
    <div class="vc-card">
        <!-- Card header -->
        <div style="padding:12px 16px;background:linear-gradient(135deg,#fffbeb,#fef9c3);border-bottom:1px solid #fde68a;display:flex;align-items:center;justify-content:space-between;gap:8px;">
            <div style="font-family:ui-monospace,monospace;font-size:.72rem;font-weight:700;color:#854d0e;letter-spacing:.02em;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                <?= htmlspecialchars($t['reference_code'] ?: 'TX-' . str_pad((string) $t['id'], 4, '0', STR_PAD_LEFT), ENT_QUOTES, 'UTF-8') ?>
            </div>
            <div style="display:flex;align-items:center;gap:5px;flex-shrink:0;">
                <span style="background:<?= $risk['background'] ?>;color:<?= $risk['color'] ?>;border:1px solid <?= $risk['border'] ?>;padding:2px 8px;border-radius:20px;font-size:.64rem;font-weight:800;">
                    <?= htmlspecialchars($risk['level'], ENT_QUOTES, 'UTF-8') ?> · <?= (int) $risk['score'] ?>
                </span>
                <span style="background:#f59e0b;color:white;padding:2px 8px;border-radius:20px;font-size:.64rem;font-weight:800;">PENDING</span>
            </div>
        </div>

        <!-- Donor info -->
        <div style="padding:16px;display:flex;flex-direction:column;flex:1;">
            <div style="display:flex;align-items:center;gap:11px;margin-bottom:14px;">
                <div style="width:40px;height:40px;border-radius:50%;background:linear-gradient(135deg,#3b82f6,#1447c0);display:flex;align-items:center;justify-content:center;font-size:.88rem;font-weight:800;color:white;flex-shrink:0;box-shadow:0 3px 8px rgba(20,71,192,.2);">
                    <?= $initials ?>
                </div>
                <div style="min-width:0;flex:1;">
                    <div style="font-size:.84rem;font-weight:700;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                        <?= htmlspecialchars($displayDonor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                        <?php if ($isAnon): ?>
                            <span style="font-size:.63rem;background:#f1f5f9;color:#475569;padding:1px 6px;border-radius:10px;font-weight:600;margin-left:4px;">Private</span>
                        <?php endif; ?>
                    </div>
                    <div style="font-size:.71rem;color:#94a3b8;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                        <?= htmlspecialchars($displayEmail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                    </div>
                </div>
            </div>

            <!-- Amount highlight -->
            <div style="background:linear-gradient(135deg,#f0fdf4,#dcfce7);border:1px solid #bbf7d0;border-radius:10px;padding:10px 14px;margin-bottom:12px;display:flex;align-items:center;justify-content:space-between;">
                <span style="font-size:.72rem;color:#15803d;font-weight:600;">Donation Amount</span>
                <span style="font-size:1.05rem;font-weight:800;color:#15803d;letter-spacing:-.02em;"><?= formatCurrency($t['amount']) ?></span>
            </div>

            <!-- Risk panel -->
            <div style="background:<?= $risk['background'] ?>;border:1px solid <?= $risk['border'] ?>;border-radius:10px;padding:10px 12px;margin-bottom:12px;">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;color:<?= $risk['color'] ?>;font-size:.75rem;font-weight:800;">
                    <span><i class="bi bi-shield-exclamation me-1"></i><?= htmlspecialchars($risk['level'], ENT_QUOTES, 'UTF-8') ?> Risk · <?= (int) $risk['score'] ?>/100</span>
                    <span style="font-size:.63rem;font-weight:600;">Advisory</span>
                </div>
                <ul style="padding-left:17px;margin:6px 0 0;color:#475569;font-size:.7rem;">
                    <?php foreach ($risk['reasons'] as $reason): ?>
                        <li><?= htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <!-- Details grid -->
            <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:12px;">
                <?php
                $rows = [
                    ['Channel',  '<span style="display:inline-flex;align-items:center;gap:5px;background:'.$ch_bg.';color:'.$ch_co.';padding:3px 9px;border-radius:6px;font-size:.71rem;font-weight:700;"><i class=\'bi '.$ch_ic.'\' style=\'font-size:.7rem;\'></i>'.$ch_lb.'</span>'],
                    ['Provider', '<span style="font-size:.72rem;font-weight:700;color:#475569;">'.htmlspecialchars($provider, ENT_QUOTES, 'UTF-8').'</span>'],
                    ['Campaign', '<span style="font-size:.76rem;color:#0f172a;font-weight:500;text-align:right;display:block;max-width:170px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">'.htmlspecialchars($t['campaign_title'] ?? 'General Donation', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</span>'],
                    ['Bank',     '<span style="font-size:.76rem;font-weight:600;color:#1447c0;">'.htmlspecialchars($t['bank_name'] ?? '—', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</span>'],
                    ['Txn Date', '<span style="font-size:.76rem;color:#475569;">'.formatDateTime($t['effective_transaction_date']).'</span>'],
                ];
                foreach ($rows as [$lbl, $val]): ?>
                <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;">
                    <span style="font-size:.71rem;color:#94a3b8;font-weight:600;text-transform:uppercase;letter-spacing:.04em;flex-shrink:0;"><?= $lbl ?></span>
                    <?= $val ?>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- Submitted timestamp -->
            <div style="display:flex;align-items:center;gap:5px;padding:7px 10px;background:#f8fafc;border-radius:8px;margin-bottom:14px;margin-top:auto;">
                <i class="bi bi-clock" style="color:#94a3b8;font-size:.76rem;"></i>
                <span style="font-size:.72rem;color:#64748b;">Submitted <?= formatDateTime($t['created_at']) ?></span>
            </div>

            <!-- CTA button -->
            <a href="<?= SITE_URL ?>/finance_staff/verify.php?id=<?= (int) $t['id'] ?>"
               style="display:flex;align-items:center;justify-content:center;gap:7px;padding:11px;background:linear-gradient(135deg,#1447c0,#0d2157);color:white;border-radius:10px;font-size:.82rem;font-weight:700;text-decoration:none;box-shadow:0 3px 12px rgba(20,71,192,.3);transition:all .2s;letter-spacing:-.01em;">
                <i class="bi bi-shield-check" style="font-size:.88rem;"></i>
                Review &amp; Verify
            </a>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
