<?php
require_once dirname(__DIR__) . '/includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isLoggedIn() || ($_SESSION['user_role'] ?? '') !== 'manager') {
    http_response_code(403);
    echo json_encode(['error' => 'Manager access required.']);
    exit;
}

function managerLiveQueryRow(mysqli $db, string $sql): array
{
    $result = $db->query($sql);
    if (!$result) {
        throw new RuntimeException('Unable to load manager live metrics: ' . $db->error);
    }

    $row = $result->fetch_assoc() ?: [];
    $result->free();
    return $row;
}

function managerLiveChartRows(mysqli $db, string $interval): array
{
    $labelFormat = $interval === '6' ? '%b' : '%b %Y';
    $result = $db->query(
        "SELECT DATE_FORMAT(created_at, '{$labelFormat}') AS label,
                DATE_FORMAT(created_at, '%Y-%m') AS ym,
                COUNT(*) AS cnt,
                COALESCE(SUM(amount), 0) AS total
         FROM donations
         WHERE status = 'verified'
           AND created_at >= DATE_SUB(NOW(), INTERVAL {$interval} MONTH)
           AND created_at <= NOW()
         GROUP BY ym, label
         ORDER BY ym ASC"
    );
    if (!$result) {
        throw new RuntimeException('Unable to load manager live chart data: ' . $db->error);
    }

    $chart = ['labels' => [], 'amounts' => [], 'counts' => []];
    while ($row = $result->fetch_assoc()) {
        $chart['labels'][] = $row['label'];
        $chart['amounts'][] = (float) $row['total'];
        $chart['counts'][] = (int) $row['cnt'];
    }
    $result->free();
    return $chart;
}

function managerLiveRecentDonations(mysqli $db): array
{
    $result = $db->query(
        "SELECT d.id, d.amount, d.status, d.is_anonymous, d.created_at,
                u.name AS donor_name, c.title AS campaign_title
         FROM donations d
         JOIN users u ON u.id = d.donor_id
         LEFT JOIN campaigns c ON c.id = d.campaign_id
         ORDER BY d.created_at DESC, d.id DESC
         LIMIT 7"
    );
    if (!$result) {
        throw new RuntimeException('Unable to load recent donations: ' . $db->error);
    }

    $donations = [];
    while ($row = $result->fetch_assoc()) {
        $isAnonymous = (int) $row['is_anonymous'] === 1;
        $donations[] = [
            'id' => (int) $row['id'],
            'donor_name' => $isAnonymous ? null : (string) $row['donor_name'],
            'is_anonymous' => $isAnonymous,
            'campaign_title' => $row['campaign_title'] !== null ? (string) $row['campaign_title'] : null,
            'amount' => (float) $row['amount'],
            'status' => (string) $row['status'],
            'created_at' => (string) $row['created_at'],
        ];
    }
    $result->free();

    return $donations;
}

