<?php
require_once dirname(__DIR__) . '/includes/fund_auditor.php';
require_once dirname(__DIR__) . '/includes/verification_helper.php';

$db = getApplicationDB();
$uid = (int) $user['id'];
$baseUrl = SITE_URL . '/' . ($role === 'finance_staff' ? 'finance_staff' : 'manager') . '/fund_auditor.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$tableReady = auditDocumentsTableExists($db);
$geminiStatus = getGeminiConfig(false);

// Handle POST actions when table exists
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!is_string($csrfToken) || !hash_equals($_SESSION['csrf_token'], $csrfToken)) {
        setFlash('danger', 'Invalid security token. Refresh the page and try again.');
        redirect($baseUrl);
    }

    if (!$tableReady) {
        setFlash('danger', 'Database table fund_audit_documents is not installed yet. Run the migration SQL first.');
        redirect($baseUrl);
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'upload') {
        $campaignId = (int) ($_POST['campaign_id'] ?? 0);
        $allocationId = (int) ($_POST['fund_allocation_id'] ?? 0);
        $disbursementId = (int) ($_POST['disbursement_request_id'] ?? 0);
        $allocParam = $allocationId > 0 ? $allocationId : null;
        $disbParam = $disbursementId > 0 ? $disbursementId : null;

        if ($campaignId <= 0) {
            setFlash('danger', 'Please select a campaign.');
            redirect($baseUrl);
        }

        if ($allocParam !== null) {
            $check = $db->prepare('SELECT id FROM fund_allocations WHERE id = ? AND campaign_id = ? LIMIT 1');
            $check->bind_param('ii', $allocParam, $campaignId);
            $check->execute();
            $check->store_result();
            $validAllocation = $check->num_rows === 1;
            $check->close();
            if (!$validAllocation) {
                setFlash('danger', 'The selected fund allocation does not belong to the selected campaign.');
                redirect($baseUrl);
            }
        }

        if ($disbParam !== null) {
            $check = $db->prepare('SELECT id FROM disbursement_requests WHERE id = ? AND campaign_id = ? LIMIT 1');
            $check->bind_param('ii', $disbParam, $campaignId);
            $check->execute();
            $check->store_result();
            $validDisbursement = $check->num_rows === 1;
            $check->close();
            if (!$validDisbursement) {
                setFlash('danger', 'The selected disbursement request does not belong to the selected campaign.');
                redirect($baseUrl);
            }
        }

        try {
            $uploaded = uploadAuditDocument($_FILES['audit_file'] ?? ['error' => UPLOAD_ERR_NO_FILE]);
            $absPath = dirname(__DIR__) . '/' . $uploaded['file_path'];
            $ocr = extractDocumentWithGeminiOcr($absPath, $uploaded['mime_type']);
            $disc = evaluateAuditDiscrepancies($db, $campaignId, $allocParam, $disbParam, $ocr['extracted_amount']);

            $initialStatus = ($disc['amount_mismatch'] || $disc['over_budget']) ? 'flagged' : 'pending_review';
            $mismatchInt = $disc['amount_mismatch'] ? 1 : 0;
            $overBudgetInt = $disc['over_budget'] ? 1 : 0;
            $auditNotes = $disc['notes'] !== [] ? implode("\n", $disc['notes']) : null;
            $amountStr = $ocr['extracted_amount'] !== null ? number_format($ocr['extracted_amount'], 2, '.', '') : null;

            $stmt = $db->prepare("
                INSERT INTO fund_audit_documents
                    (campaign_id, fund_allocation_id, disbursement_request_id, file_path, original_filename, mime_type,
                     ocr_status, ocr_raw_text, extracted_amount, extracted_date, extracted_vendor, extracted_description,
                     amount_mismatch_flag, over_budget_flag, audit_notes, verification_status, uploaded_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            if (!$stmt) {
                throw new RuntimeException('Unable to prepare audit document insert: ' . $db->error);
            }
            $stmt->bind_param(
                'iiissssssssssiisi',
                $campaignId,
                $allocParam,
                $disbParam,
                $uploaded['file_path'],
                $uploaded['original_filename'],
                $uploaded['mime_type'],
                $ocr['ocr_status'],
                $ocr['ocr_raw_text'],
                $amountStr,
                $ocr['extracted_date'],
                $ocr['extracted_vendor'],
                $ocr['extracted_description'],
                $mismatchInt,
                $overBudgetInt,
                $auditNotes,
                $initialStatus,
                $uid
            );
            if (!$stmt->execute()) {
                $err = $stmt->error;
                $stmt->close();
                throw new RuntimeException('Unable to save audit document: ' . $err);
            }
            $newDocId = (int) $db->insert_id;
            $stmt->close();

            $flashMsg = 'Document uploaded. ' . $ocr['message'];
            $flashType = ($mismatchInt || $overBudgetInt) ? 'warning' : 'success';
            setFlash($flashType, $flashMsg);
            redirect($baseUrl . '?doc_id=' . $newDocId);
        } catch (Throwable $e) {
            setFlash('danger', $e->getMessage());
            redirect($baseUrl);
        }
    }

    if ($action === 'rerun_ocr') {
        $docId = (int) ($_POST['doc_id'] ?? 0);
        $stmt = $db->prepare('SELECT id, campaign_id, fund_allocation_id, disbursement_request_id, file_path, mime_type FROM fund_audit_documents WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $docId);
        $stmt->execute();
        $rows = stmtFetchAllAssoc($stmt);
        $stmt->close();
        $doc = $rows[0] ?? null;

        if (!$doc) {
            setFlash('danger', 'Audit document not found.');
            redirect($baseUrl);
        }

        $absPath = dirname(__DIR__) . '/' . $doc['file_path'];
        $ocr = extractDocumentWithGeminiOcr($absPath, $doc['mime_type']);
        $disc = evaluateAuditDiscrepancies(
            $db,
            (int) $doc['campaign_id'],
            $doc['fund_allocation_id'] ? (int) $doc['fund_allocation_id'] : null,
            $doc['disbursement_request_id'] ? (int) $doc['disbursement_request_id'] : null,
            $ocr['extracted_amount']
        );

        $mismatchInt = $disc['amount_mismatch'] ? 1 : 0;
        $overBudgetInt = $disc['over_budget'] ? 1 : 0;
        $auditNotes = $disc['notes'] !== [] ? implode("\n", $disc['notes']) : null;
        $amountStr = $ocr['extracted_amount'] !== null ? number_format($ocr['extracted_amount'], 2, '.', '') : null;

        $upd = $db->prepare("
            UPDATE fund_audit_documents
            SET ocr_status = ?, ocr_raw_text = ?, extracted_amount = ?, extracted_date = ?,
                extracted_vendor = ?, extracted_description = ?,
                amount_mismatch_flag = ?, over_budget_flag = ?, audit_notes = ?
            WHERE id = ?
        ");
        $upd->bind_param(
            'ssssssiisi',
            $ocr['ocr_status'],
            $ocr['ocr_raw_text'],
            $amountStr,
            $ocr['extracted_date'],
            $ocr['extracted_vendor'],
            $ocr['extracted_description'],
            $mismatchInt,
            $overBudgetInt,
            $auditNotes,
            $docId
        );
        $upd->execute();
        $upd->close();

        setFlash($ocr['ocr_status'] === 'completed' ? 'success' : 'warning', $ocr['message']);
        redirect($baseUrl . '?doc_id=' . $docId);
    }

    if ($action === 'review') {
        $docId = (int) ($_POST['doc_id'] ?? 0);
        $decision = $_POST['decision'] ?? '';
        if (!in_array($decision, ['confirmed', 'flagged', 'rejected'], true)) {
            setFlash('danger', 'Invalid audit decision.');
            redirect($baseUrl . '?doc_id=' . $docId);
        }

        $stmt = $db->prepare('SELECT id, campaign_id, fund_allocation_id, disbursement_request_id FROM fund_audit_documents WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $docId);
        $stmt->execute();
        $rows = stmtFetchAllAssoc($stmt);
        $stmt->close();
        $doc = $rows[0] ?? null;

        if (!$doc) {
            setFlash('danger', 'Audit document not found.');
            redirect($baseUrl);
        }

        $amountInput = trim((string) ($_POST['extracted_amount'] ?? ''));
        $extractedAmount = ($amountInput !== '' && is_numeric($amountInput) && (float) $amountInput >= 0)
            ? round((float) $amountInput, 2)
            : null;
        $amountStr = $extractedAmount !== null ? number_format($extractedAmount, 2, '.', '') : null;

        $dateInput = trim((string) ($_POST['extracted_date'] ?? ''));
        $extractedDate = null;
        if ($dateInput !== '') {
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dateInput);
            $errs = DateTimeImmutable::getLastErrors();
            if ($dt === false || ($errs !== false && ($errs['warning_count'] > 0 || $errs['error_count'] > 0))) {
                setFlash('danger', 'Enter a valid document date (YYYY-MM-DD) or leave it blank.');
                redirect($baseUrl . '?doc_id=' . $docId);
            }
            $extractedDate = $dt->format('Y-m-d');
        }

        $vendor = trim((string) ($_POST['extracted_vendor'] ?? ''));
        $vendor = $vendor !== '' ? mb_substr($vendor, 0, 200, 'UTF-8') : null;
        $desc = trim((string) ($_POST['extracted_description'] ?? ''));
        $desc = $desc !== '' ? mb_substr($desc, 0, 2000, 'UTF-8') : null;
        $rawText = trim((string) ($_POST['ocr_raw_text'] ?? ''));
        $rawText = $rawText !== '' ? $rawText : null;
        $reviewNote = trim((string) ($_POST['review_note'] ?? ''));
        $reviewNote = $reviewNote !== '' ? mb_substr($reviewNote, 0, 2000, 'UTF-8') : null;

        $disc = evaluateAuditDiscrepancies(
            $db,
            (int) $doc['campaign_id'],
            $doc['fund_allocation_id'] ? (int) $doc['fund_allocation_id'] : null,
            $doc['disbursement_request_id'] ? (int) $doc['disbursement_request_id'] : null,
            $extractedAmount
        );
        $mismatchInt = $disc['amount_mismatch'] ? 1 : 0;
        $overBudgetInt = $disc['over_budget'] ? 1 : 0;
        $auditNotes = $disc['notes'] !== [] ? implode("\n", $disc['notes']) : null;

        $upd = $db->prepare("
            UPDATE fund_audit_documents
            SET extracted_amount = ?, extracted_date = ?, extracted_vendor = ?, extracted_description = ?,
                ocr_raw_text = ?, amount_mismatch_flag = ?, over_budget_flag = ?, audit_notes = ?,
                verification_status = ?, reviewed_by = ?, reviewed_at = NOW(), review_note = ?
            WHERE id = ?
        ");
        $upd->bind_param(
            'sssssiissisi',
            $amountStr,
            $extractedDate,
            $vendor,
            $desc,
            $rawText,
            $mismatchInt,
            $overBudgetInt,
            $auditNotes,
            $decision,
            $uid,
            $reviewNote,
            $docId
        );
        $upd->execute();
        $upd->close();

        setFlash('success', 'Audit document updated and marked as ' . ucfirst($decision) . '.');
        redirect($baseUrl . '?doc_id=' . $docId);
    }
}

// ── Load shared reference data ───────────────────────────
$campaigns = $db->query('SELECT id, title FROM campaigns ORDER BY title ASC');
$allocationsList = $db->query('SELECT fa.id, fa.campaign_id, fa.purpose, fa.amount, fa.status, c.title AS campaign_title FROM fund_allocations fa JOIN campaigns c ON c.id = fa.campaign_id ORDER BY fa.created_at DESC');
$disbursementsList = $db->query('SELECT dr.id, dr.campaign_id, dr.title, dr.amount, dr.status, c.title AS campaign_title FROM disbursement_requests dr JOIN campaigns c ON c.id = dr.campaign_id ORDER BY dr.created_at DESC');

$missingEvidence = getMissingEvidenceRecords($db, $tableReady);
$overBudgetCampaigns = getOverBudgetCampaigns($db);

$selectedDoc = null;
$docs = [];
$docCounts = ['all' => 0, 'pending_review' => 0, 'confirmed' => 0, 'flagged' => 0, 'rejected' => 0];
$statusFilter = trim((string) ($_GET['status'] ?? ''));
if (!in_array($statusFilter, ['pending_review', 'confirmed', 'flagged', 'rejected'], true)) {
    $statusFilter = '';
}
$selectedDocId = (int) ($_GET['doc_id'] ?? 0);

if ($tableReady) {
    $cntRes = $db->query('SELECT verification_status, COUNT(*) AS c FROM fund_audit_documents GROUP BY verification_status');
    if ($cntRes) {
        while ($r = $cntRes->fetch_assoc()) {
            $st = $r['verification_status'];
            if (isset($docCounts[$st])) {
                $docCounts[$st] = (int) $r['c'];
                $docCounts['all'] += (int) $r['c'];
            }
        }
    }

    if ($selectedDocId > 0) {
        $stmt = $db->prepare("
            SELECT fad.*, c.title AS campaign_title,
                   fa.purpose AS allocation_purpose, fa.amount AS allocation_amount,
                   dr.title AS disbursement_title, dr.amount AS disbursement_amount,
                   up.name AS uploaded_by_name, rv.name AS reviewed_by_name
            FROM fund_audit_documents fad
            JOIN campaigns c ON c.id = fad.campaign_id
            LEFT JOIN fund_allocations fa ON fa.id = fad.fund_allocation_id
            LEFT JOIN disbursement_requests dr ON dr.id = fad.disbursement_request_id
            JOIN users up ON up.id = fad.uploaded_by
            LEFT JOIN users rv ON rv.id = fad.reviewed_by
            WHERE fad.id = ?
            LIMIT 1
        ");
        $stmt->bind_param('i', $selectedDocId);
        $stmt->execute();
        $found = stmtFetchAllAssoc($stmt);
        $stmt->close();
        $selectedDoc = $found[0] ?? null;
    }

    $whereDoc = $statusFilter !== '' ? 'WHERE fad.verification_status = ?' : '';
    $stmt = $db->prepare("
        SELECT fad.*, c.title AS campaign_title,
               fa.purpose AS allocation_purpose, fa.amount AS allocation_amount,
               dr.title AS disbursement_title, dr.amount AS disbursement_amount,
               up.name AS uploaded_by_name
        FROM fund_audit_documents fad
        JOIN campaigns c ON c.id = fad.campaign_id
        LEFT JOIN fund_allocations fa ON fa.id = fad.fund_allocation_id
        LEFT JOIN disbursement_requests dr ON dr.id = fad.disbursement_request_id
        JOIN users up ON up.id = fad.uploaded_by
        $whereDoc
        ORDER BY fad.created_at DESC
    ");
    if ($statusFilter !== '') {
        $stmt->bind_param('s', $statusFilter);
    }
    $stmt->execute();
    $docs = stmtFetchAllAssoc($stmt);
    $stmt->close();
}

$missingTotal = count($missingEvidence['allocations']) + count($missingEvidence['disbursements']);
?>

<div style="display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:20px;gap:16px;flex-wrap:wrap;">
    <div>
        <h1 style="font-size:1.25rem;font-weight:700;color:#0f172a;margin:0 0 3px;display:flex;align-items:center;gap:9px;">
            <i class="bi bi-file-earmark-check-fill" style="color:#7c3aed;font-size:1rem;"></i>AI Fund Use Auditor &amp; OCR
        </h1>
        <p style="color:#64748b;font-size:.79rem;margin:0;">
            Upload receipts/invoices, extract fields via OCR, cross-check against allocations and campaign budgets, and confirm audit status.
        </p>
    </div>
</div>

<?php if (!$tableReady): ?>
    <div class="alert alert-danger">
        <strong>Migration Required:</strong> The <code>fund_audit_documents</code> table does not exist in your database yet. Run <code>database/migrations/20261209_fund_audit_documents.sql</code> in phpMyAdmin to enable document uploads and review storage. Live missing-document and over-budget checks are still shown below.
    </div>
<?php endif; ?>

<?php if (!$geminiStatus['configured']): ?>
    <div class="alert alert-warning">
        <strong>Gemini OCR is not configured yet:</strong> Uploaded documents will be saved with status <em>unavailable</em> for manual entry/review until <code>GEMINI_API_KEY</code> is set in Apache/PHP or <code>config/gemini.php</code>.
    </div>
<?php endif; ?>

<!-- Summary KPIs -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-bottom:20px;">
    <?php
    $summaryCards = [
        [$docCounts['all'],            'Audited Docs',         '#ede9fe', '#7c3aed', 'bi-files'],
        [$docCounts['pending_review'], 'Pending Review',       '#fef9c3', '#854d0e', 'bi-clock-fill'],
        [$docCounts['confirmed'],      'Confirmed',            '#dcfce7', '#15803d', 'bi-check-circle-fill'],
        [$docCounts['flagged'],        'Flagged Mismatch',     '#fee2e2', '#991b1b', 'bi-exclamation-triangle-fill'],
        [$missingTotal,                'Missing Evidence',     '#fff7ed', '#c2410c', 'bi-file-earmark-x-fill'],
        [count($overBudgetCampaigns),  'Over-Budget Campaigns','#fee2e2', '#dc2626', 'bi-graph-down-arrow'],
    ];
    foreach ($summaryCards as [$val, $lbl, $bg, $col, $ic]):
    ?>
    <div style="background:white;border:1px solid #e2e8f0;border-radius:12px;padding:14px 16px;display:flex;align-items:center;gap:12px;">
        <div style="width:38px;height:38px;border-radius:10px;background:<?= $bg ?>;color:<?= $col ?>;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
            <i class="bi <?= $ic ?>"></i>
        </div>
        <div>
            <div style="font-size:1.3rem;font-weight:800;color:#0f172a;line-height:1.1;"><?= (int) $val ?></div>
            <div style="font-size:.67rem;font-weight:700;text-transform:uppercase;color:#94a3b8;margin-top:2px;"><?= $lbl ?></div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<?php if ($selectedDoc):
    $isPdf = strtolower((string) $selectedDoc['mime_type']) === 'application/pdf';
    $fileUrl = SITE_URL . '/' . ltrim((string) $selectedDoc['file_path'], '/');
?>
<!-- Selected Document Review Panel -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2 py-3">
        <div>
            <h2 class="h6 mb-0 fw-bold">
                <i class="bi bi-search me-1 text-primary"></i>
                Review Document #<?= (int) $selectedDoc['id'] ?> — <?= htmlspecialchars($selectedDoc['original_filename'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
            </h2>
            <div class="small text-muted">
                Campaign: <?= htmlspecialchars($selectedDoc['campaign_title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> ·
                Uploaded by <?= htmlspecialchars($selectedDoc['uploaded_by_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> ·
                OCR: <strong><?= htmlspecialchars(ucfirst($selectedDoc['ocr_status']), ENT_QUOTES, 'UTF-8') ?></strong>
            </div>
        </div>
        <div class="d-flex gap-2">
            <form method="POST" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="rerun_ocr">
                <input type="hidden" name="doc_id" value="<?= (int) $selectedDoc['id'] ?>">
                <button type="submit" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-arrow-clockwise me-1"></i>Re-run AI OCR
                </button>
            </form>
            <a href="<?= $baseUrl ?>" class="btn btn-outline-secondary btn-sm">Close</a>
        </div>
    </div>
    <div class="card-body">
        <?php if (!empty($selectedDoc['amount_mismatch_flag']) || !empty($selectedDoc['over_budget_flag'])): ?>
            <div class="alert alert-danger">
                <strong><i class="bi bi-exclamation-triangle-fill me-1"></i>Discrepancy Detected:</strong>
                <div class="small mt-1"><?= nl2br(htmlspecialchars((string) ($selectedDoc['audit_notes'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></div>
            </div>
        <?php endif; ?>

        <div class="row g-4">
            <div class="col-lg-5">
                <div class="border rounded-3 p-2 bg-light text-center">
                    <?php if ($isPdf): ?>
                        <div class="py-4">
                            <i class="bi bi-file-earmark-pdf text-danger" style="font-size:3rem;"></i>
                            <div class="small text-muted mt-2 mb-3">PDF Document</div>
                            <a href="<?= htmlspecialchars($fileUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener" class="btn btn-sm btn-primary">
                                <i class="bi bi-box-arrow-up-right me-1"></i>Open PDF
                            </a>
                        </div>
                    <?php else: ?>
                        <a href="<?= htmlspecialchars($fileUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">
                            <img src="<?= htmlspecialchars($fileUrl, ENT_QUOTES, 'UTF-8') ?>" alt="Audit document preview" class="img-fluid rounded" style="max-height:420px;object-fit:contain;">
                        </a>
                    <?php endif; ?>
                </div>
                <?php if (!empty($selectedDoc['allocation_purpose'])): ?>
                    <div class="mt-3 p-2 border rounded bg-white small">
                        <strong>Linked Allocation:</strong> <?= htmlspecialchars($selectedDoc['allocation_purpose'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                        (<?= formatCurrency($selectedDoc['allocation_amount']) ?>)
                    </div>
                <?php endif; ?>
                <?php if (!empty($selectedDoc['disbursement_title'])): ?>
                    <div class="mt-2 p-2 border rounded bg-white small">
                        <strong>Linked Disbursement:</strong> <?= htmlspecialchars($selectedDoc['disbursement_title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                        (<?= formatCurrency($selectedDoc['disbursement_amount']) ?>)
                    </div>
                <?php endif; ?>
            </div>

            <div class="col-lg-7">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="review">
                    <input type="hidden" name="doc_id" value="<?= (int) $selectedDoc['id'] ?>">

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold" for="extracted_amount">Extracted Amount (VND)</label>
                            <input class="form-control" id="extracted_amount" name="extracted_amount" type="number" step="0.01" min="0"
                                   value="<?= htmlspecialchars((string) ($selectedDoc['extracted_amount'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold" for="extracted_date">Document Date</label>
                            <input class="form-control" id="extracted_date" name="extracted_date" type="date"
                                   value="<?= htmlspecialchars((string) ($selectedDoc['extracted_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="extracted_vendor">Vendor / Issuer</label>
                        <input class="form-control" id="extracted_vendor" name="extracted_vendor" maxlength="200"
                               value="<?= htmlspecialchars((string) ($selectedDoc['extracted_vendor'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="extracted_description">Expense Description</label>
                        <textarea class="form-control" id="extracted_description" name="extracted_description" rows="2" maxlength="2000"><?= htmlspecialchars((string) ($selectedDoc['extracted_description'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="ocr_raw_text">Extracted OCR Raw Text</label>
                        <textarea class="form-control font-monospace small" id="ocr_raw_text" name="ocr_raw_text" rows="4"><?= htmlspecialchars((string) ($selectedDoc['ocr_raw_text'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="review_note">Finance / Manager Review Note</label>
                        <textarea class="form-control" id="review_note" name="review_note" rows="2" maxlength="2000"
                                  placeholder="Record verification findings or discrepancy notes..."><?= htmlspecialchars((string) ($selectedDoc['review_note'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
                    </div>

                    <div class="d-flex flex-wrap gap-2">
                        <button type="submit" name="decision" value="confirmed" class="btn btn-success">
                            <i class="bi bi-check-circle me-1"></i>Confirm &amp; Verify
                        </button>
                        <button type="submit" name="decision" value="flagged" class="btn btn-warning">
                            <i class="bi bi-flag me-1"></i>Flag Discrepancy
                        </button>
                        <button type="submit" name="decision" value="rejected" class="btn btn-outline-danger">
                            <i class="bi bi-x-circle me-1"></i>Reject Document
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Upload & OCR Form + Document Queue -->
<div class="row g-4 mb-4">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white fw-bold">
                <i class="bi bi-cloud-arrow-up me-1 text-primary"></i>Upload Receipt / Invoice
            </div>
            <div class="card-body">
                <form method="POST" enctype="multipart/form-data" id="auditUploadForm">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="upload">

                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="audit_campaign">Campaign <span class="text-danger">*</span></label>
                        <select class="form-select" id="audit_campaign" name="campaign_id" required>
                            <option value="">Select campaign...</option>
                            <?php if ($campaigns): while ($c = $campaigns->fetch_assoc()): ?>
                                <option value="<?= (int) $c['id'] ?>"><?= htmlspecialchars($c['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></option>
                            <?php endwhile; endif; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="audit_alloc">Link Fund Allocation (optional)</label>
                        <select class="form-select form-select-sm" id="audit_alloc" name="fund_allocation_id">
                            <option value="">None</option>
                            <?php if ($allocationsList): while ($fa = $allocationsList->fetch_assoc()): ?>
                                <option value="<?= (int) $fa['id'] ?>">
                                    #<?= (int) $fa['id'] ?> · <?= htmlspecialchars(mb_strimwidth($fa['campaign_title'], 0, 22, '…'), ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars($fa['purpose'], ENT_QUOTES, 'UTF-8') ?> (<?= formatCurrency($fa['amount']) ?>)
                                </option>
                            <?php endwhile; endif; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="audit_disb">Link Disbursement Request (optional)</label>
                        <select class="form-select form-select-sm" id="audit_disb" name="disbursement_request_id">
                            <option value="">None</option>
                            <?php if ($disbursementsList): while ($dr = $disbursementsList->fetch_assoc()): ?>
                                <option value="<?= (int) $dr['id'] ?>">
                                    #<?= (int) $dr['id'] ?> · <?= htmlspecialchars(mb_strimwidth($dr['campaign_title'], 0, 22, '…'), ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars($dr['title'], ENT_QUOTES, 'UTF-8') ?> (<?= formatCurrency($dr['amount']) ?>)
                                </option>
                            <?php endwhile; endif; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="audit_file">Financial Document <span class="text-danger">*</span></label>
                        <input class="form-control" id="audit_file" name="audit_file" type="file" accept=".jpg,.jpeg,.png,.webp,.gif,.pdf" required>
                        <div class="form-text">JPG, PNG, WebP, GIF, or PDF (max 5 MB).</div>
                    </div>

                    <button type="submit" id="auditUploadBtn" class="btn btn-primary w-100" <?= !$tableReady ? 'disabled' : '' ?>>
                        <i class="bi bi-stars me-1"></i>Upload &amp; Run AI OCR
                    </button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span class="fw-bold"><i class="bi bi-list-check me-1 text-primary"></i>Audited Documents</span>
                <div class="d-flex flex-wrap gap-1">
                    <?php foreach ([
                        ''               => 'All',
                        'pending_review' => 'Pending',
                        'flagged'        => 'Flagged',
                        'confirmed'      => 'Confirmed',
                        'rejected'       => 'Rejected',
                    ] as $k => $lbl): ?>
                        <a href="<?= $baseUrl . ($k !== '' ? '?status=' . $k : '') ?>"
                           class="btn btn-sm <?= $statusFilter === $k ? 'btn-dark' : 'btn-outline-secondary' ?>">
                            <?= $lbl ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Document</th>
                            <th>Campaign</th>
                            <th>Extracted</th>
                            <th>Flags</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($docs)): ?>
                        <tr>
                            <td colspan="6" class="text-center text-muted py-5">
                                No audit documents uploaded yet.
                            </td>
                        </tr>
                    <?php else: foreach ($docs as $d):
                        $vBadge = match ($d['verification_status']) {
                            'confirmed' => 'bg-success-subtle text-success',
                            'flagged'   => 'bg-danger-subtle text-danger',
                            'rejected'  => 'bg-secondary-subtle text-secondary',
                            default     => 'bg-warning-subtle text-warning-emphasis',
                        };
                    ?>
                        <tr>
                            <td class="small">
                                <div class="fw-semibold"><?= htmlspecialchars($d['original_filename'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                                <div class="text-muted">OCR: <?= htmlspecialchars($d['ocr_status'], ENT_QUOTES, 'UTF-8') ?> · <?= formatDate($d['created_at']) ?></div>
                            </td>
                            <td class="small"><?= htmlspecialchars(mb_strimwidth($d['campaign_title'], 0, 26, '…'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                            <td class="small">
                                <strong><?= $d['extracted_amount'] !== null ? formatCurrency($d['extracted_amount']) : '—' ?></strong><br>
                                <span class="text-muted"><?= htmlspecialchars($d['extracted_vendor'] ?? 'Unknown vendor', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                            </td>
                            <td class="small">
                                <?php if (!empty($d['amount_mismatch_flag'])): ?>
                                    <span class="badge bg-danger">Amount Mismatch</span>
                                <?php endif; ?>
                                <?php if (!empty($d['over_budget_flag'])): ?>
                                    <span class="badge bg-warning text-dark">Over Budget</span>
                                <?php endif; ?>
                                <?php if (empty($d['amount_mismatch_flag']) && empty($d['over_budget_flag'])): ?>
                                    <span class="text-muted">None</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge <?= $vBadge ?>"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $d['verification_status'])), ENT_QUOTES, 'UTF-8') ?></span>
                            </td>
                            <td>
                                <a href="<?= $baseUrl ?>?doc_id=<?= (int) $d['id'] ?>" class="btn btn-sm btn-outline-primary">Review</a>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Missing Supporting Documents & Over-Budget Campaigns -->
<div class="row g-4">
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white fw-bold text-warning-emphasis">
                <i class="bi bi-file-earmark-x me-1"></i>Missing Supporting Documents (<?= $missingTotal ?>)
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Type</th>
                            <th>Campaign</th>
                            <th>Purpose / Title</th>
                            <th>Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($missingTotal === 0): ?>
                        <tr><td colspan="4" class="text-center text-muted py-4">All disbursed/approved items have supporting evidence.</td></tr>
                    <?php else: ?>
                        <?php foreach ($missingEvidence['allocations'] as $ma): ?>
                        <tr class="small">
                            <td><span class="badge bg-info-subtle text-info-emphasis">Allocation #<?= (int) $ma['id'] ?></span></td>
                            <td><?= htmlspecialchars(mb_strimwidth($ma['campaign_title'], 0, 22, '…'), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($ma['purpose'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                            <td class="fw-semibold text-nowrap"><?= formatCurrency($ma['amount']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php foreach ($missingEvidence['disbursements'] as $md): ?>
                        <tr class="small">
                            <td><span class="badge bg-warning-subtle text-warning-emphasis">Disbursement #<?= (int) $md['id'] ?></span></td>
                            <td><?= htmlspecialchars(mb_strimwidth($md['campaign_title'], 0, 22, '…'), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($md['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                            <td class="fw-semibold text-nowrap"><?= formatCurrency($md['amount']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white fw-bold text-danger">
                <i class="bi bi-exclamation-octagon me-1"></i>Over-Budget Campaigns (<?= count($overBudgetCampaigns) ?>)
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Campaign</th>
                            <th>Verified Raised</th>
                            <th>Committed</th>
                            <th>Excess</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($overBudgetCampaigns)): ?>
                        <tr><td colspan="4" class="text-center text-muted py-4">No campaigns currently exceed verified raised funds.</td></tr>
                    <?php else: foreach ($overBudgetCampaigns as $ob): ?>
                        <tr class="small">
                            <td class="fw-semibold"><?= htmlspecialchars($ob['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                            <td class="text-nowrap"><?= formatCurrency($ob['verified_raised']) ?></td>
                            <td class="text-nowrap"><?= formatCurrency($ob['committed']) ?></td>
                            <td class="text-danger fw-bold text-nowrap">+<?= formatCurrency($ob['excess']) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
document.getElementById('auditUploadForm')?.addEventListener('submit', function () {
    const btn = document.getElementById('auditUploadBtn');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Uploading &amp; Extracting...';
    }
});
</script>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
