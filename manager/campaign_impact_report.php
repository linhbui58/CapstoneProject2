<?php
$pageTitle = 'Campaign Impact Report';
$activePage = 'reports';
require_once dirname(__DIR__) . '/includes/header.php';
requireRole('manager');
require_once dirname(__DIR__) . '/includes/campaign_impact_ai.php';
require_once dirname(__DIR__) . '/includes/verification_helper.php';

$db = getApplicationDB();
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$campaignId = (int)($_POST['campaign_id'] ?? $_GET['campaign_id'] ?? 0);
$campaignOptions = $db->query("SELECT id,title,status FROM campaigns ORDER BY title ASC");

$campaign = null;
$donations = null;
$donorCount = 0;
$allocations = [];
$disbursements = [];
$auditEvidenceBySource = [];
$auditTableResult = $db->query("SHOW TABLES LIKE 'fund_audit_documents'");
$auditTableExists = $auditTableResult instanceof mysqli_result && $auditTableResult->num_rows > 0;
$updates = [];
$verifiedRaised = 0.0;
$allocated = 0.0;
$disbursed = 0.0;
$summary = '';
$summaryMode = 'Template Summary';
$summaryError = '';

if ($campaignId > 0) {
    $stmt = $db->prepare("SELECT c.*, u.name AS created_by_name FROM campaigns c JOIN users u ON u.id=c.created_by WHERE c.id=? LIMIT 1");
    $stmt->bind_param('i',$campaignId);
    $stmt->execute();
    $rows = stmtFetchAllAssoc($stmt);
    $stmt->close();
    $campaign = $rows[0] ?? null;
}

