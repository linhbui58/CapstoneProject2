<?php

require_once __DIR__ . '/verification_helper.php';

/**
 * Validate optional YYYY-MM-DD date range inputs.
 */
function parseReportDateRange(?string $startInput, ?string $endInput): array
{
    $parse = static function (?string $val): ?string {
        $val = trim((string) $val);
        if ($val === '') {
            return null;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $val);
        $errs = DateTimeImmutable::getLastErrors();
        if ($dt === false || ($errs !== false && ($errs['warning_count'] > 0 || $errs['error_count'] > 0))) {
            return null;
        }
        return $dt->format('Y-m-d');
    };

    $start = $parse($startInput);
    $end   = $parse($endInput);

    if ($start !== null && $end !== null && $end < $start) {
        [$start, $end] = [$end, $start];
    }

    return [
        'start' => $start,
        'end'   => $end,
        'label' => ($start || $end)
            ? (($start ?: 'Beginning') . ' to ' . ($end ?: 'Today'))
            : 'All Time',
    ];
}

/**
 * Build SQL date predicate and bind types/params for a timestamp/date column.
 */
function buildDateRangeFilter(string $column, ?string $start, ?string $end, bool $isDatetime = true): array
{
    $clauses = [];
    $types = '';
    $params = [];

    if ($start !== null) {
        $clauses[] = $column . ' >= ?';
        $types .= 's';
        $params[] = $isDatetime ? $start . ' 00:00:00' : $start;
    }
    if ($end !== null) {
        $clauses[] = $column . ' <= ?';
        $types .= 's';
        $params[] = $isDatetime ? $end . ' 23:59:59' : $end;
    }

    return [
        'sql'    => $clauses !== [] ? implode(' AND ', $clauses) : '1=1',
        'types'  => $types,
        'params' => $params,
    ];
}

function runPreparedSingleRow(mysqli $db, string $sql, string $types = '', array $params = []): array
{
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare KPI query: ' . $db->error);
    }
    if ($types !== '' && !$stmt->bind_param($types, ...$params)) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to bind KPI query: ' . $err);
    }
    $stmt->execute();
    $rows = stmtFetchAllAssoc($stmt);
    $stmt->close();

    return $rows[0] ?? [];
}

function runPreparedAllRows(mysqli $db, string $sql, string $types = '', array $params = []): array
{
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare KPI list query: ' . $db->error);
    }
    if ($types !== '' && !$stmt->bind_param($types, ...$params)) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to bind KPI list query: ' . $err);
    }
    $stmt->execute();
    $rows = stmtFetchAllAssoc($stmt);
    $stmt->close();

    return $rows;
}

/**
 * Compute the 5 documented KPIs and supporting metrics for the given date range.
 * Missing or zero-denominator KPIs are explicitly marked available=false ("Unavailable")
 * along with the missing data reason.
 */
