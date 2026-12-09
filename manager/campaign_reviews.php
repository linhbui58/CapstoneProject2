<?php
$pageTitle = 'AI Campaign Reviews';
$activePage = 'campaign_reviews';
require_once dirname(__DIR__) . '/includes/header.php';
requireRole('manager');

$db = getApplicationDB();
$userId = (int) $user['id'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!is_string($csrfToken) || !hash_equals($_SESSION['csrf_token'], $csrfToken)) {
        setFlash('danger', 'Invalid security token. Refresh the page and try again.');
        redirect(SITE_URL . '/manager/campaign_reviews.php');
    }

    $campaignId = (int) ($_POST['campaign_id'] ?? 0);
    $action = $_POST['action'] ?? '';
    $reviewNoteInput = $_POST['review_note'] ?? '';
    $reviewNote = is_string($reviewNoteInput) ? trim($reviewNoteInput) : '';
    if ($campaignId <= 0 || !in_array($action, ['approve', 'request_changes'], true)) {
        setFlash('danger', 'Invalid campaign review action.');
        redirect(SITE_URL . '/manager/campaign_reviews.php');
    }
    if ($action === 'request_changes' && $reviewNote === '') {
        setFlash('danger', 'Add a note explaining the requested changes.');
        redirect(SITE_URL . '/manager/campaign_reviews.php');
    }
    if (mb_strlen($reviewNote, 'UTF-8') > 2000) {
        setFlash('danger', 'Review notes must be 2,000 characters or fewer.');
        redirect(SITE_URL . '/manager/campaign_reviews.php');
    }

    $transactionStarted = false;
    try {
        if (!$db->begin_transaction()) {
            throw new RuntimeException('Unable to start the campaign review.');
        }
        $transactionStarted = true;

        $lock = $db->prepare(
            "SELECT campaign_id FROM campaign_ai_plans
             WHERE campaign_id = ? AND review_status = 'pending_review'
             FOR UPDATE"
        );
        if (!$lock || !$lock->bind_param('i', $campaignId) || !$lock->execute()) {
            throw new RuntimeException('Unable to load the campaign review: ' . $db->error);
        }
        $lock->bind_result($lockedCampaignId);
        $found = $lock->fetch();
        $lock->close();
        if (!$found) {
            throw new RuntimeException('This campaign is no longer waiting for review.');
        }

        if ($action === 'approve') {
            $campaignUpdate = $db->prepare("UPDATE campaigns SET status = 'active' WHERE id = ?");
            if (!$campaignUpdate || !$campaignUpdate->bind_param('i', $campaignId) || !$campaignUpdate->execute()) {
                throw new RuntimeException('Unable to publish the approved campaign: ' . $db->error);
            }
            $campaignUpdate->close();

            $reviewUpdate = $db->prepare(
                "UPDATE campaign_ai_plans
                 SET review_status = 'approved', reviewed_by = ?, reviewed_at = NOW(), review_note = NULL
                 WHERE campaign_id = ? AND review_status = 'pending_review'"
            );
            if (!$reviewUpdate || !$reviewUpdate->bind_param('ii', $userId, $campaignId) || !$reviewUpdate->execute()
                || $reviewUpdate->affected_rows !== 1) {
                throw new RuntimeException('Unable to record the campaign approval: ' . $db->error);
            }
            $reviewUpdate->close();
        } else {
            $reviewUpdate = $db->prepare(
                "UPDATE campaign_ai_plans
                 SET review_status = 'changes_requested', reviewed_by = ?, reviewed_at = NOW(), review_note = ?
                 WHERE campaign_id = ? AND review_status = 'pending_review'"
            );
            if (!$reviewUpdate || !$reviewUpdate->bind_param('isi', $userId, $reviewNote, $campaignId)
                || !$reviewUpdate->execute() || $reviewUpdate->affected_rows !== 1) {
                throw new RuntimeException('Unable to record the requested changes: ' . $db->error);
            }
            $reviewUpdate->close();
        }

        if (!$db->commit()) {
            throw new RuntimeException('Unable to complete the campaign review.');
        }
        $transactionStarted = false;
        setFlash(
            'success',
            $action === 'approve'
                ? 'Campaign approved and published.'
                : 'Changes requested. The campaign remains a draft.'
        );
    } catch (mysqli_sql_exception | RuntimeException $exception) {
        if ($transactionStarted) {
            $db->rollback();
        }
        error_log('AI campaign review failed: ' . $exception->getMessage());
        setFlash('danger', 'Unable to complete the review. Refresh the page and check the PHP error log if the problem continues.');
    }

    redirect(SITE_URL . '/manager/campaign_reviews.php');
}