if ($campaign) {
    $stmt = $db->prepare("SELECT COALESCE(SUM(amount),0) AS raised,COUNT(*) AS count,COUNT(DISTINCT donor_id) AS donors FROM donations WHERE campaign_id=? AND status='verified'");
    $stmt->bind_param('i',$campaignId);
    $stmt->execute();
    $verified = stmtFetchAllAssoc($stmt)[0] ?? [];
    $stmt->close();
    $verifiedRaised = (float)($verified['raised'] ?? 0);
    $donorCount = (int)($verified['donors'] ?? 0);

    $stmt = $db->prepare("SELECT id,purpose,description,amount,status,allocation_date,evidence_url FROM fund_allocations WHERE campaign_id=? ORDER BY allocation_date DESC");
    $stmt->bind_param('i',$campaignId);
    $stmt->execute();
    $allocations = stmtFetchAllAssoc($stmt);
    $stmt->close();
    foreach ($allocations as $allocation) $allocated += (float)$allocation['amount'];

    $stmt = $db->prepare("SELECT id,title,beneficiary,amount,status,evidence_url,reviewed_at,disbursed_at FROM disbursement_requests WHERE campaign_id=? ORDER BY created_at DESC");
    $stmt->bind_param('i',$campaignId);
    $stmt->execute();
    $disbursements = stmtFetchAllAssoc($stmt);
    $stmt->close();
    foreach ($disbursements as $disbursement) {
        if ($disbursement['status']==='disbursed') $disbursed += (float)$disbursement['amount'];
    }

    if ($auditTableExists) {
        $stmt = $db->prepare("
            SELECT fund_allocation_id, disbursement_request_id,
                   SUM(verification_status = 'confirmed') AS confirmed_count,
                   SUM(verification_status = 'pending_review') AS pending_count,
                   SUM(verification_status IN ('flagged', 'rejected')) AS not_confirmed_count
            FROM fund_audit_documents
            WHERE campaign_id = ?
            GROUP BY fund_allocation_id, disbursement_request_id
        ");
        $stmt->bind_param('i', $campaignId);
        $stmt->execute();
        foreach (stmtFetchAllAssoc($stmt) as $evidence) {
            $counts = [
                'confirmed' => (int) $evidence['confirmed_count'],
                'pending' => (int) $evidence['pending_count'],
                'not_confirmed' => (int) $evidence['not_confirmed_count'],
            ];
            if ($evidence['fund_allocation_id'] !== null) {
                $auditEvidenceBySource['allocation:' . (int) $evidence['fund_allocation_id']] = $counts;
            }
            if ($evidence['disbursement_request_id'] !== null) {
                $auditEvidenceBySource['disbursement:' . (int) $evidence['disbursement_request_id']] = $counts;
            }
        }
        $stmt->close();
    }

    $stmt = $db->prepare("SELECT title,content,created_at,is_published FROM campaign_updates WHERE campaign_id=? AND is_published=1 ORDER BY created_at DESC");
    $stmt->bind_param('i',$campaignId);
    $stmt->execute();
    $updates = stmtFetchAllAssoc($stmt);
    $stmt->close();

    $target = (float)$campaign['target_amount'];
    $pct = $target>0 ? round(($verifiedRaised/$target)*100,1) : null;
    $summary = '"' . $campaign['title'] . '" has recorded ' . formatCurrency($verifiedRaised)
        . ' in verified donations from ' . number_format($donorCount) . ' unique donor(s).';
    if ($pct!==null) $summary .= ' This represents ' . number_format($pct,1) . '% of the campaign target.';
    $summary .= ' Recorded fund allocations total ' . formatCurrency($allocated)
        . ', while disbursement records marked disbursed total ' . formatCurrency($disbursed) . '.';
    $summary .= ' ' . number_format(count($updates)) . ' published campaign impact update(s) are available.';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'generate_ai_summary')) {
        $csrfToken = $_POST['csrf_token'] ?? '';
        if (!is_string($csrfToken) || !hash_equals($_SESSION['csrf_token'], $csrfToken)) {
            $summaryError = 'Invalid security token. Refresh the page and try again.';
        } else {
            $confirmedAllocations = [];
            foreach ($allocations as $allocation) {
                $confirmedCount = (int) ($auditEvidenceBySource['allocation:' . (int) $allocation['id']]['confirmed'] ?? 0);
                if ($confirmedCount > 0) {
                    $confirmedAllocations[] = [
                        'purpose' => $allocation['purpose'],
                        'amount' => (float) $allocation['amount'],
                        'confirmed_documents' => $confirmedCount,
                    ];
                }
            }
            $confirmedDisbursements = [];
            foreach ($disbursements as $disbursement) {
                $confirmedCount = (int) ($auditEvidenceBySource['disbursement:' . (int) $disbursement['id']]['confirmed'] ?? 0);
                if ($disbursement['status'] === 'disbursed' && $confirmedCount > 0) {
                    $confirmedDisbursements[] = [
                        'title' => $disbursement['title'],
                        'amount' => (float) $disbursement['amount'],
                        'confirmed_documents' => $confirmedCount,
                    ];
                }
            }

            try {
                $cfg = getGeminiConfig(false);
                if (!$cfg['configured']) {
                    $summaryError = 'Gemini is not configured. The verified template summary is shown instead.';
                } else {
                    $summary = generateCampaignImpactSummary([
                        'campaign' => $campaign['title'],
                        'target_amount' => $target,
                        'verified_donations' => $verifiedRaised,
                        'target_attainment_percent' => $target > 0 ? round(($verifiedRaised / $target) * 100, 1) : null,
                        'allocations_with_confirmed_documents' => $confirmedAllocations,
                        'disbursements_with_confirmed_documents' => $confirmedDisbursements,
                        'published_campaign_updates' => array_map(
                            static fn($update) => [
                                'title' => $update['title'],
                                'content' => mb_strimwidth($update['content'], 0, 1000, '…', 'UTF-8'),
                            ],
                            array_slice($updates, 0, 5)
                        ),
                    ]);
                    $summaryMode = 'AI Summary - Verified Data';
                }
            } catch (Throwable $exception) {
                error_log('Impact report AI summary failed: ' . $exception->getMessage());
                $summaryError = 'AI summary unavailable. The verified template summary is shown instead.';
            }
        }
    }
}
?>

