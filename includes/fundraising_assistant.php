<?php

require_once __DIR__ . '/gemini_client.php';

/**
 * Analyze campaign fundraising performance, forecast target attainment,
 * estimate target achievement probability, detect unusual patterns,
 * and generate actionable recommendations.
 *
 * Historical figures and AI/statistical estimates are returned in distinct keys
 * so the UI can clearly separate observed facts from projections.
 */
function analyzeCampaignPerformance(array $campaign, mysqli $db): array
{
    $campId      = (int) $campaign['id'];
    $daysElapsed = max(1, (int) $campaign['days_elapsed']);
    $daysLeft    = max(0, (int) $campaign['days_left']);
    $raised      = (float) $campaign['raised_amount'];
    $target      = (float) $campaign['target_amount'];
    $pctReached  = $target > 0 ? round(($raised / $target) * 100, 1) : 0.0;

    $dailyRateFull = $raised / $daysElapsed;
    $rate7d = null;
    $rate30d = null;
    $dailyVariance = 0.0;
    $last14dCount = 0;
    $rejectedCount = 0;
    $totalAttempted = 0;

    // 7-day window
    $stmt7 = $db->prepare("
        SELECT COALESCE(SUM(amount), 0) / 7.0 AS rate
        FROM donations
        WHERE campaign_id = ? AND status = 'verified'
          AND created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
    ");
    if ($stmt7) {
        $stmt7->bind_param('i', $campId);
        $stmt7->execute();
        $stmt7->bind_result($r7Val);
        if ($stmt7->fetch()) {
            $rate7d = (float) $r7Val;
        }
        $stmt7->close();
    }

    // 30-day window
    $stmt30 = $db->prepare("
        SELECT COALESCE(SUM(amount), 0) / 30.0 AS rate
        FROM donations
        WHERE campaign_id = ? AND status = 'verified'
          AND created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
    ");
    if ($stmt30) {
        $stmt30->bind_param('i', $campId);
        $stmt30->execute();
        $stmt30->bind_result($r30Val);
        if ($stmt30->fetch()) {
            $rate30d = (float) $r30Val;
        }
        $stmt30->close();
    }

    // 14-day daily totals for variance & activity check
    $stmt14 = $db->prepare("
        SELECT COALESCE(SUM(amount), 0) AS day_total, COUNT(*) AS day_cnt
        FROM donations
        WHERE campaign_id = ? AND status = 'verified'
          AND created_at >= DATE_SUB(CURDATE(), INTERVAL 14 DAY)
        GROUP BY DATE(created_at)
    ");
    $dayTotals = [];
    if ($stmt14) {
        $stmt14->bind_param('i', $campId);
        $stmt14->execute();
        $stmt14->bind_result($dtAmt, $dtCnt);
        while ($stmt14->fetch()) {
            $dayTotals[] = (float) $dtAmt;
            $last14dCount += (int) $dtCnt;
        }
        $stmt14->close();
    }
    if (count($dayTotals) >= 2) {
        $mean = array_sum($dayTotals) / count($dayTotals);
        $variance = array_sum(array_map(static fn($x) => ($x - $mean) ** 2, $dayTotals)) / count($dayTotals);
        $dailyVariance = sqrt($variance);
    }

    // Rejection ratio check for anomaly detection
    $stmtRej = $db->prepare("
        SELECT COUNT(*) AS total_cnt,
               COALESCE(SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END), 0) AS rej_cnt
        FROM donations
        WHERE campaign_id = ?
    ");
    if ($stmtRej) {
        $stmtRej->bind_param('i', $campId);
        $stmtRej->execute();
        $stmtRej->bind_result($totAttempted, $rejCnt);
        if ($stmtRej->fetch()) {
            $totalAttempted = (int) $totAttempted;
            $rejectedCount = (int) $rejCnt;
        }
        $stmtRej->close();
    }

    // Weighted Moving Average daily rate
    if ($rate7d !== null && $rate30d !== null && ($rate7d > 0 || $rate30d > 0)) {
        $dailyRate = (0.6 * $rate7d) + (0.4 * $rate30d);
        $method = 'weighted_7d_30d';
    } elseif ($rate30d !== null && $rate30d > 0) {
        $dailyRate = $rate30d;
        $method = 'straight_30d';
    } else {
        $dailyRate = $dailyRateFull;
        $method = 'straight_line';
    }

    $projected = $raised + ($dailyRate * $daysLeft);
    $projPct   = $target > 0 ? min(200.0, ($projected / $target) * 100.0) : 0.0;

    $confRange   = $dailyVariance > 0 ? $dailyVariance * sqrt(max(1, $daysLeft)) : 0.0;
    $projLow     = max(0.0, $projected - $confRange);
    $projHigh    = $projected + $confRange;
    $projLowPct  = $target > 0 ? min(200.0, ($projLow / $target) * 100.0) : 0.0;
    $projHighPct = $target > 0 ? min(200.0, ($projHigh / $target) * 100.0) : 0.0;

    $remaining = max(0.0, $target - $raised);
    $requiredDailyRate = $daysLeft > 0 ? ($remaining / $daysLeft) : $remaining;
    $daysToTarget = ($dailyRate > 0 && $raised < $target) ? (int) ceil($remaining / $dailyRate) : 0;

    // Estimated probability of achieving target (0 - 100%)
    if ($target <= 0) {
        $probability = 0;
    } elseif ($raised >= $target) {
        $probability = 100;
    } elseif ($daysLeft <= 0) {
        $probability = (int) min(95, max(0, round($pctReached * 0.5)));
    } else {
        $paceRatio = $requiredDailyRate > 0 ? ($dailyRate / $requiredDailyRate) : 1.0;
        // Logistic-style mapping around paceRatio = 1.0 (~65% when pace matches required)
        $rawProb = 100.0 / (1.0 + exp(-2.8 * ($paceRatio - 0.85)));
        if ($dailyVariance > 0 && $dailyRate > 0) {
            $cv = min(1.5, $dailyVariance / max(1.0, $dailyRate));
            $rawProb -= $cv * 8.0;
        }
        $probability = (int) max(5, min(95, round($rawProb)));
    }

    // Status classification
    if ($raised >= $target) {
        $status = 'goal_reached';
    } elseif ($projPct >= 90.0) {
        $status = 'on_track';
    } elseif ($projPct >= 60.0) {
        $status = 'needs_attention';
    } else {
        $status = 'at_risk';
    }

    // Unusual fundraising pattern detection
    $anomalies = [];
    if ($rate30d !== null && $rate30d > 0 && $rate7d !== null) {
        if ($rate7d >= $rate30d * 2.5) {
            $anomalies[] = [
                'type'   => 'spike',
                'label'  => 'Donation Surge',
                'detail' => '7-day daily pace is at least 2.5x higher than the 30-day average.',
            ];
        } elseif ($rate7d <= $rate30d * 0.3 && $raised < $target) {
            $anomalies[] = [
                'type'   => 'drop',
                'label'  => 'Momentum Drop',
                'detail' => '7-day daily pace dropped below 30% of the 30-day average.',
            ];
        }
    }

    if (($campaign['status'] ?? '') === 'active' && $daysElapsed >= 14 && $last14dCount === 0 && $raised < $target) {
        $anomalies[] = [
            'type'   => 'stalled',
            'label'  => '14-Day Inactivity',
            'detail' => 'No verified donations recorded in the last 14 days on an active campaign.',
        ];
    }

    if ($totalAttempted >= 5 && $rejectedCount >= 3 && ($rejectedCount / $totalAttempted) >= 0.25) {
        $rejPct = round(($rejectedCount / $totalAttempted) * 100, 1);
        $anomalies[] = [
            'type'   => 'rejections',
            'label'  => 'High Rejection Rate',
            'detail' => "{$rejectedCount} of {$totalAttempted} donations ({$rejPct}%) were rejected; review payment instructions.",
        ];
    }

    // Actionable recommendations
    $recommendations = [];
    if ($status === 'goal_reached') {
        $recommendations[] = 'Target achieved. Publish a milestone impact update and begin documenting fund allocations.';
    } else {
        if ($status === 'at_risk') {
            $recommendations[] = sprintf(
                'Pace gap: current WMA pace (%s/day) is below required (%s/day). Launch a targeted donor outreach or corporate matching push.',
                formatCurrency($dailyRate),
                formatCurrency($requiredDailyRate)
            );
        } elseif ($status === 'needs_attention') {
            $recommendations[] = sprintf(
                'Increase daily pace from %s/day toward %s/day by sharing recent field progress with past donors.',
                formatCurrency($dailyRate),
                formatCurrency($requiredDailyRate)
            );
        } else {
            $recommendations[] = 'Maintain current momentum with regular campaign updates and donor thank-you communications.';
        }

        if ($last14dCount === 0 && ($campaign['status'] ?? '') === 'active') {
            $recommendations[] = 'Post a new campaign update with photos and re-engage repeat/loyal donors.';
        }
        if ($daysLeft > 0 && $daysLeft <= 14 && $pctReached < 90.0) {
            $recommendations[] = "Only {$daysLeft} days left: run an urgency countdown campaign or extend the end date if appropriate.";
        }
        if ($rejectedCount >= 3 && $totalAttempted > 0 && ($rejectedCount / $totalAttempted) >= 0.25) {
            $recommendations[] = 'Audit transfer instructions and VietQR details to reduce rejected donation submissions.';
        }
    }

    return [
        'daily_rate'          => $dailyRate,
        'daily_rate_full'     => $dailyRateFull,
        'required_daily_rate' => $requiredDailyRate,
        'rate_7d'             => $rate7d,
        'rate_30d'            => $rate30d,
        'projected'           => $projected,
        'proj_pct'            => round($projPct, 1),
        'proj_low'            => $projLow,
        'proj_high'           => $projHigh,
        'proj_low_pct'        => round($projLowPct, 1),
        'proj_high_pct'       => round($projHighPct, 1),
        'conf_range'          => $confRange,
        'days_to_target'      => $daysToTarget,
        'probability'         => $probability,
        'method'              => $method,
        'status'              => $status,
        'anomalies'           => $anomalies,
        'recommendations'     => $recommendations,
        'is_poor_progress'    => in_array($status, ['at_risk', 'needs_attention'], true),
    ];
}

/**
 * Generate an on-demand AI fundraising strategy brief using only aggregate campaign metrics
 * (never sends donor PII to Gemini).
 */
function generateCampaignStrategyWithGemini(array $campaign, array $analysis): string
{
    $payload = [
        'systemInstruction' => [
            'parts' => [[
                'text' => 'You are a nonprofit fundraising strategist. Based ONLY on the aggregate campaign metrics provided, '
                    . 'suggest 3 concise, practical actions to improve fundraising performance. '
                    . 'Do not invent past impact, donor names, or external partnerships. Keep response under 160 words in plain bullet points.',
            ]],
        ],
        'contents' => [[
            'role' => 'user',
            'parts' => [[
                'text' => sprintf(
                    "Campaign: %s\nStatus: %s\nTarget: %.0f VND\nVerified Raised: %.0f VND (%.1f%%)\n"
                    . "Days Elapsed: %d | Days Remaining: %d\nUnique Donors: %d | Avg Donation: %.0f VND\n"
                    . "WMA Daily Pace: %.0f VND/day | Required Pace: %.0f VND/day\nEstimated Target Probability: %d%%",
                    (string) $campaign['title'],
                    (string) $campaign['status'],
                    (float) $campaign['target_amount'],
                    (float) $campaign['raised_amount'],
                    (float) $campaign['pct_reached'],
                    max(0, (int) $campaign['days_elapsed']),
                    max(0, (int) $campaign['days_left']),
                    (int) $campaign['unique_donors'],
                    (float) $campaign['avg_donation'],
                    (float) $analysis['daily_rate'],
                    (float) $analysis['required_daily_rate'],
                    (int) $analysis['probability']
                ),
            ]],
        ]],
        'generationConfig' => [
            'temperature'     => 0.4,
            'maxOutputTokens' => 512,
        ],
    ];

    $response = callGeminiGenerateContent($payload, 45);
    $text = $response['candidates'][0]['content']['parts'][0]['text'] ?? '';
    if (!is_string($text) || trim($text) === '') {
        throw new RuntimeException('Gemini did not return strategy recommendations.');
    }

    return trim($text);
}
