<?php

require_once __DIR__ . '/gemini_client.php';
require_once __DIR__ . '/funds.php';

function auditDocumentsTableExists(mysqli $db): bool
{
    $res = $db->query("SHOW TABLES LIKE 'fund_audit_documents'");
    return $res instanceof mysqli_result && $res->num_rows > 0;
}

/**
 * Validate and store an uploaded receipt, invoice, or financial document.
 */
function uploadAuditDocument(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        throw new RuntimeException('Please select a receipt, invoice, or financial document to upload.');
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('File upload error code: ' . (int) $file['error']);
    }

    $maxSize = 5 * 1024 * 1024;
    if (($file['size'] ?? 0) <= 0 || ($file['size'] ?? 0) > $maxSize) {
        throw new RuntimeException('File must be non-empty and 5 MB or smaller.');
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo === false) {
        throw new RuntimeException('Unable to verify uploaded file type.');
    }
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    $extensions = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'image/gif'       => 'gif',
        'application/pdf' => 'pdf',
    ];
    if (!is_string($mime) || !isset($extensions[$mime])) {
        throw new RuntimeException('Unsupported file type. Only JPG, PNG, WebP, GIF, and PDF are allowed.');
    }

    $uploadDir = dirname(__DIR__) . '/assets/uploads/audit_docs/';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Unable to prepare the audit document upload directory.');
    }

    $filename = 'audit_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $extensions[$mime];
    $dest = $uploadDir . $filename;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        throw new RuntimeException('Failed to save uploaded document.');
    }

    $originalName = basename((string) ($file['name'] ?? $filename));
    $originalName = mb_substr($originalName, 0, 240, 'UTF-8');

    return [
        'file_path'         => 'assets/uploads/audit_docs/' . $filename,
        'original_filename' => $originalName,
        'mime_type'         => $mime,
    ];
}

/**
 * Run AI OCR and structured field extraction on an uploaded receipt/invoice using Gemini.
 * Never fabricates values; returns null for unreadable fields or 'unavailable' if API key is unset.
 */
function extractDocumentWithGeminiOcr(string $absolutePath, string $mimeType): array
{
    $emptyResult = [
        'ocr_status'            => 'unavailable',
        'ocr_raw_text'          => null,
        'extracted_amount'      => null,
        'extracted_date'        => null,
        'extracted_vendor'      => null,
        'extracted_description' => null,
        'message'               => '',
    ];

    $cfg = getGeminiConfig(false);
    if (!$cfg['configured']) {
        $emptyResult['message'] = 'Gemini API key is not configured. Document saved for manual review.';
        return $emptyResult;
    }

    if (!is_file($absolutePath) || !is_readable($absolutePath)) {
        $emptyResult['ocr_status'] = 'failed';
        $emptyResult['message'] = 'Uploaded document could not be read from disk.';
        return $emptyResult;
    }

    $bytes = file_get_contents($absolutePath);
    if ($bytes === false || $bytes === '') {
        $emptyResult['ocr_status'] = 'failed';
        $emptyResult['message'] = 'Uploaded document is empty.';
        return $emptyResult;
    }

    $payload = [
        'systemInstruction' => [
            'parts' => [[
                'text' => 'You are a financial document OCR and audit extractor for a charitable foundation. '
                    . 'Extract ONLY what is visibly written in the document. Never guess or invent amounts, dates, or vendors. '
                    . 'Return strictly valid JSON with keys: raw_text (string), amount (number or null, in VND if shown), '
                    . 'document_date (YYYY-MM-DD string or null), vendor (string or null), description (string or null), '
                    . 'confidence_note (string). If a field is unclear or missing, return null for that field.',
            ]],
        ],
        'contents' => [[
            'role' => 'user',
            'parts' => [
                [
                    'inlineData' => [
                        'mimeType' => $mimeType,
                        'data'     => base64_encode($bytes),
                    ],
                ],
                [
                    'text' => 'Extract all visible text and identify the total amount, document date, vendor/issuer, and expense description.',
                ],
            ],
        ]],
        'generationConfig' => [
            'responseMimeType' => 'application/json',
            'temperature'      => 0.1,
            'maxOutputTokens'  => 4096,
        ],
    ];

    try {
        $response = callGeminiGenerateContent($payload, 60);
        $text = $response['candidates'][0]['content']['parts'][0]['text'] ?? '';
        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('Gemini returned an empty OCR response.');
        }

        $parsed = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($parsed)) {
            throw new RuntimeException('Gemini OCR output was not a JSON object.');
        }

        $rawText = isset($parsed['raw_text']) && is_string($parsed['raw_text'])
            ? trim($parsed['raw_text'])
            : null;

        $amount = null;
        if (isset($parsed['amount']) && is_numeric($parsed['amount']) && (float) $parsed['amount'] >= 0) {
            $amount = round((float) $parsed['amount'], 2);
        }

        $docDate = null;
        if (isset($parsed['document_date']) && is_string($parsed['document_date'])) {
            $candidate = trim($parsed['document_date']);
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $candidate);
            $errs = DateTimeImmutable::getLastErrors();
            if ($dt !== false && ($errs === false || ($errs['warning_count'] === 0 && $errs['error_count'] === 0))) {
                $docDate = $dt->format('Y-m-d');
            }
        }

        $vendor = isset($parsed['vendor']) && is_string($parsed['vendor']) && trim($parsed['vendor']) !== ''
            ? mb_substr(trim($parsed['vendor']), 0, 200, 'UTF-8')
            : null;
        $desc = isset($parsed['description']) && is_string($parsed['description']) && trim($parsed['description']) !== ''
            ? mb_substr(trim($parsed['description']), 0, 2000, 'UTF-8')
            : null;
        $note = isset($parsed['confidence_note']) && is_string($parsed['confidence_note'])
            ? trim($parsed['confidence_note'])
            : '';

        return [
            'ocr_status'            => 'completed',
            'ocr_raw_text'          => $rawText,
            'extracted_amount'      => $amount,
            'extracted_date'        => $docDate,
            'extracted_vendor'      => $vendor,
            'extracted_description' => $desc,
            'message'               => $note !== '' ? 'OCR completed. ' . $note : 'OCR extraction completed.',
        ];
    } catch (Throwable $exception) {
        error_log('Gemini OCR extraction failed: ' . $exception->getMessage());
        $emptyResult['ocr_status'] = 'failed';
        $emptyResult['message'] = $exception->getMessage();
        return $emptyResult;
    }
}

