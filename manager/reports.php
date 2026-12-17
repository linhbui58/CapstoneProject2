<?php
$pageTitle  = 'Reports';
$activePage = 'reports';
require_once dirname(__DIR__) . '/includes/header.php';
requireRole('manager');

$db = getApplicationDB();
require_once dirname(__DIR__) . '/includes/kpi_helper.php';
$coreKpis = computeDashboardKpis($db, null, null);

// Use verified donation records as the source of truth for fundraising totals.
$total_raised = (float)$db->query("SELECT COALESCE(SUM(amount),0) as t FROM donations WHERE status='verified'")->fetch_assoc()['t'];
$total_donors = (int)$db->query("SELECT COUNT(DISTINCT donor_id) as t FROM donations WHERE status='verified'")->fetch_assoc()['t'];
$campaign_counts = $db->query("SELECT COUNT(*) as total, SUM(status='active') as active FROM campaigns")->fetch_assoc();
$total_campaigns = (int)$campaign_counts['total'];
$active_campaigns = (int)$campaign_counts['active'];
$verified_txns = (int)$db->query("SELECT COUNT(*) as t FROM transactions WHERE verification_status='verified'")->fetch_assoc()['t'];
$pending_txns = (int)$db->query("SELECT COUNT(*) as t FROM transactions WHERE verification_status='pending_verification'")->fetch_assoc()['t'];
$rejected_txns = (int)$db->query("SELECT COUNT(*) as t FROM transactions WHERE verification_status='rejected'")->fetch_assoc()['t'];
$total_allocated = (float)$db->query("SELECT COALESCE(SUM(amount),0) as t FROM fund_allocations")->fetch_assoc()['t'];
$avg_donation_val = (float)$db->query("SELECT COALESCE(AVG(amount),0) as avg FROM donations WHERE status='verified'")->fetch_assoc()['avg'];
$campaign_verified_raised = (float)$db->query("SELECT COALESCE(SUM(amount),0) as t FROM donations WHERE status='verified' AND campaign_id IS NOT NULL")->fetch_assoc()['t'];
$allocation_difference = $total_allocated - $campaign_verified_raised;