try {
    $db = getApplicationDB();
    require_once dirname(__DIR__) . '/includes/kpi_helper.php';

    $totals = managerLiveQueryRow(
        $db,
        "SELECT
            (SELECT COALESCE(SUM(amount), 0) FROM donations WHERE status = 'verified') AS total_raised,
            (SELECT COUNT(DISTINCT donor_id) FROM donations WHERE status = 'verified') AS total_donors,
            (SELECT COUNT(*) FROM campaigns WHERE status = 'active') AS active_campaigns,
            (SELECT COUNT(*) FROM transactions WHERE verification_status = 'pending_verification') AS pending_verifications,
            (SELECT COUNT(*) FROM donations) AS total_donations,
            (SELECT COALESCE(SUM(amount), 0) FROM fund_allocations) AS total_allocated,
            (SELECT COUNT(DISTINCT donor_id) FROM donations WHERE frequency <> 'one_time' AND status = 'verified') AS recurring_donors,
            (SELECT COUNT(*) FROM campaigns) AS total_campaigns"
    );
    $core = computeDashboardKpis($db, null, null);
    $channelsResult = $db->query(
        "SELECT channel, COALESCE(SUM(amount), 0) AS total
         FROM donations
         WHERE status = 'verified'
         GROUP BY channel
         ORDER BY total DESC"
    );
    if (!$channelsResult) {
        throw new RuntimeException('Unable to load manager live channel data: ' . $db->error);
    }
    $channels = ['labels' => [], 'amounts' => []];
    while ($row = $channelsResult->fetch_assoc()) {
        $channels['labels'][] = ucfirst(str_replace('_', ' ', (string) $row['channel']));
        $channels['amounts'][] = (float) $row['total'];
    }
    $channelsResult->free();
    $recentDonations = managerLiveRecentDonations($db);

    $totalDonors = (int) $totals['total_donors'];
    $recurringDonors = (int) $totals['recurring_donors'];
    $targetKpi = $core['kpis']['target_attainment'];
    $retentionKpi = $core['kpis']['donor_retention'];
    $averageKpi = $core['kpis']['avg_donation'];
    $transparencyKpi = $core['kpis']['fund_transparency'];
    $verificationKpi = $core['kpis']['verification_turnaround'];
    $ackKpi = $core['kpis']['ack_turnaround'];

    echo json_encode([
        'updated_at' => date(DATE_ATOM),
        'recent_donations' => $recentDonations,
        'dashboard' => [
            'total_raised' => (float) $totals['total_raised'],
            'total_donors' => $totalDonors,
            'active_campaigns' => (int) $totals['active_campaigns'],
            'pending_verifications' => (int) $totals['pending_verifications'],
            'total_donations' => (int) $totals['total_donations'],
            'total_allocated' => (float) $totals['total_allocated'],
            'recurring_donors' => $recurringDonors,
            'recurring_donor_rate' => $totalDonors > 0 ? round(($recurringDonors / $totalDonors) * 100, 1) : 0,
            'core' => [
                'target_attainment' => $targetKpi['available'] ? (float) $targetKpi['value'] : null,
                'donor_retention' => $retentionKpi['available'] ? (float) $retentionKpi['value'] : null,
                'average_donation' => $averageKpi['available'] ? (float) $averageKpi['value'] : null,
                'fund_transparency' => $transparencyKpi['available'] ? (float) $transparencyKpi['value'] : null,
                'verification_turnaround' => $verificationKpi['available'] ? (float) $verificationKpi['value'] : null,
            ],
        ],
        'report' => [
            'total_raised' => (float) $totals['total_raised'],
            'total_donors' => $totalDonors,
            'active_campaigns' => (int) $totals['active_campaigns'],
            'total_campaigns' => (int) $totals['total_campaigns'],
            'target' => [
                'value' => $targetKpi['available'] ? (float) $targetKpi['value'] : null,
                'reached' => (int) $core['reached_target'],
                'evaluated' => (int) $core['total_camps_eval'],
            ],
            'retention' => [
                'value' => $retentionKpi['available'] ? (float) $retentionKpi['value'] : null,
                'repeat_donors' => (int) $core['repeat_donors'],
                'total_donors' => $totalDonors,
            ],
            'average_donation' => $averageKpi['available'] ? (float) $averageKpi['value'] : null,
            'verification' => [
                'value' => $verificationKpi['available'] ? (float) $verificationKpi['value'] : null,
                'ack_count' => (int) $core['ack_count'],
                'ack_hours' => $ackKpi['available'] ? (float) $ackKpi['value'] : null,
                'email_available' => (bool) $core['email_available'],
            ],
            'transparency' => [
                'value' => $transparencyKpi['available'] ? (float) $transparencyKpi['value'] : null,
                'evidence_total' => (float) $core['util_ev_total'],
                'spent_total' => (float) $core['util_spent_total'],
            ],
        ],
        'charts' => [
            'dashboard_monthly' => managerLiveChartRows($db, '6'),
            'report_monthly' => managerLiveChartRows($db, '12'),
            'channels' => $channels,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    error_log('Manager live metrics error: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Unable to refresh manager metrics.']);
}
