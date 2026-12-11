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
    $campStats = runPreparedSingleRow(
        $db,
        "SELECT COUNT(*) AS total_eval,
                COALESCE(SUM(CASE WHEN c.raised_amount >= c.target_amount THEN 1 ELSE 0 END), 0) AS reached
         FROM campaigns c
         WHERE c.status IN ('active', 'completed') AND {$campRange['sql']}",
        $campRange['types'],
        $campRange['params']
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

    // ADV segmentation is derived only from amount/channel/type fields.
    $advRange = buildDateRangeFilter('d.created_at', $start, $end, true);
    $advRows = runPreparedAllRows(
        $db,
        "SELECT COALESCE(dp.donor_type, 'individual') AS donor_type,
                d.channel,
                COUNT(*) AS donation_count,
                COALESCE(SUM(d.amount), 0) AS total_amount,
                AVG(d.amount) AS avg_amount
         FROM donations d
         LEFT JOIN (
             SELECT user_id, MAX(donor_type) AS donor_type
             FROM donor_profiles
             GROUP BY user_id
         ) dp ON dp.user_id = d.donor_id
         WHERE d.status = 'verified' AND {$advRange['sql']}
         GROUP BY COALESCE(dp.donor_type, 'individual'), d.channel
         ORDER BY COALESCE(dp.donor_type, 'individual'), d.channel",
        $advRange['types'],
        $advRange['params']
    );
    $advByDonorType = [];
    $advByChannel = [];
    foreach ($advRows as $adv) {
        $donorType = (string) ($adv['donor_type'] ?? 'individual');
        $channel = (string) ($adv['channel'] ?? 'unknown');
        $count = (int) ($adv['donation_count'] ?? 0);
        $total = (float) ($adv['total_amount'] ?? 0);
        $avg = $adv['avg_amount'] !== null ? (float) $adv['avg_amount'] : null;

        if (!isset($advByDonorType[$donorType])) {
            $advByDonorType[$donorType] = ['count' => 0, 'total' => 0.0];
        }
        $advByDonorType[$donorType]['count'] += $count;
        $advByDonorType[$donorType]['total'] += $total;

        if (!isset($advByChannel[$channel])) {
            $advByChannel[$channel] = ['count' => 0, 'total' => 0.0];
        }
        $advByChannel[$channel]['count'] += $count;
        $advByChannel[$channel]['total'] += $total;
    }
    foreach ($advByDonorType as &$segment) {
        $segment['average'] = $segment['count'] > 0 ? $segment['total'] / $segment['count'] : null;
    }
    unset($segment);
    foreach ($advByChannel as &$segment) {
        $segment['average'] = $segment['count'] > 0 ? $segment['total'] / $segment['count'] : null;
    }
    unset($segment);

    // 4. Fund Utilization Transparency Rate
    $auditTableExists = false;
    $auditTblCheck = $db->query("SHOW TABLES LIKE 'fund_audit_documents'");
    if ($auditTblCheck instanceof mysqli_result && $auditTblCheck->num_rows > 0) {
        $auditTableExists = true;
    }
    $allocationEvidence = $auditTableExists
        ? "(EXISTS (SELECT 1 FROM fund_audit_documents fad WHERE fad.fund_allocation_id = fa.id AND fad.verification_status = 'confirmed') OR (fa.evidence_url IS NOT NULL AND TRIM(fa.evidence_url) <> ''))"
        : "fa.evidence_url IS NOT NULL AND TRIM(fa.evidence_url) <> ''";
    $disbursementEvidence = $auditTableExists
        ? "(EXISTS (SELECT 1 FROM fund_audit_documents fad WHERE fad.disbursement_request_id = dr.id AND fad.verification_status = 'confirmed') OR (dr.evidence_url IS NOT NULL AND TRIM(dr.evidence_url) <> ''))"
        : "dr.evidence_url IS NOT NULL AND TRIM(dr.evidence_url) <> ''";
    $disbRange = buildDateRangeFilter('dr.disbursed_at', $start, $end, true);
    $disbCreatedRange = buildDateRangeFilter('dr.created_at', $start, $end, true);
    $disbTableExists = false;
    $disbTblCheck = $db->query("SHOW TABLES LIKE 'disbursement_requests'");
    if ($disbTblCheck instanceof mysqli_result && $disbTblCheck->num_rows > 0) {
        $disbTableExists = true;
    }

    $spentUnion = "SELECT fa.id, fa.amount, ($allocationEvidence) AS has_confirmed_evidence
                   FROM fund_allocations fa
                   WHERE fa.status IN ('disbursed', 'completed') AND {$allocRange['sql']}";
    $utilTypes = $allocRange['types'];
    $utilParams = $allocRange['params'];
    if ($disbTableExists) {
        $spentUnion = "SELECT dr.id, dr.amount, ($disbursementEvidence) AS has_confirmed_evidence
                       FROM disbursement_requests dr
                       WHERE dr.status = 'disbursed'
                         AND (
                             (dr.disbursed_at IS NOT NULL AND ({$disbRange['sql']}))
                             OR (dr.disbursed_at IS NULL AND ({$disbCreatedRange['sql']}))
                         )
                       UNION ALL
                       SELECT fa.id, fa.amount, ($allocationEvidence) AS has_confirmed_evidence
                       FROM fund_allocations fa
                       WHERE fa.status IN ('disbursed', 'completed')
                         AND {$allocRange['sql']}
                         AND NOT EXISTS (
                             SELECT 1
                             FROM disbursement_requests dr
                             WHERE dr.status = 'disbursed'
                               AND dr.campaign_id = fa.campaign_id
                               AND dr.amount = fa.amount
                               AND dr.title = fa.purpose
                         )";
        $utilTypes = $disbRange['types'] . $disbCreatedRange['types'] . $allocRange['types'];
        $utilParams = array_merge($disbRange['params'], $disbCreatedRange['params'], $allocRange['params']);
    }
    $utilSql = "SELECT COUNT(*) AS spent_cnt,
                       COALESCE(SUM(spent.amount), 0) AS spent_total,
                       COALESCE(SUM(spent.has_confirmed_evidence), 0) AS ev_cnt,
                       COALESCE(SUM(CASE WHEN spent.has_confirmed_evidence = 1 THEN spent.amount ELSE 0 END), 0) AS ev_total
                FROM ({$spentUnion}) AS spent";

    // Disbursement transparency uses disbursed_at when present and created_at
    // only as a documented fallback for legacy rows without disbursed_at.

    $utilRow = runPreparedSingleRow($db, $utilSql, $utilTypes, $utilParams);
    $utilSpentCnt   = (int) ($utilRow['spent_cnt'] ?? 0);
    $utilSpentTotal = (float) ($utilRow['spent_total'] ?? 0);
    $utilEvCnt      = (int) ($utilRow['ev_cnt'] ?? 0);
    $utilEvTotal    = (float) ($utilRow['ev_total'] ?? 0);
    $transparencyAvailable = $utilSpentTotal > 0;
    $transparencyRate = $transparencyAvailable ? round(($utilEvTotal / $utilSpentTotal) * 100, 1) : null;
    // Supporting turnaround: donation created_at to transaction verified_at.
    $verificationRange = buildDateRangeFilter('t.verified_at', $start, $end, true);
    $verificationRow = runPreparedSingleRow(
        $db,
        "SELECT COUNT(*) AS cnt,
                AVG(TIMESTAMPDIFF(SECOND, d.created_at, t.verified_at) / 3600) AS avg_hours
         FROM transactions t
         JOIN donations d ON t.donation_id = d.id
         WHERE t.verification_status = 'verified'
           AND t.verified_at IS NOT NULL
           AND t.verified_at >= d.created_at
           AND {$verificationRange['sql']}",
        $verificationRange['types'],
        $verificationRange['params']
    );
    $verificationCount = (int) ($verificationRow['cnt'] ?? 0);
    $verificationAvailable = $verificationCount > 0 && $verificationRow['avg_hours'] !== null;
    $verificationHours = $verificationAvailable ? round((float) $verificationRow['avg_hours'], 1) : null;

    // 5. Acknowledgement turnaround: transaction verified_at to sent thank-you email.
    $emailTableExists = false;
    $emailSent = 0;
    $emailFailed = 0;
    $ackCount = 0;
    $ackHours = null;
    $ackAvailable = false;
    $tblCheck = $db->query("SHOW TABLES LIKE 'email_logs'");
    if ($tblCheck instanceof mysqli_result && $tblCheck->num_rows > 0) {
        $emailTableExists = true;
        $emailRange = buildDateRangeFilter('el.created_at', $start, $end, true);
        $emailRows = runPreparedAllRows(
            $db,
            "SELECT el.status, COUNT(*) AS c
             FROM email_logs el
             WHERE el.email_type = 'thank_you' AND {$emailRange['sql']}
             GROUP BY el.status",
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
        $ackRow = runPreparedSingleRow(
            $db,
            "SELECT COUNT(*) AS cnt,
                    AVG(TIMESTAMPDIFF(SECOND, t.verified_at, el.created_at) / 3600) AS avg_hours
             FROM email_logs el
             JOIN transactions t ON t.id = el.transaction_id
             WHERE el.status = 'sent'
               AND el.email_type = 'thank_you'
               AND t.verification_status = 'verified'
               AND t.verified_at IS NOT NULL
               AND el.created_at >= t.verified_at
               AND {$emailRange['sql']}",
            $emailRange['types'],
            $emailRange['params']
        );
        $ackCount = (int) ($ackRow['cnt'] ?? 0);
        $ackAvailable = $ackCount > 0 && $ackRow['avg_hours'] !== null;
        $ackHours = $ackAvailable ? round((float) $ackRow['avg_hours'], 1) : null;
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
        'adv_by_donor_type' => $advByDonorType,
        'adv_by_channel'    => $advByChannel,
        'verification_count' => $verificationCount,
        'verification_hours' => $verificationHours,
        'verification_available' => $verificationAvailable,
        'util_disbursement_table_available' => $disbTableExists,
        'util_audit_table_available' => $auditTableExists,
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
                'missing'   => $targetAttainmentAvailable ? null : 'No active or completed campaigns are available in the selected date range.',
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
                'missing'   => $transparencyAvailable ? null : 'No disbursed spending amount is recorded in the selected date range.',
                'formula'   => '(Disbursed amount with evidence_url or confirmed audit documents ÷ Total disbursed amount) × 100',
                'disbursement_logic' => 'Includes disbursed disbursement_requests and disbursed/completed fund_allocations not mirrored by a disbursement request. Mirrored rows match campaign, amount, and purpose/title and count once. Evidence is valid when evidence_url is present or a fund_audit_documents record is confirmed.',
            ],
            'ack_turnaround' => [
                'available' => $emailTableExists && $ackAvailable,
                'value'     => $ackHours,
                'missing'   => !$emailTableExists ? 'email_logs table is not installed.' : ($ackAvailable ? null : 'No successful thank-you email logs linked to verified transactions in the selected date range.'),
                'formula'   => 'AVG(TIMESTAMPDIFF(SECOND, transactions.verified_at, email_logs.created_at) / 3600)',
            ],
            'verification_turnaround' => [
                'available' => $verificationAvailable,
                'value'     => $verificationHours,
                'missing'   => $verificationAvailable ? null : 'No verified transactions with verified_at timestamps in the selected date range.',
                'formula'   => 'AVG(TIMESTAMPDIFF(SECOND, donations.created_at, transactions.verified_at) / 3600)',
            ],
        ],
    ];
}