// Campaign performance
$camp_perf = $db->query("
    SELECT c.id, c.title, c.target_amount, c.status,
           COALESCE(d.donation_count,0) as donations,
           COALESCE(d.verified_raised,0) as raised_amount,
           CASE WHEN c.target_amount > 0
                THEN ROUND(COALESCE(d.verified_raised,0) / c.target_amount * 100,1)
                ELSE 0 END as pct,
           COALESCE(fa.allocated,0) as allocated
    FROM campaigns c
    LEFT JOIN (
        SELECT campaign_id, COUNT(*) as donation_count, SUM(amount) as verified_raised
        FROM donations
        WHERE status='verified' AND campaign_id IS NOT NULL
        GROUP BY campaign_id
    ) d ON d.campaign_id=c.id
    LEFT JOIN (
        SELECT campaign_id, SUM(amount) as allocated
        FROM fund_allocations
        GROUP BY campaign_id
    ) fa ON fa.campaign_id=c.id
    ORDER BY raised_amount DESC, c.title ASC
");

// Monthly trend for the last 12 months.
$monthly = $db->query("
    SELECT DATE_FORMAT(created_at,'%b %Y') as label,
           DATE_FORMAT(created_at,'%Y-%m') as ym,
           COUNT(*) as cnt,
           COALESCE(SUM(amount),0) as total
    FROM donations WHERE status='verified'
      AND created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
      AND created_at <= NOW()
    GROUP BY ym, label ORDER BY ym ASC
");
$m_labels=[]; $m_amounts=[]; $m_counts=[];
if ($monthly) { while($m=$monthly->fetch_assoc()) { $m_labels[]=$m['label']; $m_amounts[]=(float)$m['total']; $m_counts[]=(int)$m['cnt']; } }

// Channel breakdown
$channels = $db->query("
    SELECT channel, COUNT(*) as cnt, COALESCE(SUM(amount),0) as total
    FROM donations WHERE status='verified'
    GROUP BY channel ORDER BY total DESC
");
$ch_labels=[]; $ch_amounts=[];
if ($channels) { while($c=$channels->fetch_assoc()) { $ch_labels[]=ucfirst(str_replace('_',' ',$c['channel'])); $ch_amounts[]=(float)$c['total']; } }

// Donor retention
$repeat_donors = $db->query("SELECT COUNT(*) as cnt FROM (SELECT donor_id FROM donations WHERE status='verified' GROUP BY donor_id HAVING COUNT(*)>1) t")->fetch_assoc()['cnt'];
$retention_rate = $total_donors > 0 ? round(($repeat_donors/$total_donors)*100,1) : 0;
$verification_turnaround = $db->query("
    SELECT AVG(TIMESTAMPDIFF(SECOND, d.created_at, t.verified_at) / 3600) AS avg_hours
    FROM transactions t
    JOIN donations d ON t.donation_id = d.id
    WHERE t.verification_status = 'verified'
      AND t.verified_at IS NOT NULL
      AND t.verified_at >= d.created_at
")->fetch_assoc()['avg_hours'];

$campaign_target_stats = $db->query("
    SELECT COUNT(*) as total,
           COALESCE(SUM(CASE WHEN c.raised_amount >= c.target_amount THEN 1 ELSE 0 END),0) as reached
    FROM campaigns c
    WHERE c.status IN ('active','completed')
")->fetch_assoc();
$total_camps_eval = (int)$campaign_target_stats['total'];
$reached_target = (int)$campaign_target_stats['reached'];
$target_attainment = $total_camps_eval > 0 ? round(($reached_target / $total_camps_eval) * 100, 1) : 0;

$total_donors_verified = $total_donors;
$recurring_donors      = (int)$db->query("SELECT COUNT(DISTINCT donor_id) as c FROM donations WHERE frequency != 'one_time' AND status='verified'")->fetch_assoc()['c'];
$recurring_donor_rate  = $total_donors_verified > 0 ? round(($recurring_donors / $total_donors_verified) * 100, 1) : 0;
$recurring_revenue     = (float)$db->query("SELECT COALESCE(SUM(amount),0) as t FROM donations WHERE frequency != 'one_time' AND status='verified'")->fetch_assoc()['t'];
$allocation_rows = $db->query("SELECT status, COUNT(*) as cnt, COALESCE(SUM(amount),0) as total FROM fund_allocations GROUP BY status");
$allocation_by_status = [];
while ($allocation = $allocation_rows->fetch_assoc()) {
    $allocation_by_status[$allocation['status']] = [
        'count' => (int)$allocation['cnt'],
        'total' => (float)$allocation['total'],
    ];
}
$allocation_status_labels = ['planned' => 'planned', 'disbursed' => 'disbursed', 'completed' => 'completed'];
$allocation_status_summary = [];
foreach ($allocation_status_labels as $status => $label) {
    if (isset($allocation_by_status[$status])) {
        $status_data = $allocation_by_status[$status];
        $allocation_status_summary[] = $status_data['count'] . ' ' . $label . ' (' . formatCurrency($status_data['total']) . ')';
    }
}
$allocation_status_summary = $allocation_status_summary ? implode(', ', $allocation_status_summary) : 'No allocation records';

$auditTableResult = $db->query("SHOW TABLES LIKE 'fund_audit_documents'");
$auditTableExists = $auditTableResult instanceof mysqli_result && $auditTableResult->num_rows > 0;
$allocationConfirmed = $auditTableExists
    ? "(EXISTS (SELECT 1 FROM fund_audit_documents fad WHERE fad.fund_allocation_id = fa.id AND fad.verification_status = 'confirmed') OR (fa.evidence_url IS NOT NULL AND TRIM(fa.evidence_url) <> ''))"
    : "(fa.evidence_url IS NOT NULL AND TRIM(fa.evidence_url) <> '')";
$disbursementConfirmed = $auditTableExists
    ? "(EXISTS (SELECT 1 FROM fund_audit_documents fad WHERE fad.disbursement_request_id = dr.id AND fad.verification_status = 'confirmed') OR (dr.evidence_url IS NOT NULL AND TRIM(dr.evidence_url) <> ''))"
    : "(dr.evidence_url IS NOT NULL AND TRIM(dr.evidence_url) <> '')";

$disbursementTableResult = $db->query("SHOW TABLES LIKE 'disbursement_requests'");
$disbursementTableExists = $disbursementTableResult instanceof mysqli_result && $disbursementTableResult->num_rows > 0;
$spentRecordUnion = "
    SELECT fa.id, fa.amount, $allocationConfirmed AS has_confirmed_evidence
    FROM fund_allocations fa
    WHERE fa.status IN ('disbursed', 'completed')
";
if ($disbursementTableExists) {
    $spentRecordUnion = "
        SELECT dr.id, dr.amount, $disbursementConfirmed AS has_confirmed_evidence
        FROM disbursement_requests dr
        WHERE dr.status = 'disbursed'
        UNION ALL
        SELECT fa.id, fa.amount, $allocationConfirmed AS has_confirmed_evidence
        FROM fund_allocations fa
        WHERE fa.status IN ('disbursed', 'completed')
          AND NOT EXISTS (
              SELECT 1
              FROM disbursement_requests dr
              WHERE dr.status = 'disbursed'
                AND dr.campaign_id = fa.campaign_id
                AND dr.amount = fa.amount
                AND dr.title = fa.purpose
          )
    ";
}
// Each disbursed request and any unmirrored allocation are counted once.
$util = $db->query("
    SELECT COUNT(*) AS spent_cnt,
           COALESCE(SUM(amount), 0) AS spent_total,
           COALESCE(SUM(has_confirmed_evidence), 0) AS ev_cnt,
           COALESCE(SUM(CASE WHEN has_confirmed_evidence = 1 THEN amount ELSE 0 END), 0) AS ev_total
    FROM ({$spentRecordUnion}) AS spent_records
")->fetch_assoc();
$util_spent_total = (float)$util['spent_total'];
$util_ev_total = (float)$util['ev_total'];
$util_evidence_rate = $util_spent_total > 0 ? round($util_ev_total / $util_spent_total * 100, 1) : 0;
$confirmedEvidenceDocuments = 0;
if ($auditTableExists) {
    $confirmedSpendRecord = "
        EXISTS (SELECT 1 FROM fund_allocations fa
                WHERE fa.id = fad.fund_allocation_id AND fa.status IN ('disbursed', 'completed'))
    ";
    if ($disbursementTableExists) {
        $confirmedSpendRecord .= "
            OR EXISTS (SELECT 1 FROM disbursement_requests dr
                       WHERE dr.id = fad.disbursement_request_id AND dr.status = 'disbursed')
        ";
    }
    $confirmedEvidenceResult = $db->query("
        SELECT COUNT(DISTINCT fad.id) AS document_count
        FROM fund_audit_documents fad
        WHERE fad.verification_status = 'confirmed'
          AND ({$confirmedSpendRecord})
    ");
    $confirmedEvidenceDocuments = (int) ($confirmedEvidenceResult->fetch_assoc()['document_count'] ?? 0);
}

// The migration is applied separately on existing installations.
$email_sent = 0;
$email_failed = 0;
$ack_turnaround_hours = null;
$acknowledgement_email_count = 0;
$emailTableResult = $db->query("SHOW TABLES LIKE 'email_logs'");
$emailReportingAvailable = $emailTableResult instanceof mysqli_result && $emailTableResult->num_rows > 0;
if ($emailReportingAvailable) {
    $emailRows = $db->query("SELECT status, COUNT(*) AS c FROM email_logs WHERE email_type = 'thank_you' GROUP BY status");
    if (!$emailRows) {
        throw new RuntimeException('Unable to load email delivery statistics: ' . $db->error);
    }
    while ($row = $emailRows->fetch_assoc()) {
        if ($row['status'] === 'sent') {
            $email_sent = (int)$row['c'];
        } elseif ($row['status'] === 'failed') {
            $email_failed = (int)$row['c'];
        }
    }
    $acknowledgementRows = $db->query("
        SELECT AVG(TIMESTAMPDIFF(SECOND, t.verified_at, el.created_at) / 3600) AS avg_hours,
               COUNT(*) AS sent_count
        FROM email_logs el
        JOIN transactions t ON t.id = el.transaction_id
        WHERE el.status = 'sent'
          AND el.email_type = 'thank_you'
          AND t.verification_status = 'verified'
          AND t.verified_at IS NOT NULL
          AND el.created_at >= t.verified_at
    ");
    if (!$acknowledgementRows) {
        throw new RuntimeException('Unable to calculate acknowledgement turnaround: ' . $db->error);
    }
    $acknowledgementResult = $acknowledgementRows->fetch_assoc();
    $ack_turnaround_hours = $acknowledgementResult['avg_hours'] !== null
        ? (float) $acknowledgementResult['avg_hours']
        : null;
    $acknowledgement_email_count = (int) ($acknowledgementResult['sent_count'] ?? 0);
}
$email_total = $email_sent + $email_failed;
$email_rate = $email_total > 0 ? round($email_sent / $email_total * 100, 1) : 0;

$allocation_comparison = abs($allocation_difference) < 0.01
    ? 'Recorded allocations of ' . formatCurrency($total_allocated) . ' match verified campaign-linked donations.'
    : ($allocation_difference > 0
        ? 'Recorded allocations of ' . formatCurrency($total_allocated) . ' exceed verified campaign-linked donations of ' . formatCurrency($campaign_verified_raised) . ' by ' . formatCurrency($allocation_difference) . '; review against opening balances or other funding sources.'
        : 'Verified campaign-linked donations of ' . formatCurrency($campaign_verified_raised) . ' exceed recorded allocations of ' . formatCurrency($total_allocated) . ' by ' . formatCurrency(abs($allocation_difference)) . '; this is not an available-balance figure.');
$campaign_status_styles = [
    'active' => 'background:#dcfce7;color:#15803d;border:1px solid #bbf7d0;',
    'completed' => 'background:#dbeafe;color:#1447c0;border:1px solid #bfdbfe;',
    'draft' => 'background:#f1f5f9;color:#475569;border:1px solid #e2e8f0;',
    'closed' => 'background:#f1f5f9;color:#94a3b8;border:1px solid #e2e8f0;',
];
?>

<style>
.report-heading { display:flex;justify-content:space-between;align-items:flex-end;gap:16px;margin-bottom:20px; }
.report-heading h1 { margin:0;font-size:1.35rem;font-weight:700;color:#172033;letter-spacing:-.02em; }
.report-heading p { margin:5px 0 0;color:#667085;font-size:.84rem; }
.report-meta { color:#667085;font-size:.76rem;text-align:right; }
.report-summary { display:flex;align-items:center;justify-content:space-between;gap:24px;padding:22px 26px;margin-bottom:22px;background:#fff;border:1px solid #e2e6ec;border-radius:10px; }
.report-summary-label { color:#667085;font-size:.75rem;font-weight:600;text-transform:uppercase;letter-spacing:.06em; }
.report-summary-total { margin-top:6px;color:#172033;font-size:1.9rem;font-weight:700;letter-spacing:-.04em;line-height:1.15; }
.report-summary-note { margin-top:5px;color:#667085;font-size:.8rem; }
.report-summary-details { display:flex;gap:34px; }
.report-summary-detail { min-width:112px;padding-left:22px;border-left:1px solid #e5e7eb; }
.report-summary-detail strong { display:block;color:#263247;font-size:1.1rem;font-weight:650; }
.report-summary-detail span { display:block;margin-top:4px;color:#667085;font-size:.75rem; }
.report-section-title { margin:0;color:#263247;font-size:.95rem;font-weight:650; }
.report-section-note { margin:4px 0 0;color:#667085;font-size:.76rem; }
.report-chart-card { height:100%;background:#fff;border:1px solid #e2e6ec;border-radius:10px;overflow:hidden; }
.report-chart-heading { padding:15px 18px;border-bottom:1px solid #edf0f3; }
.report-chart-body { min-height:275px;padding:16px 18px;position:relative; }
.report-chart-body canvas { max-height:240px; }
.report-table-heading { padding:16px 18px;border-bottom:1px solid #edf0f3; }
.report-indicators { margin:0 0 20px;background:#fff;border:1px solid #e2e6ec;border-radius:10px;overflow:hidden; }
.report-indicators-heading { padding:16px 18px;border-bottom:1px solid #edf0f3; }
.report-indicators table { width:100%;min-width:640px;border-collapse:collapse; }
.report-indicators th,.report-indicators td { padding:11px 18px;border-bottom:1px solid #f0f2f5;text-align:left;vertical-align:top;font-size:.78rem; }
.report-indicators th { background:#f8f9fb;color:#667085;font-size:.67rem;font-weight:650;text-transform:uppercase;letter-spacing:.04em; }
.report-indicators td:first-child { width:25%;color:#344054;font-weight:600; }
.report-indicators td:nth-child(2) { width:25%;color:#263247;font-weight:600;white-space:nowrap; }
.report-indicators td:last-child { color:#667085; }
.report-indicators tr:last-child td { border-bottom:0; }
.report-footnote { margin:12px 2px 22px;color:#7b8492;font-size:.74rem; }
@media (max-width:767.98px) {
    .report-heading { align-items:flex-start; }
    .report-meta { display:none; }
    .report-summary { align-items:flex-start;flex-direction:column;gap:18px;padding:18px; }
    .report-summary-details { width:100%;gap:0; }
    .report-summary-detail { flex:1;min-width:0;padding-left:12px; }
    .report-summary-detail:first-child { padding-left:0;border-left:0; }
}
@media print {
    .sidebar,.topbar,.report-print-button,footer { display:none !important; }
    .page-content { padding:0 !important; }
    .report-heading { margin-bottom:14px; }
    .report-summary,.report-chart-card,.table-card { box-shadow:none !important;break-inside:avoid; }
    .report-chart-body { min-height:230px; }
    body { background:#fff !important; }
}
</style>

<section class="report-heading">
    <div>
        <h1>Fundraising Report</h1>
        <p>All-time verified fundraising totals and campaign performance</p>
        <div id="manager-live-status" role="status" aria-live="polite" style="color:#667085;font-size:.68rem;">Live updates every 30 seconds</div>
    </div>
    <div class="d-flex align-items-end gap-3">
        <div class="report-meta">Generated <?= date('d M Y') ?><br>Figures include verified donations</div>
        <a href="<?= SITE_URL ?>/includes/export_excel.php?type=manager_report" class="btn btn-outline-success btn-sm">
            <i class="bi bi-file-earmark-excel me-1"></i>Export Excel
        </a>
        <button onclick="window.print()" class="btn btn-outline-secondary btn-sm report-print-button">
            <i class="bi bi-printer me-1"></i>Print
        </button>
    </div>
</section>

<!-- ══ KPI CARDS ══════════════════════════════════════════════ -->
<?php
$verification_h_val = $verification_turnaround !== null
    ? round((float) $verification_turnaround, 1)
    : null;
$coreTarget = $coreKpis['kpis']['target_attainment'];
$coreRetention = $coreKpis['kpis']['donor_retention'];
$coreAvgDonation = $coreKpis['kpis']['avg_donation'];
$coreTransparency = $coreKpis['kpis']['fund_transparency'];
$coreAck = $coreKpis['kpis']['ack_turnaround'];
$coreVerification = $coreKpis['kpis']['verification_turnaround'];
$coreTargetValue = $coreTarget['available'] ? (float)$coreTarget['value'] : null;
$coreRetentionValue = $coreRetention['available'] ? (float)$coreRetention['value'] : null;
$coreAvgValue = $coreAvgDonation['available'] ? (float)$coreAvgDonation['value'] : null;
$coreTransparencyValue = $coreTransparency['available'] ? (float)$coreTransparency['value'] : null;
$coreVerificationValue = $coreVerification['available'] ? (float)$coreVerification['value'] : null;

$kpi_cards = [
    [
        'icon'    => 'bi-trophy-fill',
        'value'   => $coreTargetValue === null ? 'Unavailable' : number_format($coreTargetValue, 1) . '%',
        'metric'  => 'report.target.value',
        'format'  => 'percent',
        'key'     => 'target',
        'label'   => 'Campaign Target Attainment',
        'sub'     => $reached_target . ' of ' . $total_camps_eval . ' active/completed campaigns with raised_amount >= target_amount',
        'color'   => '#15803d',
        'bg'      => 'linear-gradient(135deg,#dcfce7,#f0fdf4)',
        'border'  => '#bbf7d0',
        'iconbg'  => '#15803d',
        'trend'   => $coreTargetValue === null ? 'neutral' : ($coreTargetValue >= 50 ? 'good' : 'warn'),
    ],
    [
        'icon'    => 'bi-arrow-repeat',
        'value'   => $coreRetentionValue === null ? 'Unavailable' : number_format($coreRetentionValue, 1) . '%',
        'metric'  => 'report.retention.value',
        'format'  => 'percent',
        'key'     => 'retention',
        'label'   => 'Donor Retention Rate',
        'sub'     => $repeat_donors . ' of ' . $total_donors . ' verified donors with >1 verified donation',
        'color'   => '#1447c0',
        'bg'      => 'linear-gradient(135deg,#dbeafe,#eff6ff)',
        'border'  => '#bfdbfe',
        'iconbg'  => '#1447c0',
        'trend'   => $coreRetentionValue === null ? 'neutral' : ($coreRetentionValue >= 30 ? 'good' : 'warn'),
    ],
    [
        'icon'    => 'bi-currency-exchange',
        'value'   => $coreAvgValue === null ? 'Unavailable' : formatCurrency($coreAvgValue),
        'metric'  => 'report.average_donation',
        'format'  => 'currency',
        'key'     => 'average',
        'label'   => 'Average Donation Value',
        'sub'     => 'Verified donation amount ÷ verified donation count',
        'color'   => '#d97706',
        'bg'      => 'linear-gradient(135deg,#fef9c3,#fffbeb)',
        'border'  => '#fde68a',
        'iconbg'  => '#d97706',
        'trend'   => $coreAvgValue === null ? 'neutral' : 'good',
    ],
    [
        'icon'    => 'bi-envelope-check-fill',
        'value'   => $coreVerificationValue === null ? 'Unavailable' : number_format($coreVerificationValue, 1) . 'h',
        'metric'  => 'report.verification.value',
        'format'  => 'hours',
        'key'     => 'verification',
        'label'   => 'Verification & Acknowledgement Turnaround',
        'sub'     => 'Donation created → transaction verified; '
            . ($coreKpis['email_available']
                ? number_format((int)$coreKpis['ack_count']) . ' successful thank-you email logs'
                    . ($coreAck['available'] ? ' (avg. ' . number_format((float)$coreAck['value'], 1) . 'h after verification)' : '')
                : 'email_logs unavailable for acknowledgement cross-check'),
        'color'   => '#0f766e',
        'bg'      => 'linear-gradient(135deg,#ccfbf1,#f0fdfa)',
        'border'  => '#99f6e4',
        'iconbg'  => '#0f766e',
        'trend'   => $coreVerificationValue === null ? 'neutral' : ($coreVerificationValue <= 24 ? 'good' : 'warn'),
    ],
    [
        'icon'    => 'bi-pie-chart-fill',
        'value'   => $coreTransparencyValue === null ? 'Unavailable' : number_format($coreTransparencyValue, 1) . '%',
        'metric'  => 'report.transparency.value',
        'format'  => 'percent',
        'key'     => 'transparency',
        'label'   => 'Fund-Utilization Transparency Rate',
        'sub'     => formatCurrency((float)$coreKpis['util_ev_total']) . ' with evidence ÷ ' . formatCurrency((float)$coreKpis['util_spent_total']) . ' disbursed',
        'color'   => '#7c3aed',
        'bg'      => 'linear-gradient(135deg,#ede9fe,#f5f3ff)',
        'border'  => '#ddd6fe',
        'iconbg'  => '#7c3aed',
        'trend'   => $coreTransparencyValue !== null && $coreTransparencyValue >= 80 ? 'good' : ($coreTransparencyValue === null ? 'neutral' : 'warn'),
    ],
];
?>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px;margin-bottom:22px;">
<?php foreach ($kpi_cards as $kpi): ?>
<div style="background:<?= $kpi['bg'] ?>;border:1.5px solid <?= $kpi['border'] ?>;border-radius:16px;padding:20px 20px 16px;box-shadow:0 4px 16px rgba(0,0,0,.05);position:relative;overflow:hidden;transition:transform .15s,box-shadow .15s;"
     onmouseover="this.style.transform='translateY(-2px)';this.style.boxShadow='0 8px 24px rgba(0,0,0,.1)'"
     onmouseout="this.style.transform='none';this.style.boxShadow='0 4px 16px rgba(0,0,0,.05)'">
    <!-- Background circle decoration -->
    <div style="position:absolute;top:-20px;right:-20px;width:80px;height:80px;border-radius:50%;background:<?= $kpi['color'] ?>;opacity:.07;pointer-events:none;"></div>
    <!-- Icon -->
    <div style="display:inline-flex;align-items:center;justify-content:center;width:38px;height:38px;border-radius:10px;background:<?= $kpi['iconbg'] ?>;margin-bottom:12px;box-shadow:0 3px 8px rgba(0,0,0,.18);">
        <i class="bi <?= $kpi['icon'] ?>" style="color:white;font-size:.95rem;"></i>
    </div>
    <!-- Value -->
    <div data-live-metric="<?= $kpi['metric'] ?>" data-live-format="<?= $kpi['format'] ?>" style="font-size:1.9rem;font-weight:800;color:<?= $kpi['color'] ?>;letter-spacing:-.04em;line-height:1;margin-bottom:4px;">
        <?= $kpi['value'] ?>
    </div>
    <!-- Label -->
    <div style="font-size:.72rem;font-weight:700;color:#374151;margin-bottom:4px;line-height:1.3;">
        <?= $kpi['label'] ?>
    </div>
    <!-- Sub -->
    <div style="font-size:.68rem;color:#6b7280;line-height:1.4;">
        <?php if ($kpi['key'] === 'target'): ?>
            <span data-live-metric="report.target.reached" data-live-format="number"><?= $reached_target ?></span> of <span data-live-metric="report.target.evaluated" data-live-format="number"><?= $total_camps_eval ?></span> active/completed campaigns with raised_amount >= target_amount
        <?php elseif ($kpi['key'] === 'retention'): ?>
            <span data-live-metric="report.retention.repeat_donors" data-live-format="number"><?= $repeat_donors ?></span> of <span data-live-metric="report.retention.total_donors" data-live-format="number"><?= $total_donors ?></span> verified donors with &gt;1 verified donation
        <?php elseif ($kpi['key'] === 'verification'): ?>
            Donation created → transaction verified;
            <?php if ($coreKpis['email_available']): ?>
                <span data-live-metric="report.verification.ack_count" data-live-format="number"><?= (int)$coreKpis['ack_count'] ?></span> successful thank-you email logs
                <?php if ($coreAck['available']): ?>
                    (avg. <span data-live-metric="report.verification.ack_hours" data-live-format="hours"><?= number_format((float)$coreAck['value'], 1) ?>h</span> after verification)
                <?php endif; ?>
            <?php else: ?>
                email_logs unavailable for acknowledgement cross-check
            <?php endif; ?>
        <?php elseif ($kpi['key'] === 'transparency'): ?>
            <span data-live-metric="report.transparency.evidence_total" data-live-format="currency"><?= formatCurrency((float)$coreKpis['util_ev_total']) ?></span> with evidence ÷ <span data-live-metric="report.transparency.spent_total" data-live-format="currency"><?= formatCurrency((float)$coreKpis['util_spent_total']) ?></span> disbursed
        <?php else: ?>
            <?= $kpi['sub'] ?>
        <?php endif; ?>
    </div>
    <!-- Trend dot -->
    <div style="position:absolute;top:16px;right:16px;">
        <?php if ($kpi['trend'] === 'good'): ?>
        <span style="display:inline-flex;align-items:center;gap:4px;background:rgba(21,128,61,.1);color:#15803d;font-size:.62rem;font-weight:700;padding:3px 7px;border-radius:20px;border:1px solid rgba(21,128,61,.2);">
            <i class="bi bi-check-circle-fill" style="font-size:.6rem;"></i>On Target
        </span>
        <?php elseif ($kpi['trend'] === 'warn'): ?>
        <span style="display:inline-flex;align-items:center;gap:4px;background:rgba(217,119,6,.1);color:#d97706;font-size:.62rem;font-weight:700;padding:3px 7px;border-radius:20px;border:1px solid rgba(217,119,6,.2);">
            <i class="bi bi-exclamation-circle-fill" style="font-size:.6rem;"></i>Review
        </span>
        <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>
</div>

<section class="report-summary" aria-label="Fundraising summary">
    <div>
        <div class="report-summary-label">Total funds raised</div>
        <div class="report-summary-total" data-live-metric="report.total_raised" data-live-format="currency"><?= formatCurrency($total_raised) ?></div>
        <div class="report-summary-note">From donations verified by the finance team</div>
    </div>
    <div class="report-summary-details">
        <div class="report-summary-detail">
            <strong data-live-metric="report.total_donors" data-live-format="number"><?= number_format((int)$total_donors) ?></strong>
            <span>Donors</span>
        </div>
        <div class="report-summary-detail">
            <strong><span data-live-metric="report.active_campaigns" data-live-format="number"><?= (int)$active_campaigns ?></span> of <span data-live-metric="report.total_campaigns" data-live-format="number"><?= (int)$total_campaigns ?></span></strong>
            <span>Active campaigns</span>
        </div>
    </div>
</section>

<div class="row g-4 mb-4">
    <!-- Monthly Chart -->
    <div class="col-lg-8">
        <section class="report-chart-card">
            <div class="report-chart-heading">
                <h2 class="report-section-title">Monthly donation trend</h2>
                <p class="report-section-note">Verified donation amount and donation count, last 12 months</p>
            </div>
            <div class="report-chart-body">
                <?php if (!empty($m_labels)): ?>
                    <canvas id="monthlyChart" aria-label="Monthly donation trend chart"></canvas>
                <?php else: ?>
                    <div class="d-flex align-items-center justify-content-center h-100 text-muted" style="min-height:200px;">
                        <div class="text-center">
                            <p class="mb-0 small">No verified donation data available</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>
    <!-- Donation Channel -->
    <div class="col-lg-4">
        <section class="report-chart-card">
            <div class="report-chart-heading">
                <h2 class="report-section-title">Donations by channel</h2>
                <p class="report-section-note">Share of all-time verified donation value</p>
            </div>
            <div class="report-chart-body d-flex align-items-center justify-content-center">
                <?php if (!empty($ch_labels)): ?>
                    <canvas id="channelChart" aria-label="Donations by channel chart"></canvas>
                <?php else: ?>
                    <p class="mb-0 small text-muted">No verified donation data available</p>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>

<section class="report-indicators" aria-label="Additional report indicators">
    <div class="report-indicators-heading">
        <h2 class="report-section-title">Performance and operations</h2>
        <p class="report-section-note">Additional measures to put fundraising results in context</p>
    </div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Indicator</th>
                    <th>Result</th>
                    <th>Interpretation</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Campaign target attainment</td>
                    <td><?= (int)$reached_target ?> of <?= (int)$total_camps_eval ?> (<?= number_format((float)$target_attainment, 1) ?>%)</td>
                    <td>Active or completed campaigns that have reached their recorded target</td>
                </tr>
                <tr>
                    <td>Returning donors</td>
                    <td><?= (int)$repeat_donors ?> of <?= (int)$total_donors ?> (<?= number_format((float)$retention_rate, 1) ?>%)</td>
                    <td>Donors with more than one verified donation</td>
                </tr>
                <tr>
                    <td>Average donation</td>
                    <td><?= formatCurrency((float)$avg_donation_val) ?></td>
                    <td>Average amount per verified donation</td>
                </tr>
                <tr>
                    <td>ADV by donor type</td>
                    <td>
                        <?php
                        $advTypeParts = [];
                        foreach ($coreKpis['adv_by_donor_type'] as $donorType => $segment) {
                            $average = $segment['average'] !== null ? formatCurrency((float)$segment['average']) : 'Unavailable';
                            $advTypeParts[] = ucfirst($donorType) . ': ' . $average . ' (' . number_format((int)$segment['count']) . ' donations)';
                        }
                        echo htmlspecialchars($advTypeParts ? implode('; ', $advTypeParts) : 'Unavailable', ENT_QUOTES, 'UTF-8');
                        ?>
                    </td>
                    <td>Grouped by <code>donor_profiles.donor_type</code>; individual and organization totals only—no personal fields</td>
                </tr>
                <tr>
                    <td>ADV by channel</td>
                    <td>
                        <?php
                        $advChannelParts = [];
                        foreach ($coreKpis['adv_by_channel'] as $channel => $segment) {
                            $average = $segment['average'] !== null ? formatCurrency((float)$segment['average']) : 'Unavailable';
                            $advChannelParts[] = ucfirst(str_replace('_', ' ', $channel)) . ': ' . $average . ' (' . number_format((int)$segment['count']) . ' donations)';
                        }
                        echo htmlspecialchars($advChannelParts ? implode('; ', $advChannelParts) : 'Unavailable', ENT_QUOTES, 'UTF-8');
                        ?>
                    </td>
                    <td>Grouped by the fixed <code>donations.channel</code> enum—no personal fields</td>
                </tr>
                <tr>
                    <td>Fund allocation</td>
                    <td><?= formatCurrency($total_allocated) ?></td>
                    <td><?= htmlspecialchars($allocation_status_summary, ENT_QUOTES, 'UTF-8') ?>. <?= htmlspecialchars($allocation_comparison, ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
                <tr>
                    <td>Fund-utilization transparency</td>
                    <td><?= formatCurrency($util_ev_total) ?> of <?= formatCurrency($util_spent_total) ?> disbursed amount with valid evidence (<?= number_format($util_evidence_rate, 1) ?>%)</td>
                    <td>Valid evidence is a recorded evidence URL or a human-confirmed audit document; <?= $confirmedEvidenceDocuments ?> unique confirmed document(s). Mirrored disbursement and allocation records are counted once.</td>
                </tr>
                <tr>
                    <td>Email delivery success rate</td>
                    <td><?= $emailReportingAvailable
                        ? $email_sent . ' sent, ' . $email_failed . ' failed (' . number_format($email_rate, 1) . '% sent)'
                        : 'Unavailable (email_logs table is not installed)' ?></td>
                    <td>Successfully sent thank-you email logs ÷ all sent and failed thank-you email logs; source: <code>email_logs</code>.</td>
                </tr>
                <tr>
                    <td>Verification turnaround</td>
                    <td><?= $verification_h_val === null ? 'Unavailable' : number_format($verification_h_val, 1) . ' hours' ?></td>
                    <td>Average donation <code>created_at</code> to transaction <code>verified_at</code> for verified transactions. This does not measure email delivery.</td>
                </tr>
                <tr>
                    <td>Donor acknowledgement turnaround</td>
                    <td><?= !$emailReportingAvailable || $ack_turnaround_hours === null ? 'Unavailable' : number_format($ack_turnaround_hours, 1) . ' hours' ?></td>
                    <td>Average transaction <code>verified_at</code> to successful thank-you email <code>email_logs.created_at</code>; <?= number_format($acknowledgement_email_count) ?> sent email log(s). This does not measure verification time.</td>
                </tr>
                <tr>
                    <td>Transaction review</td>
                    <td><?= number_format((int)$verified_txns) ?> verified; <?= number_format((int)$pending_txns) ?> pending; <?= number_format((int)$rejected_txns) ?> rejected</td>
                    <td>Current transaction counts by finance review status</td>
                </tr>
                <tr>
                    <td>Donations marked as recurring</td>
                    <td><?= (int)$recurring_donors ?> of <?= (int)$total_donors_verified ?> donors (<?= number_format((float)$recurring_donor_rate, 1) ?>%); <?= formatCurrency((float)$recurring_revenue) ?></td>
                    <td>Verified donation records with a recurring frequency selected; this does not represent an automatic payment schedule</td>
                </tr>
            </tbody>
        </table>
    </div>
</section>

<p class="report-footnote">Figures are calculated from current database records. The monthly chart covers the last 12 months; the total and channel chart include all verified donations. Campaign raised amounts are recalculated from verified donation records, while allocations are summed from allocation records.</p>

<!-- Campaign Performance Table -->
<div class="table-card report-table mb-4">
    <div class="report-table-heading">
        <h2 class="report-section-title">Campaign performance</h2>
        <p class="report-section-note">Progress and allocation by campaign</p>
    </div>
    <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead>
                <tr>
                    <th>Campaign</th>
                    <th>Target</th>
                    <th>Verified raised</th>
                    <th>Progress</th>
                    <th>Verified donations</th>
                    <th>Recorded allocations</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($camp_perf && $camp_perf->num_rows > 0): ?>
                    <?php while($cp=$camp_perf->fetch_assoc()): $campaign_status_style = $campaign_status_styles[$cp['status']] ?? $campaign_status_styles['draft']; ?>
                    <tr>
                        <td class="fw-semibold"><?= htmlspecialchars($cp['title']) ?></td>
                        <td class="small"><?= formatCurrency($cp['target_amount']) ?></td>
                        <td class="fw-bold text-success"><?= formatCurrency($cp['raised_amount']) ?></td>
                        <td style="min-width:120px;">
                            <div class="progress mb-1" style="height:6px;">
                                <div class="progress-bar <?= $cp['pct']>=100?'bg-success':'' ?>" style="width:<?= min(100,$cp['pct']??0) ?>%"></div>
                            </div>
                            <div class="small text-muted"><?= number_format((float)$cp['pct'], 1) ?>%</div>
                        </td>
                        <td class="text-center"><?= $cp['donations'] ?></td>
                        <td><?= $cp['allocated'] ? formatCurrency($cp['allocated']) : '—' ?></td>
                        <td><span class="badge" style="<?= $campaign_status_style ?>"><?= htmlspecialchars(ucfirst($cp['status']), ENT_QUOTES, 'UTF-8') ?></span></td>
                    </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="7" class="text-center text-muted py-4">No campaigns yet</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script src="<?= SITE_URL ?>/assets/js/chart.umd.min.js"></script>
<script>
window.managerLiveCharts = window.managerLiveCharts || {};
// Monthly bar chart
<?php if (!empty($m_labels)): ?>
try {
(function () {
    var ctx = document.getElementById('monthlyChart');
    if (!ctx) { console.error('[Reports] monthlyChart canvas NOT FOUND'); return; }
    window.managerLiveCharts.reportMonthly = new Chart(ctx, {
        type: 'bar',
        data: {
            labels: <?= json_encode($m_labels) ?>,
            datasets: [
                {
                    label: 'Amount (VND)',
                    data: <?= json_encode($m_amounts) ?>,
                    backgroundColor: 'rgba(20,71,192,.7)',
                    borderColor: '#1447c0',
                    borderWidth: 0,
                    borderRadius: 6,
                    yAxisID: 'y'
                },
                {
                    label: 'Verified donations',
                    data: <?= json_encode($m_counts) ?>,
                    type: 'line',
                    borderColor: '#ef4444',
                    backgroundColor: 'rgba(239,68,68,.08)',
                    borderWidth: 2,
                    pointRadius: 4,
                    yAxisID: 'y1'
                }
            ]
        },
        options: {
            responsive: true,
            interaction: { mode: 'index', intersect: false },
            plugins: { legend: { position: 'top' } },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: { callback: function(v) { return new Intl.NumberFormat('vi-VN').format(v); } }
                },
                y1: {
                    beginAtZero: true,
                    position: 'right',
                    grid: { drawOnChartArea: false }
                }
            }
        }
    });
})();
} catch(e) { console.error('[Reports] monthlyChart error:', e); }
<?php endif; ?>

<?php if (!empty($ch_labels)): ?>
try {
(function () {
    var ctx = document.getElementById('channelChart');
    if (!ctx) { console.error('[Reports] channelChart canvas NOT FOUND'); return; }
    window.managerLiveCharts.channels = new Chart(ctx, {
        type: 'doughnut',
        data: {
            labels: <?= json_encode($ch_labels) ?>,
            datasets: [{
                data: <?= json_encode($ch_amounts) ?>,
                backgroundColor: ['#1447c0','#15803d','#d97706','#7c3aed','#0f766e'],
                borderWidth: 2,
                borderColor: '#fff',
                hoverOffset: 4
            }]
        },
        options: {
            responsive: true,
            cutout: '60%',
            plugins: { legend: { position: 'bottom', labels: { boxWidth: 9, padding: 10 } } }
        }
    });
})();
} catch(e) { console.error('[Reports] channelChart error:', e); }
<?php endif; ?>
</script>
<script src="<?= SITE_URL ?>/assets/js/manager-live-metrics.js"></script>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