/**
 * Compare extracted document amount against linked allocation/disbursement and campaign funds.
 */
function evaluateAuditDiscrepancies(
    mysqli $db,
    int $campaignId,
    ?int $allocationId,
    ?int $disbursementId,
    ?float $extractedAmount
): array {
    $amountMismatch = false;
    $overBudget = false;
    $notes = [];

    if ($allocationId !== null && $allocationId > 0) {
        $stmt = $db->prepare('SELECT amount, purpose, campaign_id FROM fund_allocations WHERE id = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $allocationId);
            $stmt->execute();
            $stmt->bind_result($allocAmount, $allocPurpose, $allocCampId);
            if ($stmt->fetch()) {
                $allocAmount = (float) $allocAmount;
                if ($extractedAmount !== null && abs($extractedAmount - $allocAmount) > 0.01) {
                    $amountMismatch = true;
                    $notes[] = sprintf(
                        'Extracted amount (%s) differs from linked fund allocation "%s" (%s).',
                        formatCurrency($extractedAmount),
                        (string) $allocPurpose,
                        formatCurrency($allocAmount)
                    );
                }
                if ($extractedAmount !== null && $extractedAmount > $allocAmount + 0.01) {
                    $overBudget = true;
                    $notes[] = 'Document amount exceeds the approved fund allocation amount.';
                }
            }
            $stmt->close();
        }
    }

    if ($disbursementId !== null && $disbursementId > 0) {
        $stmt = $db->prepare('SELECT amount, title FROM disbursement_requests WHERE id = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $disbursementId);
            $stmt->execute();
            $stmt->bind_result($disbAmount, $disbTitle);
            if ($stmt->fetch()) {
                $disbAmount = (float) $disbAmount;
                if ($extractedAmount !== null && abs($extractedAmount - $disbAmount) > 0.01) {
                    $amountMismatch = true;
                    $notes[] = sprintf(
                        'Extracted amount (%s) differs from disbursement request "%s" (%s).',
                        formatCurrency($extractedAmount),
                        (string) $disbTitle,
                        formatCurrency($disbAmount)
                    );
                }
                if ($extractedAmount !== null && $extractedAmount > $disbAmount + 0.01) {
                    $overBudget = true;
                    $notes[] = 'Document amount exceeds the requested disbursement amount.';
                }
            }
            $stmt->close();
        }
    }

    if ($campaignId > 0) {
        $funds = getCampaignFunds($db, $campaignId);
        if ($funds['available'] < -0.01) {
            $overBudget = true;
            $notes[] = sprintf(
                'Campaign allocations & pending disbursements exceed verified raised funds by %s.',
                formatCurrency(abs($funds['available']))
            );
        } elseif ($extractedAmount !== null && $allocationId === null && $disbursementId === null && $extractedAmount > $funds['raised']) {
            $overBudget = true;
            $notes[] = sprintf(
                'Extracted expense (%s) exceeds total verified funds raised (%s) for this campaign.',
                formatCurrency($extractedAmount),
                formatCurrency($funds['raised'])
            );
        }
    }

    return [
        'amount_mismatch' => $amountMismatch,
        'over_budget'     => $overBudget,
        'notes'           => $notes,
    ];
}