$reviews = $db->query(
    "SELECT c.id, c.title, c.description, c.target_amount, c.start_date, c.end_date,
            u.name AS creator_name, p.target_audience, p.timeline, p.milestones,
            p.marketing_plan, p.created_at AS submitted_at
     FROM campaign_ai_plans p
     JOIN campaigns c ON c.id = p.campaign_id
     JOIN users u ON u.id = p.created_by
     WHERE p.review_status = 'pending_review'
     ORDER BY p.updated_at ASC"
);
?>

<div class="page-header">
    <h1><i class="bi bi-clipboard-check me-2" style="color:#7c3aed;"></i>AI Campaign Reviews</h1>
    <p style="color:#64748b;font-size:.8rem;margin:2px 0 0;">Review campaign proposals before they are published.</p>
</div>

<?php showFlash(); ?>

<?php if (!$reviews || $reviews->num_rows === 0): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-body text-center py-5">
            <i class="bi bi-check-circle text-success fs-2"></i>
            <h2 class="h5 mt-3">No campaigns waiting for review</h2>
            <p class="text-muted mb-0">Submitted AI campaign proposals will appear here.</p>
        </div>
    </div>
<?php else: ?>
    <?php while ($review = $reviews->fetch_assoc()): ?>
        <article class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white d-flex flex-wrap justify-content-between gap-2">
                <div>
                    <h2 class="h5 mb-1"><?= htmlspecialchars($review['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h2>
                    <div class="small text-muted">Submitted by <?= htmlspecialchars($review['creator_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> · <?= htmlspecialchars($review['submitted_at'], ENT_QUOTES, 'UTF-8') ?></div>
                </div>
                <span class="badge text-bg-warning align-self-start">Pending review</span>
            </div>
            <div class="card-body">
                <div class="row g-3 mb-3">
                    <div class="col-md-4"><strong>Target:</strong> <?= number_format((float) $review['target_amount'], 0) ?> VND</div>
                    <div class="col-md-4"><strong>Start:</strong> <?= htmlspecialchars($review['start_date'], ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="col-md-4"><strong>End:</strong> <?= htmlspecialchars($review['end_date'], ENT_QUOTES, 'UTF-8') ?></div>
                </div>
                <?php
                $reviewSections = [
                    'Description' => $review['description'],
                    'Target audience' => $review['target_audience'],
                    'Timeline' => $review['timeline'],
                    'Milestones' => $review['milestones'],
                    'Marketing and communications plan' => $review['marketing_plan'],
                ];
                foreach ($reviewSections as $heading => $content):
                ?>
                    <section class="mb-3">
                        <h3 class="h6"><?= htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') ?></h3>
                        <div class="text-break"><?= nl2br(htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></div>
                    </section>
                <?php endforeach; ?>
                <div class="alert alert-info py-2">Approval publishes this campaign by setting its status to active. Verify all AI-generated claims before approving.</div>
                <form method="post" class="border-top pt-3">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="campaign_id" value="<?= (int) $review['id'] ?>">
                    <label class="form-label" for="review_note_<?= (int) $review['id'] ?>">Review note <span class="text-muted">(required when requesting changes)</span></label>
                    <textarea class="form-control mb-3" id="review_note_<?= (int) $review['id'] ?>" name="review_note" rows="2" maxlength="2000"></textarea>
                    <div class="d-flex flex-wrap gap-2">
                        <button class="btn btn-success" type="submit" name="action" value="approve">
                            <i class="bi bi-check-lg me-1"></i>Approve and publish
                        </button>
                        <button class="btn btn-outline-danger" type="submit" name="action" value="request_changes">
                            <i class="bi bi-arrow-return-left me-1"></i>Request changes
                        </button>
                        <a class="btn btn-outline-secondary" href="<?= SITE_URL ?>/manager/campaign_detail.php?id=<?= (int) $review['id'] ?>">View campaign</a>
                    </div>
                </form>
            </div>
        </article>
    <?php endwhile; ?>
<?php endif; ?>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
