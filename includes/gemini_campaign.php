<?php

require_once __DIR__ . '/gemini_client.php';

function generateCampaignPlanWithGemini(string $idea): array
{
    $today = date('Y-m-d');
    $request = [
        'systemInstruction' => [
            'parts' => [[
                'text' => 'You are a campaign-planning assistant for a charitable foundation. '
                    . 'Create an editable draft, not a factual report. Do not invent past results, '
                    . 'beneficiaries, approvals, partnerships, or impact evidence. Use VND for targets. '
                    . 'Return only valid JSON with keys: title, description, target_amount_vnd, '
                    . 'target_audience, start_date, end_date, timeline, milestones, marketing_plan. '
                    . 'Dates must use YYYY-MM-DD. milestones must be an array of objects with date, title, '
                    . 'description. marketing_plan must be an array of objects with channel, timing, action. '
                    . 'Provide practical suggestions and flag assumptions in the description or plan.',
            ]],
        ],
        'contents' => [[
            'role' => 'user',
            'parts' => [[
                'text' => "Today is {$today}. The campaign idea is:\n" . $idea,
            ]],
        ]],
        'generationConfig' => [
            'responseMimeType' => 'application/json',
            'temperature' => 0.4,
            'maxOutputTokens' => 4096,
        ],
    ];

    $response = callGeminiGenerateContent($request, 60);

    $text = $response['candidates'][0]['content']['parts'][0]['text'] ?? null;
    if (!is_string($text) || trim($text) === '') {
        throw new RuntimeException('Gemini did not return a campaign draft. Please revise the idea and try again.');
    }

    try {
        $plan = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        error_log('Gemini campaign response did not contain valid JSON.');
        throw new RuntimeException('Gemini returned an invalid campaign draft. Please try again.', 0, $exception);
    }

    if (!is_array($plan)) {
        throw new RuntimeException('Gemini returned an invalid campaign draft. Please try again.');
    }

    return normalizeCampaignPlan($plan);
}

function normalizeCampaignPlan(array $plan): array
{
    $title = campaignPlanString($plan['title'] ?? null, 'title', 200);
    $description = campaignPlanString($plan['description'] ?? null, 'description', 12000);
    $audience = campaignPlanString($plan['target_audience'] ?? null, 'target audience', 5000);
    $timeline = campaignPlanString($plan['timeline'] ?? null, 'timeline', 5000);
    $startDate = campaignPlanDate($plan['start_date'] ?? null, 'start date');
    $endDate = campaignPlanDate($plan['end_date'] ?? null, 'end date');

    if ($endDate <= $startDate) {
        throw new RuntimeException('Gemini returned an invalid campaign timeline. Please generate again.');
    }

    $targetAmount = $plan['target_amount_vnd'] ?? null;
    if (!is_numeric($targetAmount) || (float) $targetAmount <= 0 || (float) $targetAmount > 9999999999999.99) {
        throw new RuntimeException('Gemini returned an invalid fundraising target. Please generate again.');
    }

    $milestones = campaignPlanItems($plan['milestones'] ?? null, ['date', 'title', 'description'], 'milestones');
    $marketingPlan = campaignPlanItems($plan['marketing_plan'] ?? null, ['channel', 'timing', 'action'], 'marketing plan');

    return [
        'title' => $title,
        'description' => $description,
        'target_amount_vnd' => (float) $targetAmount,
        'target_audience' => $audience,
        'start_date' => $startDate,
        'end_date' => $endDate,
        'timeline' => $timeline,
        'milestones' => $milestones,
        'marketing_plan' => $marketingPlan,
    ];
}

function campaignPlanString($value, string $label, int $maxLength): string
{
    if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value), 'UTF-8') > $maxLength) {
        throw new RuntimeException('The generated ' . $label . ' is empty or too long. Please generate again.');
    }

    return trim($value);
}

function campaignPlanDate($value, string $label): string
{
    if (!is_string($value)) {
        throw new RuntimeException('Gemini returned an invalid campaign ' . $label . '. Please generate again.');
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if ($date === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $date->format('Y-m-d') !== $value) {
        throw new RuntimeException('Gemini returned an invalid campaign ' . $label . '. Please generate again.');
    }

    return $value;
}

function campaignPlanItems($items, array $fields, string $label): string
{
    if (!is_array($items) || $items === [] || count($items) > 20) {
        throw new RuntimeException('Gemini returned an invalid ' . $label . '. Please generate again.');
    }

    $lines = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            throw new RuntimeException('Gemini returned an invalid ' . $label . '. Please generate again.');
        }

        $parts = [];
        foreach ($fields as $field) {
            $part = campaignPlanString($item[$field] ?? null, $label, 1500);
            if ($label === 'milestones' && $field === 'date') {
                $part = campaignPlanDate($part, 'milestone date');
            }
            $parts[] = $part;
        }
        $lines[] = implode(' | ', $parts);
    }

    return implode("\n", $lines);
}

function validateCampaignDraft(array $draft): array
{
    $title = campaignPlanString($draft['title'] ?? null, 'title', 200);
    $description = campaignPlanString($draft['description'] ?? null, 'description', 12000);
    $audience = campaignPlanString($draft['target_audience'] ?? null, 'target audience', 5000);
    $timeline = campaignPlanString($draft['timeline'] ?? null, 'timeline', 5000);
    $milestones = campaignPlanString($draft['milestones'] ?? null, 'milestones', 12000);
    $marketingPlan = campaignPlanString($draft['marketing_plan'] ?? null, 'marketing plan', 12000);
    $startDate = campaignPlanDate($draft['start_date'] ?? null, 'start date');
    $endDate = campaignPlanDate($draft['end_date'] ?? null, 'end date');

    if ($endDate <= $startDate) {
        throw new RuntimeException('The campaign end date must be after its start date.');
    }

    $targetAmount = $draft['target_amount_vnd'] ?? null;
    if (!is_numeric($targetAmount) || (float) $targetAmount <= 0 || (float) $targetAmount > 9999999999999.99) {
        throw new RuntimeException('Enter a fundraising target greater than zero and within the supported range.');
    }

    return [
        'title' => $title,
        'description' => $description,
        'target_amount_vnd' => (float) $targetAmount,
        'target_audience' => $audience,
        'start_date' => $startDate,
        'end_date' => $endDate,
        'timeline' => $timeline,
        'milestones' => $milestones,
        'marketing_plan' => $marketingPlan,
    ];
}