/**
 * Find spent allocations and approved/disbursed requests lacking supporting evidence.
 */
function getMissingEvidenceRecords(mysqli $db, bool $auditTableExists): array
{
    $missingAllocations = [];
    $allocExtra = $auditTableExists
        ? "AND NOT EXISTS (SELECT 1 FROM fund_audit_documents fad WHERE fad.fund_allocation_id = fa.id AND fad.verification_status = 'confirmed')"
        : '';
    $allocRes = $db->query("
        SELECT fa.id, fa.campaign_id, fa.amount, fa.purpose, fa.allocation_date, fa.status, c.title AS campaign_title
        FROM fund_allocations fa
        JOIN campaigns c ON c.id = fa.campaign_id
        WHERE fa.status IN ('disbursed', 'completed')
          AND (fa.evidence_url IS NULL OR TRIM(fa.evidence_url) = '')
          $allocExtra
        ORDER BY fa.allocation_date DESC
    ");
    if ($allocRes) {
        while ($row = $allocRes->fetch_assoc()) {
            $missingAllocations[] = $row;
        }
    }

    $missingDisbursements = [];
    $disbExtra = $auditTableExists
        ? "AND NOT EXISTS (SELECT 1 FROM fund_audit_documents fad WHERE fad.disbursement_request_id = dr.id AND fad.verification_status = 'confirmed')"
        : '';
    $disbRes = $db->query("
        SELECT dr.id, dr.campaign_id, dr.amount, dr.title, dr.beneficiary, dr.status, dr.created_at, c.title AS campaign_title
        FROM disbursement_requests dr
        JOIN campaigns c ON c.id = dr.campaign_id
        WHERE dr.status IN ('approved', 'disbursed')
          AND (dr.evidence_url IS NULL OR TRIM(dr.evidence_url) = '')
          $disbExtra
        ORDER BY dr.created_at DESC
    ");
    if ($disbRes) {
        while ($row = $disbRes->fetch_assoc()) {
            $missingDisbursements[] = $row;
        }
    }

    return [
        'allocations'   => $missingAllocations,
        'disbursements' => $missingDisbursements,
    ];
}

/**
 * Identify campaigns whose recorded allocations + pending/approved disbursements exceed verified raised funds.
 */
function getOverBudgetCampaigns(mysqli $db): array
{
    $sql = "
        SELECT c.id, c.title,
               COALESCE((SELECT SUM(d.amount) FROM donations d WHERE d.campaign_id = c.id AND d.status = 'verified'), 0) AS verified_raised,
               COALESCE((SELECT SUM(fa.amount) FROM fund_allocations fa WHERE fa.campaign_id = c.id), 0) AS allocated,
               COALESCE((SELECT SUM(dr.amount) FROM disbursement_requests dr WHERE dr.campaign_id = c.id AND dr.status IN ('pending', 'approved')), 0) AS pending_requests
        FROM campaigns c
        ORDER BY c.title ASC
    ";
    $res = $db->query($sql);
    $over = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $raised = (float) $row['verified_raised'];
            $committed = (float) $row['allocated'] + (float) $row['pending_requests'];
            if ($committed > $raised + 0.01) {
                $row['committed'] = $committed;
                $row['excess'] = $committed - $raised;
                $over[] = $row;
            }
        }
    }

    return $over;
}
