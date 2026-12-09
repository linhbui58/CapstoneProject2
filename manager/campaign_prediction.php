<?php
$pageTitle  = 'AI Fundraising Assistant';
$activePage = 'prediction';
require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/fundraising_assistant.php';
requireRole('manager');

$db = getApplicationDB();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$geminiConfigured = getGeminiConfig(false)['configured'];
$aiStrategyCampId = 0;
$aiStrategyText = '';
$aiStrategyError = '';

// ── Fetch campaigns ──────────────────────────────────
$campaigns = $db->query("
    SELECT c.id, c.title, c.target_amount, c.status, c.start_date, c.end_date,
           COALESCE(d.raised_amount,0) as raised_amount,
           DATEDIFF(c.end_date, CURDATE()) as days_left,
           DATEDIFF(CURDATE(), c.start_date) as days_elapsed,
           COALESCE(d.donation_count,0) as donation_count,
           COALESCE(d.unique_donors,0) as unique_donors,
           COALESCE(d.avg_donation,0) as avg_donation,
           CASE WHEN c.target_amount > 0
                THEN ROUND(COALESCE(d.raised_amount,0) / c.target_amount * 100,1)
                ELSE 0 END as pct_reached
    FROM campaigns c
    LEFT JOIN (
        SELECT campaign_id, SUM(amount) as raised_amount, COUNT(*) as donation_count,
               COUNT(DISTINCT donor_id) as unique_donors, AVG(amount) as avg_donation
        FROM donations
        WHERE status='verified' AND campaign_id IS NOT NULL
        GROUP BY campaign_id
    ) d ON d.campaign_id=c.id
    WHERE c.status IN ('active','draft')
    GROUP BY c.id
    ORDER BY raised_amount DESC, c.title ASC
");

$status_cfg = [
    'goal_reached'    => ['label' => 'Goal Reached',    'bg' => '#dcfce7', 'color' => '#15803d', 'border' => '#bbf7d0', 'icon' => 'bi-trophy'],
    'on_track'        => ['label' => 'On Track',        'bg' => '#dbeafe', 'color' => '#1447c0', 'border' => '#bfdbfe', 'icon' => 'bi-graph-up-arrow'],
    'needs_attention' => ['label' => 'Needs Attention', 'bg' => '#fef9c3', 'color' => '#d97706', 'border' => '#fde68a', 'icon' => 'bi-exclamation-circle'],
    'at_risk'         => ['label' => 'At Risk',         'bg' => '#fee2e2', 'color' => '#dc2626', 'border' => '#fecaca', 'icon' => 'bi-flag'],
];

// ── Build predictions & pattern analysis ─────────────
$summary = ['goal_reached'=>0,'on_track'=>0,'needs_attention'=>0,'at_risk'=>0];
$all_predictions = [];
$anomalyAlerts = [];
$poorProgressCount = 0;
$campaignMap = [];

if ($campaigns && $campaigns->num_rows > 0) {
    $campaigns->data_seek(0);
    while ($c = $campaigns->fetch_assoc()) {
        $pred = analyzeCampaignPerformance($c, $db);
        $summary[$pred['status']]++;
        $all_predictions[$c['id']] = $pred;
        $campaignMap[(int) $c['id']] = $c;
        if ($pred['is_poor_progress']) {
            $poorProgressCount++;
        }
        foreach ($pred['anomalies'] as $anom) {
            $anomalyAlerts[] = [
                'campaign_id'    => (int) $c['id'],
                'campaign_title' => $c['title'],
                'label'          => $anom['label'],
                'detail'         => $anom['detail'],
            ];
        }
    }
    $campaigns->data_seek(0);
}
$total_campaigns_analyzed = array_sum($summary);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ai_strategy') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $reqCampId = (int) ($_POST['campaign_id'] ?? 0);
    if (!is_string($csrfToken) || !hash_equals($_SESSION['csrf_token'], $csrfToken)) {
        $aiStrategyError = 'Invalid security token. Refresh the page and try again.';
    } elseif ($reqCampId > 0 && isset($campaignMap[$reqCampId], $all_predictions[$reqCampId])) {
        $aiStrategyCampId = $reqCampId;
        try {
            $aiStrategyText = generateCampaignStrategyWithGemini($campaignMap[$reqCampId], $all_predictions[$reqCampId]);
        } catch (Throwable $e) {
            $aiStrategyError = $e->getMessage();
        }
    }
}
?>