function computeDashboardKpis(mysqli $db, ?string $start, ?string $end): array
{
    $donRange = buildDateRangeFilter('d.created_at', $start, $end, true);
    $allocRange = buildDateRangeFilter('fa.allocation_date', $start, $end, false);
    $txnRange = buildDateRangeFilter('t.created_at', $start, $end, true);
    $campRange = buildDateRangeFilter('c.start_date', $start, $end, false);

    // Core donation aggregates
    $donSummary = runPreparedSingleRow(
        $db,
        "SELECT COUNT(*) AS verified_cnt,
                COALESCE(SUM(d.amount), 0) AS total_raised,
                COUNT(DISTINCT d.donor_id) AS total_donors,
                AVG(d.amount) AS avg_donation,
                COALESCE(SUM(CASE WHEN d.campaign_id IS NOT NULL THEN d.amount ELSE 0 END), 0) AS campaign_raised
         FROM donations d
         WHERE d.status = 'verified' AND {$donRange['sql']}",
        $donRange['types'],
        $donRange['params']
    );

    $verifiedCount  = (int) ($donSummary['verified_cnt'] ?? 0);
    $totalRaised    = (float) ($donSummary['total_raised'] ?? 0);
    $totalDonors    = (int) ($donSummary['total_donors'] ?? 0);
    $avgDonation    = $donSummary['avg_donation'] !== null ? (float) $donSummary['avg_donation'] : null;
    $campaignRaised = (float) ($donSummary['campaign_raised'] ?? 0);

    // 1. Campaign Target Attainment Rate
    $campSubFilter = buildDateRangeFilter('d.created_at', $start, $end, true);
    $campStats = runPreparedSingleRow(
        $db,
        "SELECT COUNT(*) AS total_eval,
                COALESCE(SUM(CASE WHEN c.target_amount > 0 AND COALESCE(dsum.raised, 0) >= c.target_amount THEN 1 ELSE 0 END), 0) AS reached
         FROM campaigns c
         LEFT JOIN (
             SELECT d.campaign_id, SUM(d.amount) AS raised
             FROM donations d
             WHERE d.status = 'verified' AND d.campaign_id IS NOT NULL AND {$campSubFilter['sql']}
             GROUP BY d.campaign_id
         ) dsum ON dsum.campaign_id = c.id
         WHERE c.status IN ('active', 'completed') AND {$campRange['sql']}",
        $campSubFilter['types'] . $campRange['types'],
        array_merge($campSubFilter['params'], $campRange['params'])
    );
    $totalCampsEval = (int) ($campStats['total_eval'] ?? 0);
    $reachedTarget  = (int) ($campStats['reached'] ?? 0);
    $targetAttainmentAvailable = $totalCampsEval > 0;
    $targetAttainment = $targetAttainmentAvailable ? round(($reachedTarget / $totalCampsEval) * 100, 1) : null;

    // 2. Donor Retention / Repeat Donation Rate
    $repeatRow = runPreparedSingleRow(
        $db,
        "SELECT COUNT(*) AS cnt FROM (
             SELECT d.donor_id
             FROM donations d
             WHERE d.status = 'verified' AND {$donRange['sql']}
             GROUP BY d.donor_id
             HAVING COUNT(*) > 1
         ) r",
        $donRange['types'],
        $donRange['params']
    );
    $repeatDonors = (int) ($repeatRow['cnt'] ?? 0);
    $retentionAvailable = $totalDonors > 0;
    $retentionRate = $retentionAvailable ? round(($repeatDonors / $totalDonors) * 100, 1) : null;

    // 3. Average Donation Value
    $avgDonationAvailable = $verifiedCount > 0 && $avgDonation !== null;

    // 4. Fund Utilization Transparency Rate
    $utilRow = runPreparedSingleRow(
        $db,
        "SELECT COUNT(*) AS spent_cnt,
                COALESCE(SUM(fa.amount), 0) AS spent_total,
                COALESCE(SUM(CASE WHEN fa.evidence_url IS NOT NULL AND TRIM(fa.evidence_url) <> '' THEN 1 ELSE 0 END), 0) AS ev_cnt,
                COALESCE(SUM(CASE WHEN fa.evidence_url IS NOT NULL AND TRIM(fa.evidence_url) <> '' THEN fa.amount ELSE 0 END), 0) AS ev_total
         FROM fund_allocations fa
         WHERE fa.status IN ('disbursed', 'completed') AND {$allocRange['sql']}",
        $allocRange['types'],
        $allocRange['params']
    );
    $utilSpentCnt   = (int) ($utilRow['spent_cnt'] ?? 0);
    $utilSpentTotal = (float) ($utilRow['spent_total'] ?? 0);
    $utilEvCnt      = (int) ($utilRow['ev_cnt'] ?? 0);
    $utilEvTotal    = (float) ($utilRow['ev_total'] ?? 0);
    $transparencyAvailable = $utilSpentCnt > 0;
    $transparencyRate = $transparencyAvailable ? round(($utilEvCnt / $utilSpentCnt) * 100, 1) : null;
    $fundUtilRate = $campaignRaised > 0 ? round(($utilSpentTotal / $campaignRaised) * 100, 1) : null;

    // 5. Acknowledgement Turnaround Time
    $ackRow = runPreparedSingleRow(
        $db,
        "SELECT COUNT(*) AS cnt,
                AVG(TIMESTAMPDIFF(SECOND, d.created_at, t.verified_at) / 3600) AS avg_hours
         FROM transactions t
         JOIN donations d ON t.donation_id = d.id
         WHERE t.verification_status = 'verified'
           AND t.verified_at IS NOT NULL
           AND {$txnRange['sql']}",
        $txnRange['types'],
        $txnRange['params']
    );
    $ackCount = (int) ($ackRow['cnt'] ?? 0);
    $ackAvailable = $ackCount > 0 && $ackRow['avg_hours'] !== null;
    $ackHours = $ackAvailable ? round((float) $ackRow['avg_hours'], 1) : null;

    // Optional email_logs check
    $emailTableExists = false;
    $emailSent = 0;
    $emailFailed = 0;
    $tblCheck = $db->query("SHOW TABLES LIKE 'email_logs'");
    if ($tblCheck instanceof mysqli_result && $tblCheck->num_rows > 0) {
        $emailTableExists = true;
        $emailRange = buildDateRangeFilter('created_at', $start, $end, true);
        $emailRows = runPreparedAllRows(
            $db,
            "SELECT status, COUNT(*) AS c FROM email_logs WHERE {$emailRange['sql']} GROUP BY status",
            $emailRange['types'],
            $emailRange['params']
        );
        foreach ($emailRows as $er) {
            if ($er['status'] === 'sent') {
                $emailSent = (int) $er['c'];
            } elseif ($er['status'] === 'failed') {
                $emailFailed = (int) $er['c'];
            }
        }
    }

    // Monthly trend for KPI trend analysis
    $monthlyRows = runPreparedAllRows(
        $db,
        "SELECT DATE_FORMAT(d.created_at, '%b %Y') AS label,
                DATE_FORMAT(d.created_at, '%Y-%m') AS ym,
                COUNT(*) AS cnt,
                COALESCE(SUM(d.amount), 0) AS total,
                AVG(d.amount) AS avg_amt
         FROM donations d
         WHERE d.status = 'verified' AND {$donRange['sql']}
         GROUP BY ym, label
         ORDER BY ym ASC",
        $donRange['types'],
        $donRange['params']
    );

    $avgDonationDeltaPct = null;
    if (count($monthlyRows) >= 2) {
        $prev = (float) $monthlyRows[count($monthlyRows) - 2]['avg_amt'];
        $curr = (float) $monthlyRows[count($monthlyRows) - 1]['avg_amt'];
        if ($prev > 0) {
            $avgDonationDeltaPct = round((($curr - $prev) / $prev) * 100, 1);
        }
    }

    return [
        'verified_count'   => $verifiedCount,
        'total_raised'     => $totalRaised,
        'total_donors'     => $totalDonors,
        'campaign_raised'  => $campaignRaised,
        'repeat_donors'    => $repeatDonors,
        'total_camps_eval' => $totalCampsEval,
        'reached_target'   => $reachedTarget,
        'util_spent_cnt'   => $utilSpentCnt,
        'util_spent_total' => $utilSpentTotal,
        'util_ev_cnt'      => $utilEvCnt,
        'util_ev_total'    => $utilEvTotal,
        'ack_count'        => $ackCount,
        'email_available'  => $emailTableExists,
        'email_sent'       => $emailSent,
        'email_failed'     => $emailFailed,
        'monthly_rows'     => $monthlyRows,
        'avg_delta_pct'    => $avgDonationDeltaPct,
        'kpis' => [
            'target_attainment' => [
                'available' => $targetAttainmentAvailable,
                'value'     => $targetAttainment,
                'missing'   => $targetAttainmentAvailable ? null : 'No active or completed campaigns started in the selected date range.',
                'formula'   => '(Campaigns reaching target_amount ÷ Active/Completed campaigns) × 100',
            ],
            'donor_retention' => [
                'available' => $retentionAvailable,
                'value'     => $retentionRate,
                'missing'   => $retentionAvailable ? null : 'No verified donors recorded in the selected date range.',
                'formula'   => '(Verified donors with > 1 verified donation ÷ Unique verified donors) × 100',
            ],
            'avg_donation' => [
                'available' => $avgDonationAvailable,
                'value'     => $avgDonation,
                'missing'   => $avgDonationAvailable ? null : 'No verified donations recorded in the selected date range.',
                'formula'   => 'SUM(verified donation amount) ÷ COUNT(verified donations)',
            ],
            'fund_transparency' => [
                'available' => $transparencyAvailable,
                'value'     => $transparencyRate,
                'util_rate' => $fundUtilRate,
                'missing'   => $transparencyAvailable ? null : 'No disbursed or completed fund_allocations recorded in the selected date range.',
                'formula'   => '(Spent allocations with evidence_url ÷ Total disbursed/completed allocations) × 100',
            ],
            'ack_turnaround' => [
                'available' => $ackAvailable,
                'value'     => $ackHours,
                'missing'   => $ackAvailable ? null : 'No verified transactions with verified_at timestamps in the selected date range.',
                'formula'   => 'AVG(TIMESTAMPDIFF(SECOND, donations.created_at, transactions.verified_at) / 3600)',
            ],
        ],
    ];
}