<style>
.impact-report{max-width:980px}.impact-report-paper{background:#fff;border:1px solid #dde5ed;border-radius:14px;overflow:hidden}.impact-report-header{padding:22px;border-bottom:1px solid #edf1f5}.impact-report-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;padding:16px}.impact-report-kpi{border:1px solid #e7edf3;border-radius:10px;padding:12px}.impact-report-section{padding:18px 22px;border-top:1px solid #edf1f5}.impact-report-summary{border-left:4px solid #3b82f6;background:#f8fbfe;border-radius:0 10px 10px 0;padding:14px}
@media(max-width:767.98px){.impact-report-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media print{.sidebar,.topbar,.impact-report-controls,footer{display:none!important}.main-content{margin:0!important}.impact-report-paper{border:0}.impact-report-kpi{break-inside:avoid}}
</style>

<div class="impact-report">
    <div class="d-flex justify-content-between align-items-end gap-3 mb-3 impact-report-controls">
        <div>
            <h1 class="h4 fw-bold mb-1">Campaign Impact Report</h1>
            <p class="small text-muted mb-0">Verified performance and fund-use evidence.</p>
        </div>
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print / Save PDF</button>
    </div>

    <form method="GET" class="d-flex gap-2 mb-3 impact-report-controls">
        <select name="campaign_id" class="form-select" required>
            <option value="">Select campaign...</option>
            <?php if($campaignOptions) while($option=$campaignOptions->fetch_assoc()):
                $id=(int)$option['id'];
            ?>
                <option value="<?= $id ?>" <?= $campaignId==$id?'selected':'' ?>><?= htmlspecialchars($option['title'],ENT_QUOTES,'UTF-8') ?> (<?= htmlspecialchars($option['status'],ENT_QUOTES,'UTF-8') ?>)</option>
            <?php endwhile; ?>
        </select>
        <button class="btn btn-primary text-nowrap">Open Report</button>
    </form>

    <?php if($summaryError): ?><div class="alert alert-warning py-2 small"><?= htmlspecialchars($summaryError,ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>

    <?php if(!$campaign): ?>
        <div class="alert alert-light border text-muted">Select a campaign to build a verified impact report.</div>
    <?php else:
        $pct=$campaign['target_amount']>0?round(($verifiedRaised/(float)$campaign['target_amount'])*100,1):null;
    ?>
    <article class="impact-report-paper">
        <header class="impact-report-header">
            <div class="small text-muted">VCF Campaign Impact Report · Generated <?= date('d M Y') ?></div>
            <h2 class="h5 fw-bold mt-1 mb-1"><?= htmlspecialchars($campaign['title'],ENT_QUOTES,'UTF-8') ?></h2>
            <div class="small text-muted"><?= htmlspecialchars($campaign['location_name'] ?: 'Location not recorded',ENT_QUOTES,'UTF-8') ?> · <?= formatDate($campaign['start_date']) ?> to <?= formatDate($campaign['end_date']) ?></div>
        </header>

        <div class="impact-report-grid">
            <div class="impact-report-kpi"><div class="small text-muted">Verified Donations</div><strong><?= formatCurrency($verifiedRaised) ?></strong></div>
            <div class="impact-report-kpi"><div class="small text-muted">Unique Donors</div><strong><?= number_format($donorCount) ?></strong></div>
            <div class="impact-report-kpi"><div class="small text-muted">Fund Allocations</div><strong><?= formatCurrency($allocated) ?></strong></div>
            <div class="impact-report-kpi"><div class="small text-muted">Disbursed</div><strong><?= formatCurrency($disbursed) ?></strong></div>
        </div>

        <section class="impact-report-section">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <div class="fw-bold small">Impact Summary <span class="badge bg-light text-secondary"><?= htmlspecialchars($summaryMode,ENT_QUOTES,'UTF-8') ?></span></div>
                <form method="POST" class="impact-report-controls">
                    <input type="hidden" name="campaign_id" value="<?= (int) $campaignId ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="generate_ai_summary">
                    <button class="btn btn-sm btn-outline-primary"><i class="bi bi-stars me-1"></i>Generate AI Summary</button>
                </form>
            </div>
            <textarea id="impactSummaryEditor" class="form-control form-control-sm impact-report-controls" rows="6" aria-label="Editable impact summary"><?= htmlspecialchars($summary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
            <div id="impactSummaryPrint" class="impact-report-summary small" aria-hidden="true"><?= nl2br(htmlspecialchars($summary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></div>
        </section>

        <section class="impact-report-section">
            <div class="fw-bold small mb-2">Fund Allocations (<?= count($allocations) ?>)</div>
            <?php if(!$allocations): ?><div class="text-muted small">No fund allocation records.</div><?php else: ?>
            <div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Purpose</th><th>Status</th><th>Evidence</th><th class="text-end">Amount</th></tr></thead><tbody>
            <?php foreach($allocations as $allocation):
                $evidenceState = $auditEvidenceBySource['allocation:' . (int) $allocation['id']] ?? ['confirmed'=>0,'pending'=>0,'not_confirmed'=>0];
                $evidenceLabel = $evidenceState['confirmed'] > 0
                    ? $evidenceState['confirmed'] . ' human-confirmed document(s)'
                    : ($evidenceState['pending'] > 0 ? 'Pending human review' : 'No human-confirmed evidence');
            ?>
            <tr class="small">
                <td><?= htmlspecialchars($allocation['purpose'],ENT_QUOTES,'UTF-8') ?></td>
                <td><?= htmlspecialchars($allocation['status'],ENT_QUOTES,'UTF-8') ?></td>
                <td>
                    <?= htmlspecialchars($evidenceLabel, ENT_QUOTES, 'UTF-8') ?>
                    <?php if($evidenceState['not_confirmed'] > 0): ?><span class="text-warning">(<?= $evidenceState['not_confirmed'] ?> flagged/rejected)</span><?php endif; ?>
                    <?php if(!empty($allocation['evidence_url'])): ?><div class="text-muted">URL recorded; not treated as human-confirmed</div><?php endif; ?>
                </td>
                <td class="text-end fw-bold"><?= formatCurrency($allocation['amount']) ?></td>
            </tr>
            <?php endforeach;?>
            </tbody></table></div><?php endif;?>
        </section>

        <section class="impact-report-section">
            <div class="fw-bold small mb-2">Disbursement Records (<?= count($disbursements) ?>)</div>
            <?php if(!$disbursements): ?><div class="text-muted small">No disbursement records.</div><?php else: ?>
            <div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Title</th><th>Beneficiary</th><th>Status</th><th>Evidence</th><th class="text-end">Amount</th></tr></thead><tbody>
            <?php foreach($disbursements as $disbursement):
                $evidenceState = $auditEvidenceBySource['disbursement:' . (int) $disbursement['id']] ?? ['confirmed'=>0,'pending'=>0,'not_confirmed'=>0];
                $evidenceLabel = $evidenceState['confirmed'] > 0
                    ? $evidenceState['confirmed'] . ' human-confirmed document(s)'
                    : ($evidenceState['pending'] > 0 ? 'Pending human review' : 'No human-confirmed evidence');
            ?>
            <tr class="small">
                <td><?= htmlspecialchars($disbursement['title'],ENT_QUOTES,'UTF-8') ?></td>
                <td><?= htmlspecialchars($disbursement['beneficiary'],ENT_QUOTES,'UTF-8') ?></td>
                <td><?= htmlspecialchars($disbursement['status'],ENT_QUOTES,'UTF-8') ?></td>
                <td>
                    <?= htmlspecialchars($evidenceLabel, ENT_QUOTES, 'UTF-8') ?>
                    <?php if($evidenceState['not_confirmed'] > 0): ?><span class="text-warning">(<?= $evidenceState['not_confirmed'] ?> flagged/rejected)</span><?php endif; ?>
                    <?php if(!empty($disbursement['evidence_url'])): ?><div class="text-muted">URL recorded; not treated as human-confirmed</div><?php endif; ?>
                </td>
                <td class="text-end fw-bold"><?= formatCurrency($disbursement['amount']) ?></td>
            </tr>
            <?php endforeach;?>
            </tbody></table></div><?php endif;?>
        </section>

        <section class="impact-report-section">
            <div class="fw-bold small mb-2">Published Impact Activities (<?= count($updates) ?>)</div>
            <?php if(!$updates): ?><div class="text-muted small">No published campaign activity updates.</div><?php else: foreach($updates as $update): ?>
            <div class="small mb-2"><strong><?= htmlspecialchars($update['title'],ENT_QUOTES,'UTF-8') ?></strong> · <?= formatDate($update['created_at']) ?><br><span class="text-muted"><?= nl2br(htmlspecialchars(mb_strimwidth($update['content'],0,500,'…'),ENT_QUOTES,'UTF-8')) ?></span></div>
            <?php endforeach; endif;?>
        </section>

        <section class="impact-report-section small text-muted">
            Target attainment: <?= $pct===null?'Unavailable':number_format($pct,1).'%' ?>. Actual figures come from verified donations and recorded allocation/disbursement/activity tables. AI text may only summarize supplied data and is not verification evidence.
        </section>
    </article>
    <?php endif; ?>
</div>

<style>
@media print {
    #impactSummaryEditor { display:none!important; }
    #impactSummaryPrint { display:block!important; white-space:pre-wrap; }
}
@media screen {
    #impactSummaryPrint { display:none; }
}
</style>
<script>
window.addEventListener('beforeprint', function () {
    const editor = document.getElementById('impactSummaryEditor');
    const printSummary = document.getElementById('impactSummaryPrint');
    if (editor && printSummary) {
        printSummary.textContent = editor.value;
    }
});
</script>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