<style>
.prediction-heading { position:relative;display:flex;justify-content:space-between;align-items:center;gap:20px;margin-bottom:20px;padding:25px 28px;overflow:hidden;border:1px solid #dce8f2;border-radius:14px;background:linear-gradient(112deg,#f2f8ff 0%,#f6fbfa 58%,#fff 100%); }
.prediction-heading:after { position:absolute;top:-72px;right:120px;width:210px;height:210px;border:1px solid rgba(49,95,159,.09);border-radius:50%;box-shadow:0 0 0 26px rgba(49,95,159,.035),0 0 0 54px rgba(49,95,159,.025);content:"";pointer-events:none; }
.prediction-heading-copy,.prediction-heading-action { position:relative;z-index:1; }
.prediction-eyebrow { display:inline-flex;align-items:center;gap:7px;margin-bottom:8px;color:#426b92;font-size:.68rem;font-weight:700;letter-spacing:.1em;text-transform:uppercase; }
.prediction-heading h1 { margin:0;color:#172b45;font-size:1.55rem;font-weight:750;letter-spacing:-.035em; }
.prediction-heading p { margin:6px 0 0;color:#66788a;font-size:.82rem; }
.prediction-heading .prediction-count { color:#315f85;font-weight:700; }
.prediction-heading-action { flex:none;padding:9px 13px;border-color:#cad9e6;background:rgba(255,255,255,.8);color:#315f85; }
.prediction-summary { display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:20px; }
.prediction-summary-item { display:flex;align-items:center;gap:13px;min-width:0;padding:15px 17px;border:1px solid #e1e8ef;border-left:3px solid var(--status-color);border-radius:11px;background:linear-gradient(135deg,var(--status-bg),#fff 105%);box-shadow:0 3px 10px rgba(23,43,69,.035); }
.prediction-summary-icon { display:grid;width:38px;height:38px;flex:0 0 38px;place-items:center;border:1px solid rgba(23,43,69,.07);border-radius:11px;background:rgba(255,255,255,.72);color:var(--status-color);font-size:1rem; }
.prediction-summary-value { color:#172b45;font-size:1.35rem;font-weight:750;line-height:1.05; }
.prediction-summary-label { margin-top:4px;color:#637386;font-size:.73rem;font-weight:550; }
.prediction-table-wrap { overflow:hidden;border:1px solid #e1e8ef;border-radius:13px;background:#fff;box-shadow:0 5px 20px rgba(23,43,69,.045); }
.prediction-table-heading { display:flex;justify-content:space-between;align-items:center;gap:16px;padding:18px 21px;border-bottom:1px solid #e9eef3;background:linear-gradient(100deg,#fff,#f8fbfd); }
.prediction-table-heading h2 { margin:0;color:#233a54;font-size:1rem;font-weight:700;letter-spacing:-.01em; }
.prediction-table-heading p { margin:4px 0 0;color:#728195;font-size:.76rem; }
.prediction-table-hint { display:flex;align-items:center;gap:7px;color:#758599;font-size:.71rem; }
.prediction-table { width:100%;min-width:800px;border-collapse:separate;border-spacing:0; }
.prediction-table th { padding:11px 14px;border-bottom:1px solid #e8edf2;background:#f5f8fb;color:#718094;text-align:left;font-size:.65rem;font-weight:700;text-transform:uppercase;letter-spacing:.065em;white-space:nowrap; }
.prediction-table td { padding:14px;border-bottom:1px solid #edf1f5;color:#425267;vertical-align:middle;font-size:.77rem; }
.prediction-table tbody tr { transition:background-color .16s ease; }
.prediction-table tbody tr:hover { background:#f8fbfd; }
.prediction-table tbody tr:last-child td { border-bottom:0; }
.prediction-campaign { min-width:190px;color:#243b55!important;font-weight:700!important; }
.prediction-campaign small { display:block;margin-top:5px;color:#8290a0;font-size:.68rem;font-weight:450; }
.prediction-status { display:inline-flex;align-items:center;gap:6px;padding:5px 9px;border:1px solid var(--status-border);border-radius:20px;background:var(--status-bg);color:var(--status-color);font-size:.68rem;font-weight:700;white-space:nowrap; }
.prediction-status:before { width:6px;height:6px;border-radius:50%;background:currentColor;content:""; }
.prediction-progress { min-width:140px; }
.prediction-progress-label { display:flex;justify-content:space-between;gap:8px;margin-bottom:7px;color:#65758a;font-size:.69rem; }
.prediction-progress-label strong { color:#354b64;font-size:.71rem;font-weight:700; }
.prediction-progress-track { height:7px;background:#e9eef3;border-radius:10px;overflow:hidden; }
.prediction-progress-fill { height:100%;border-radius:10px;background:linear-gradient(90deg,#5ba4bd,#327b9d);transition:width .3s ease; }
.prediction-forecast { color:#243b55!important;font-size:.8rem!important;font-weight:750!important;white-space:nowrap; }
.prediction-forecast small { display:block;margin-top:4px;color:#8190a1;font-size:.68rem;font-weight:500; }
.prediction-details summary { display:inline-flex;align-items:center;gap:6px;padding:6px 9px;border:1px solid #dbe5ee;border-radius:7px;background:#f7fafc;color:#3b688d;font-size:.71rem;font-weight:700;cursor:pointer;list-style:none;white-space:nowrap; }
.prediction-details summary::-webkit-details-marker { display:none; }
.prediction-details summary:after { content:"+";font-size:.9rem;line-height:1; }
.prediction-details[open] summary:after { content:"−"; }
.prediction-details-content { padding:16px 18px;border-top:1px solid #e9eef3;background:linear-gradient(120deg,#f8fbfd,#fff); }
.prediction-detail-grid { display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px 22px; }
.prediction-detail-label { color:#7b8999;font-size:.67rem; }
.prediction-detail-value { margin-top:4px;color:#2f4660;font-size:.78rem;font-weight:700; }
.prediction-detail-insight { margin-top:14px;padding:11px 13px;border-left:3px solid #77a5b8;border-radius:0 7px 7px 0;background:#f0f7f9;color:#526b7d;font-size:.74rem;line-height:1.55; }
.prediction-empty { padding:48px 20px!important;color:#66788a!important;text-align:center; }
.prediction-method { display:flex;gap:11px;margin-top:15px;padding:14px 16px;border:1px solid #e1eaf0;border-radius:10px;background:#f7fafc;color:#6d7d8e;font-size:.73rem;line-height:1.6; }
.prediction-method-icon { flex:0 0 auto;margin-top:1px;color:#50809b;font-size:1rem; }
.prediction-method strong { color:#344c64; }
@media (max-width:767.98px) {
    .prediction-heading { align-items:flex-start;padding:20px 18px; }
    .prediction-heading h1 { font-size:1.3rem; }
    .prediction-heading:after { right:-90px; }
    .prediction-heading-action { align-self:flex-start;padding:8px 10px;font-size:.7rem; }
    .prediction-summary { grid-template-columns:repeat(2,minmax(0,1fr));gap:9px; }
    .prediction-summary-item { gap:9px;padding:12px 11px; }
    .prediction-summary-icon { width:32px;height:32px;flex-basis:32px;border-radius:9px; }
    .prediction-summary-value { font-size:1.18rem; }
    .prediction-summary-label { font-size:.68rem; }
    .prediction-table-heading { align-items:flex-start;padding:15px; }
    .prediction-table-hint { display:none; }
    .prediction-table { min-width:0;display:block; }
    .prediction-table thead { display:none; }
    .prediction-table tbody { display:grid;gap:11px;padding:11px;background:#f5f8fb; }
    .prediction-table tbody tr { display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:0 12px;padding:12px;border:1px solid #e2e9f0;border-radius:10px;background:#fff;box-shadow:0 2px 6px rgba(23,43,69,.035); }
    .prediction-table tbody tr:hover { background:#fff; }
    .prediction-table td { min-width:0;padding:9px 4px;border-bottom:1px solid #f0f3f6;font-size:.74rem; }
    .prediction-table td:before { display:block;margin-bottom:6px;color:#8290a0;font-size:.61rem;font-weight:700;letter-spacing:.055em;text-transform:uppercase;content:attr(data-label); }
    .prediction-table td.prediction-campaign { grid-column:1/-1;padding-top:4px;font-size:.83rem!important; }
    .prediction-table td.prediction-campaign:before { content:none; }
    .prediction-table td:nth-child(2) { grid-column:1/-1;padding-top:5px; }
    .prediction-table td:nth-child(3),.prediction-table td:nth-child(4) { grid-column:1/-1; }
    .prediction-table td:nth-child(7) { grid-column:1/-1;border-bottom:0; }
    .prediction-campaign small { font-size:.67rem; }
    .prediction-progress { min-width:0; }
    .prediction-details-content { padding:13px 10px; }
    .prediction-detail-grid { grid-template-columns:repeat(2,minmax(0,1fr));gap:13px 10px; }
    .prediction-detail-value { font-size:.73rem;overflow-wrap:anywhere; }
    .prediction-empty { grid-column:1/-1; }
}
@media (max-width:380px) {
    .prediction-heading { flex-direction:column;gap:12px; }
    .prediction-heading-action { align-self:flex-start; }
}
</style>

<section class="prediction-heading">
    <div class="prediction-heading-copy">
        <div class="prediction-eyebrow"><i class="bi bi-stars"></i> AI FUNDRAISING ASSISTANT</div>
        <h1>Campaign performance &amp; forecast</h1>
        <p>Historical attainment vs. statistical &amp; AI projections · <span class="prediction-count"><?= $total_campaigns_analyzed ?> campaigns analysed</span></p>
    </div>
    <a href="<?= SITE_URL ?>/manager/reports.php" class="prediction-heading-action btn btn-outline-secondary btn-sm">
        <i class="bi bi-bar-chart-line me-1"></i>Fundraising report
    </a>
</section>

<div class="alert alert-info py-2 small mb-3">
    <strong>Data Transparency:</strong> Columns labeled <em>Actual / Historical</em> reflect verified database records. Columns labeled <em>Estimated / AI</em> are statistical projections or advisory recommendations and not guaranteed outcomes.
</div>

<?php if ($aiStrategyError !== ''): ?>
    <div class="alert alert-danger py-2 small"><?= htmlspecialchars($aiStrategyError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
<?php endif; ?>
<?php if ($aiStrategyText !== '' && isset($campaignMap[$aiStrategyCampId])): ?>
    <div class="card border-0 shadow-sm mb-3" style="border-left:4px solid #7c3aed !important;">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <strong class="text-primary"><i class="bi bi-stars me-1"></i>AI Strategy Brief: <?= htmlspecialchars($campaignMap[$aiStrategyCampId]['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong>
                <span class="badge bg-primary-subtle text-primary">AI-Generated Recommendation</span>
            </div>
            <div class="small text-secondary"><?= nl2br(htmlspecialchars($aiStrategyText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></div>
        </div>
    </div>
<?php endif; ?>

<?php if ($anomalyAlerts !== [] || $poorProgressCount > 0): ?>
<div class="card border-0 shadow-sm mb-3" style="border-left:4px solid #d97706 !important;">
    <div class="card-body py-3">
        <div class="fw-bold small text-warning-emphasis mb-2">
            <i class="bi bi-exclamation-triangle-fill me-1"></i>
            Pattern &amp; Progress Alerts (<?= $poorProgressCount ?> campaign(s) behind pace · <?= count($anomalyAlerts) ?> unusual pattern(s))
        </div>
        <?php if ($anomalyAlerts !== []): ?>
            <ul class="mb-0 ps-3 small text-secondary">
                <?php foreach ($anomalyAlerts as $al): ?>
                    <li><strong><?= htmlspecialchars($al['campaign_title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong> — <span class="badge bg-warning-subtle text-warning-emphasis"><?= htmlspecialchars($al['label'], ENT_QUOTES, 'UTF-8') ?></span> <?= htmlspecialchars($al['detail'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <div class="small text-muted">Review campaigns marked <em>Needs Attention</em> or <em>At Risk</em> below for recommended actions.</div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<section class="prediction-summary" aria-label="Campaign forecast summary">
    <?php foreach ($status_cfg as $key => $cfg): ?>
    <div class="prediction-summary-item" style="--status-color:<?= $cfg['color'] ?>;--status-bg:<?= $cfg['bg'] ?>;">
        <span class="prediction-summary-icon" aria-hidden="true"><i class="bi <?= $cfg['icon'] ?>"></i></span>
        <div>
            <div class="prediction-summary-value"><?= (int)$summary[$key] ?></div>
            <div class="prediction-summary-label"><?= htmlspecialchars($cfg['label'], ENT_QUOTES, 'UTF-8') ?></div>
        </div>
    </div>
    <?php endforeach; ?>
</section>

<section class="prediction-table-wrap">
    <header class="prediction-table-heading">
        <div>
            <h2>Campaign outlook</h2>
            <p>Current verified donations compared with the estimated result at the campaign end date</p>
        </div>
        <div class="prediction-table-hint"><i class="bi bi-info-circle"></i>Select “Details” for supporting figures</div>
    </header>
    <div class="table-responsive">
        <table class="prediction-table">
            <thead>
                <tr>
                    <th>Campaign</th>
                    <th>Outlook (Est.)</th>
                    <th>Actual Progress (Historical)</th>
                    <th>Forecast at End (Est.)</th>
                    <th>Target Probability (Est.)</th>
                    <th>Daily Pace (Est.)</th>
                    <th>Days Left</th>
                    <th>Details &amp; Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($campaigns && $campaigns->num_rows > 0): ?>
                    <?php
                    $campaigns->data_seek(0);
                    while ($c = $campaigns->fetch_assoc()):
                        $pred = $all_predictions[$c['id']];
                        $cfg = $status_cfg[$pred['status']];
                        $pct_current = (float)$c['pct_reached'];
                        $pct_current_bar = min(100, max(0, $pct_current));
                        $pct_projected_bar = min(100, max(0, (float)$pred['proj_pct']));
                        $days_left = max(0, (int)$c['days_left']);
                    ?>
                    <tr>
                        <td class="prediction-campaign" data-label="Campaign">
                            <?= htmlspecialchars($c['title'], ENT_QUOTES, 'UTF-8') ?>
                            <small><?= htmlspecialchars(date('d M Y', strtotime($c['start_date'])), ENT_QUOTES, 'UTF-8') ?> – <?= htmlspecialchars(date('d M Y', strtotime($c['end_date'])), ENT_QUOTES, 'UTF-8') ?></small>
                        </td>
                        <td data-label="Forecast status">
                            <span class="prediction-status" style="--status-bg:<?= $cfg['bg'] ?>;--status-border:<?= $cfg['border'] ?>;--status-color:<?= $cfg['color'] ?>;">
                                <?= htmlspecialchars($cfg['label'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </td>
                        <td data-label="Current progress">
                            <div class="prediction-progress">
                                <div class="prediction-progress-label">
                                    <span><?= formatCurrency((float)$c['raised_amount']) ?></span>
                                    <strong><?= number_format($pct_current, 1) ?>%</strong>
                                </div>
                                <div class="prediction-progress-track" aria-label="<?= number_format($pct_current, 1) ?> percent of target">
                                    <div class="prediction-progress-fill" style="width:<?= $pct_current_bar ?>%;"></div>
                                </div>
                            </div>
                        </td>
                        <td class="prediction-forecast" data-label="Forecast at end date">
                            <?= formatCurrency((float)$pred['projected']) ?>
                            <small><?= number_format((float)$pred['proj_pct'], 1) ?>% of <?= formatCurrency((float)$c['target_amount']) ?></small>
                            <?php if ($pred['conf_range'] > 0): ?>
                            <small style="color:#94a3b8;font-size:.64rem;display:block;margin-top:2px;">
                                Range: <?= number_format($pred['proj_low_pct'],1) ?>% – <?= number_format($pred['proj_high_pct'],1) ?>%
                            </small>
                            <?php endif; ?>
                            <div class="prediction-progress-track mt-2" aria-label="<?= number_format((float)$pred['proj_pct'], 1) ?> percent projected">
                                <div class="prediction-progress-fill" style="width:<?= $pct_projected_bar ?>%;background:<?= $cfg['color'] ?>;"></div>
                            </div>
                        </td>
                        <td data-label="Target probability (est.)">
                            <?php
                            $prob = (int) $pred['probability'];
                            $probColor = $prob >= 75 ? '#15803d' : ($prob >= 45 ? '#d97706' : '#dc2626');
                            ?>
                            <div style="font-weight:800;color:<?= $probColor ?>;"><?= $prob ?>%</div>
                            <small style="color:#94a3b8;font-size:.64rem;">AI/Stat Est.</small>
                        </td>
                        <td data-label="Daily average">
                            <?= formatCurrency((float)$pred['daily_rate']) ?>
                            <small class="d-block" style="color:#94a3b8;font-size:.65rem;">
                                <?php if ($pred['method'] === 'weighted_7d_30d'): ?>
                                WMA (7d×0.6 + 30d×0.4)
                                <?php elseif ($pred['method'] === 'straight_30d'): ?>
                                30-day avg
                                <?php else: ?>
                                All-time avg
                                <?php endif; ?>
                            </small>
                        </td>
                        <td data-label="Days left"><?= $days_left ?></td>
                        <td data-label="Supporting figures">
                            <details class="prediction-details">
                                <summary><i class="bi bi-list-ul"></i> Details</summary>
                                <div class="prediction-details-content">
                                    <div class="prediction-detail-grid">
                                        <div>
                                            <div class="prediction-detail-label">Fundraising target</div>
                                            <div class="prediction-detail-value"><?= formatCurrency((float)$c['target_amount']) ?></div>
                                        </div>
                                        <div>
                                            <div class="prediction-detail-label">Verified donations</div>
                                            <div class="prediction-detail-value"><?= number_format((int)$c['donation_count']) ?></div>
                                        </div>
                                        <div>
                                            <div class="prediction-detail-label">Unique donors</div>
                                            <div class="prediction-detail-value"><?= number_format((int)$c['unique_donors']) ?></div>
                                        </div>
                                        <div>
                                            <div class="prediction-detail-label">Average donation</div>
                                            <div class="prediction-detail-value"><?= formatCurrency((float)$c['avg_donation']) ?></div>
                                        </div>
                                        <div>
                                            <div class="prediction-detail-label">7-day daily rate</div>
                                            <div class="prediction-detail-value"><?= $pred['rate_7d'] !== null ? formatCurrency($pred['rate_7d']) : '—' ?>/day</div>
                                        </div>
                                        <div>
                                            <div class="prediction-detail-label">30-day daily rate</div>
                                            <div class="prediction-detail-value"><?= $pred['rate_30d'] !== null ? formatCurrency($pred['rate_30d']) : '—' ?>/day</div>
                                        </div>
                                        <div>
                                            <div class="prediction-detail-label">WMA daily rate used</div>
                                            <div class="prediction-detail-value"><?= formatCurrency($pred['daily_rate']) ?>/day</div>
                                        </div>
                                        <?php if ($pred['conf_range'] > 0): ?>
                                        <div>
                                            <div class="prediction-detail-label">Forecast range (±1σ)</div>
                                            <div class="prediction-detail-value"><?= number_format($pred['proj_low_pct'],1) ?>% – <?= number_format($pred['proj_high_pct'],1) ?>%</div>
                                        </div>
                                        <?php endif; ?>
                                        <div>
                                            <div class="prediction-detail-label">Projected remaining amount</div>
                                            <div class="prediction-detail-value"><?= formatCurrency(max(0, (float)$c['target_amount'] - (float)$pred['projected'])) ?></div>
                                        </div>
                                        <div>
                                            <div class="prediction-detail-label">Estimated time to target</div>
                                            <div class="prediction-detail-value"><?= $pred['days_to_target'] > 0 ? number_format((int)$pred['days_to_target']) . ' days' : ((float)$c['raised_amount'] >= (float)$c['target_amount'] ? 'Target reached' : 'Not currently estimated') ?></div>
                                        </div>
                                        <div>
                                            <div class="prediction-detail-label">Elapsed days</div>
                                            <div class="prediction-detail-value"><?= max(0, (int)$c['days_elapsed']) ?> days</div>
                                        </div>
                                    </div>
                                    <div class="prediction-detail-insight">
                                        <strong>Estimated Outlook:</strong>
                                        <?php if ($pred['status'] === 'goal_reached'): ?>
                                            Verified donations have reached the campaign target.
                                        <?php elseif ($pred['status'] === 'on_track'): ?>
                                            At the observed average daily rate, projected fundraising reaches at least 90% of the target by the scheduled end date.
                                        <?php elseif ($pred['status'] === 'needs_attention'): ?>
                                            At the observed average daily rate, projected fundraising reaches 60–89% of the target. Review campaign activity and remaining time.
                                        <?php else: ?>
                                            At the observed average daily rate, projected fundraising reaches less than 60% of the target. Review campaign activity and remaining time.
                                        <?php endif; ?>
                                    </div>
                                    <div class="mt-3">
                                        <div class="small fw-bold text-dark mb-1"><i class="bi bi-lightbulb me-1 text-warning"></i>Actionable Recommendations</div>
                                        <ul class="small text-secondary mb-2 ps-3">
                                            <?php foreach ($pred['recommendations'] as $rec): ?>
                                                <li><?= htmlspecialchars($rec, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
                                            <?php endforeach; ?>
                                        </ul>
                                        <?php if ($geminiConfigured): ?>
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="action" value="ai_strategy">
                                                <input type="hidden" name="campaign_id" value="<?= (int) $c['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-primary">
                                                    <i class="bi bi-stars me-1"></i>Generate AI Strategy Brief
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span class="small text-muted">Configure <code>GEMINI_API_KEY</code> to enable on-demand AI strategy briefs.</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </details>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="8" class="prediction-empty">No active or draft campaigns are available for forecasting.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<aside class="prediction-method">
    <i class="prediction-method-icon bi bi-lightbulb" aria-hidden="true"></i>
    <div><strong>How forecasts are calculated:</strong> This page uses a <strong>Weighted Moving Average (WMA)</strong> model: when sufficient data exists, the daily rate is computed as <em>0.6 × (7-day avg) + 0.4 × (30-day avg)</em>, giving more weight to recent fundraising momentum. When recent data is sparse the model falls back to a 30-day or all-time straight-line average. The forecast range (±) is derived from the standard deviation of daily donation totals over the past 14 days projected forward — wider ranges indicate more variable donation patterns. The model assumes the observed pace continues and does not account for planned fundraising events or seasonal factors.</div>
</aside>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
