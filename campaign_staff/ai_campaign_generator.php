<?php
$pageTitle = 'AI Campaign Generator';
$activePage = 'ai_campaign_generator';
require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/gemini_campaign.php';
requireRole('campaign_staff');

$db = getApplicationDB();
$userId = (int) $user['id'];
$campaignId = (int) ($_POST['campaign_id'] ?? $_GET['campaign_id'] ?? 0);
$error = '';
$idea = '';
$draft = [
    'title' => '',
    'description' => '',
    'target_amount_vnd' => '',
    'target_audience' => '',
    'start_date' => '',
    'end_date' => '',
    'timeline' => '',
    'milestones' => '',
    'marketing_plan' => '',
];
$existingReviewStatus = null;
$existingReviewNote = null;

if ($campaignId > 0) {
    $existing = $db->prepare(
        'SELECT c.title, c.description, c.target_amount, c.start_date, c.end_date,
                p.target_audience, p.timeline, p.milestones, p.marketing_plan, p.review_status, p.review_note
         FROM campaigns c
         JOIN campaign_ai_plans p ON p.campaign_id = c.id
         WHERE c.id = ? AND c.created_by = ?
         LIMIT 1'
    );
    if (!$existing) {
        throw new RuntimeException('Unable to prepare the campaign draft lookup: ' . $db->error);
    }
    if (!$existing->bind_param('ii', $campaignId, $userId) || !$existing->execute()) {
        throw new RuntimeException('Unable to load the campaign draft: ' . $existing->error);
    }
    $existing->bind_result(
        $draft['title'],
        $draft['description'],
        $draft['target_amount_vnd'],
        $draft['start_date'],
        $draft['end_date'],
        $draft['target_audience'],
        $draft['timeline'],
        $draft['milestones'],
        $draft['marketing_plan'],
        $existingReviewStatus,
        $existingReviewNote
    );
    if (!$existing->fetch()) {
        $existing->close();
        setFlash('danger', 'AI campaign draft not found or you do not have permission to edit it.');
        redirect(SITE_URL . '/campaign_staff/ai_campaign_generator.php');
    }
    $existing->close();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!is_string($csrfToken) || !hash_equals($_SESSION['csrf_token'], $csrfToken)) {
        $error = 'Invalid security token. Refresh the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';
        $ideaValue = $_POST['idea'] ?? '';
        $idea = is_string($ideaValue) ? trim($ideaValue) : '';

        if ($action === 'generate') {
            if ($idea === '' || mb_strlen($idea, 'UTF-8') > 2500) {
                $error = 'Enter a campaign idea of up to 2,500 characters.';
            } else {
                try {
                    $draft = generateCampaignPlanWithGemini($idea);
                } catch (RuntimeException $exception) {
                    $error = $exception->getMessage();
                }
            }
        } elseif (in_array($action, ['save_draft', 'submit_review'], true)) {
            foreach ($draft as $field => $default) {
                $value = $_POST[$field] ?? '';
                $draft[$field] = is_string($value) ? trim($value) : '';
            }
            try {
                $draft = validateCampaignDraft($draft);
            } catch (mysqli_sql_exception | RuntimeException $exception) {
                $error = $exception->getMessage();
            }

            if ($error === '') {
                $reviewStatus = $action === 'submit_review' ? 'pending_review' : 'draft';
                $transactionStarted = false;
                try {
                    if (!$db->begin_transaction()) {
                        throw new RuntimeException('Unable to start saving the campaign draft.');
                    }
                    $transactionStarted = true;

                    if ($campaignId > 0) {
                        $lock = $db->prepare(
                            'SELECT c.id
                             FROM campaigns c
                             JOIN campaign_ai_plans p ON p.campaign_id = c.id
                             WHERE c.id = ? AND c.created_by = ? AND p.created_by = ?
                             FOR UPDATE'
                        );
                        if (!$lock || !$lock->bind_param('iii', $campaignId, $userId, $userId) || !$lock->execute()) {
                            throw new RuntimeException('Unable to lock the campaign draft.');
                        }
                        $lock->bind_result($lockedCampaignId);
                        $found = $lock->fetch();
                        $lock->close();
                        if (!$found) {
                            throw new RuntimeException('This campaign draft no longer exists or cannot be edited.');
                        }

                        $campaignUpdate = $db->prepare(
                            "UPDATE campaigns
                             SET title = ?, description = ?, target_amount = ?, start_date = ?, end_date = ?, status = 'draft'
                             WHERE id = ? AND created_by = ?"
                        );
                        if (!$campaignUpdate || !$campaignUpdate->bind_param(
                            'ssdssii',
                            $draft['title'],
                            $draft['description'],
                            $draft['target_amount_vnd'],
                            $draft['start_date'],
                            $draft['end_date'],
                            $campaignId,
                            $userId
                        ) || !$campaignUpdate->execute()) {
                            throw new RuntimeException('Unable to update the campaign draft.');
                        }
                        $campaignUpdate->close();

                        $planUpdate = $db->prepare(
                            'UPDATE campaign_ai_plans
                             SET target_audience = ?, timeline = ?, milestones = ?, marketing_plan = ?,
                                 review_status = ?, reviewed_by = NULL, reviewed_at = NULL, review_note = NULL
                             WHERE campaign_id = ? AND created_by = ?'
                        );
                        if (!$planUpdate || !$planUpdate->bind_param(
                            'sssssii',
                            $draft['target_audience'],
                            $draft['timeline'],
                            $draft['milestones'],
                            $draft['marketing_plan'],
                            $reviewStatus,
                            $campaignId,
                            $userId
                        ) || !$planUpdate->execute()) {
                            throw new RuntimeException('Unable to update the campaign plan.');
                        }
                        $planUpdate->close();
                    } else {
                        $campaignInsert = $db->prepare(
                            "INSERT INTO campaigns
                                (title, description, target_amount, start_date, end_date, status, created_by)
                             VALUES (?, ?, ?, ?, ?, 'draft', ?)"
                        );
                        if (!$campaignInsert || !$campaignInsert->bind_param(
                            'ssdssi',
                            $draft['title'],
                            $draft['description'],
                            $draft['target_amount_vnd'],
                            $draft['start_date'],
                            $draft['end_date'],
                            $userId
                        ) || !$campaignInsert->execute()) {
                            throw new RuntimeException('Unable to save the campaign draft.');
                        }
                        $campaignId = (int) $db->insert_id;
                        $campaignInsert->close();

                        $planInsert = $db->prepare(
                            'INSERT INTO campaign_ai_plans
                                (campaign_id, target_audience, timeline, milestones, marketing_plan, review_status, created_by)
                             VALUES (?, ?, ?, ?, ?, ?, ?)'
                        );
                        if (!$planInsert || !$planInsert->bind_param(
                            'isssssi',
                            $campaignId,
                            $draft['target_audience'],
                            $draft['timeline'],
                            $draft['milestones'],
                            $draft['marketing_plan'],
                            $reviewStatus,
                            $userId
                        ) || !$planInsert->execute()) {
                            throw new RuntimeException('Unable to save the campaign plan.');
                        }
                        $planInsert->close();
                    }

                    if (!$db->commit()) {
                        throw new RuntimeException('Unable to complete saving the campaign draft.');
                    }
                    $transactionStarted = false;

                    setFlash(
                        'success',
                        $reviewStatus === 'pending_review'
                            ? 'Campaign submitted to a manager for review.'
                            : 'Campaign draft saved. It will not be published until a manager approves it.'
                    );
                    redirect(SITE_URL . '/campaign_staff/ai_campaign_generator.php?campaign_id=' . $campaignId);
                } catch (mysqli_sql_exception | RuntimeException $exception) {
                    if ($transactionStarted) {
                        $db->rollback();
                    }
                    error_log('AI campaign draft save failed: ' . $exception->getMessage());
                    $error = 'Unable to save the campaign draft. Check that the migration is installed and review the PHP error log.';
                }
            }
        } else {
            $error = 'Invalid campaign action.';
        }
    }
}

$myPlans = $db->prepare(
    'SELECT c.id, c.title, c.updated_at, p.review_status
     FROM campaigns c
     JOIN campaign_ai_plans p ON p.campaign_id = c.id
     WHERE c.created_by = ?
     ORDER BY c.updated_at DESC
     LIMIT 10'
);
if (!$myPlans || !$myPlans->bind_param('i', $userId) || !$myPlans->execute()) {
    throw new RuntimeException('Unable to load your campaign drafts: ' . ($myPlans ? $myPlans->error : $db->error));
}
$myPlans->bind_result($planId, $planTitle, $planUpdatedAt, $planReviewStatus);
$draftList = [];
while ($myPlans->fetch()) {
    $draftList[] = [
        'id' => $planId,
        'title' => $planTitle,
        'updated_at' => $planUpdatedAt,
        'review_status' => $planReviewStatus,
    ];
}
$myPlans->close();
$geminiStatus = getGeminiConfig(false);
?>

<div class="page-header d-flex justify-content-between align-items-center">
    <div>
        <h1><i class="bi bi-stars me-2" style="color:#7c3aed;"></i>AI Campaign Generator</h1>
        <p style="color:#64748b;font-size:.8rem;margin:2px 0 0;">Generate an editable campaign proposal. AI content is a draft and must be reviewed.</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= SITE_URL ?>/campaign_staff/campaigns.php">
        <i class="bi bi-arrow-left me-1"></i>Campaigns
    </a>
</div>

<?php showFlash(); ?>
<?php if (!$geminiStatus['configured']): ?>
    <div class="alert alert-warning" role="alert">
        <strong>Gemini API key is not configured yet.</strong> Set <code>GEMINI_API_KEY</code> in your Apache/PHP environment or create an untracked <code>config/gemini.php</code> from <code>config/gemini.example.php</code> to enable AI generation. You can still edit and save campaign drafts manually below.
    </div>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
<?php endif; ?>

<div class="alert alert-info">
    AI suggestions may contain assumptions. Verify all claims and edit the proposal before submitting it.
    No donor or financial records are sent to Gemini.
</div>

<form method="post" id="aiGenerateForm" class="card border-0 shadow-sm mb-4">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="campaign_id" value="<?= $campaignId ?>">
    <input type="hidden" name="action" value="generate">
    <div class="card-body">
        <label class="form-label fw-semibold" for="idea">Campaign idea</label>
        <textarea class="form-control" id="idea" name="idea" rows="3" maxlength="2500"
                  placeholder="Describe the need, intended community, and the change you hope to support."
                  required><?= htmlspecialchars($idea, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
        <div class="form-text">Avoid entering donor details or other sensitive personal information.</div>
        <button class="btn btn-primary mt-3" id="aiGenerateBtn" type="submit" name="action" value="generate">
            <i class="bi bi-stars me-1"></i>Generate proposal
        </button>
    </div>
</form>

<form method="post" class="card border-0 shadow-sm mb-4">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="campaign_id" value="<?= $campaignId ?>">
    <input type="hidden" name="idea" value="<?= htmlspecialchars($idea, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
    <div class="card-header bg-white fw-semibold">Editable proposal</div>
    <div class="card-body">
        <div class="alert alert-warning py-2">
            This content was AI-generated. Review it for accuracy; generation does not verify facts or approve publication.
        </div>
        <div class="mb-3">
            <label class="form-label" for="title">Campaign title</label>
            <input class="form-control" id="title" name="title" maxlength="200" required
                   value="<?= htmlspecialchars((string) $draft['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
        </div>
        <div class="mb-3">
            <label class="form-label" for="description">Description</label>
            <textarea class="form-control" id="description" name="description" rows="5" maxlength="12000" required><?= htmlspecialchars((string) $draft['description'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
        </div>
        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <label class="form-label" for="target_amount_vnd">Suggested fundraising target (VND)</label>
                <input class="form-control" id="target_amount_vnd" name="target_amount_vnd" type="number"
                       min="1" max="9999999999999" step="1" required
                       value="<?= htmlspecialchars((string) $draft['target_amount_vnd'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="start_date">Suggested start date</label>
                <input class="form-control" id="start_date" name="start_date" type="date" required
                       value="<?= htmlspecialchars((string) $draft['start_date'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="end_date">Suggested end date</label>
                <input class="form-control" id="end_date" name="end_date" type="date" required
                       value="<?= htmlspecialchars((string) $draft['end_date'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
            </div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="target_audience">Target audience</label>
            <textarea class="form-control" id="target_audience" name="target_audience" rows="3" maxlength="5000" required><?= htmlspecialchars((string) $draft['target_audience'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
        </div>
        <div class="mb-3">
            <label class="form-label" for="timeline">Timeline</label>
            <textarea class="form-control" id="timeline" name="timeline" rows="3" maxlength="5000" required><?= htmlspecialchars((string) $draft['timeline'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
        </div>
        <div class="mb-3">
            <label class="form-label" for="milestones">Milestones <span class="text-muted">(one per line: date | milestone | description)</span></label>
            <textarea class="form-control" id="milestones" name="milestones" rows="5" maxlength="12000" required><?= htmlspecialchars((string) $draft['milestones'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
        </div>
        <div class="mb-3">
            <label class="form-label" for="marketing_plan">Marketing and communications plan <span class="text-muted">(one per line: channel | timing | action)</span></label>
            <textarea class="form-control" id="marketing_plan" name="marketing_plan" rows="5" maxlength="12000" required><?= htmlspecialchars((string) $draft['marketing_plan'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button class="btn btn-outline-primary" type="submit" name="action" value="save_draft">
                <i class="bi bi-save me-1"></i>Save draft
            </button>
            <button class="btn btn-success" type="submit" name="action" value="submit_review">
                <i class="bi bi-send me-1"></i>Submit for manager review
            </button>
        </div>
        <?php if ($existingReviewStatus !== null): ?>
            <p class="form-text mt-3 mb-0">Current review status: <strong><?= htmlspecialchars(str_replace('_', ' ', $existingReviewStatus), ENT_QUOTES, 'UTF-8') ?></strong>. Saving changes returns it to draft and requires a new review.</p>
            <?php if ($existingReviewStatus === 'changes_requested' && is_string($existingReviewNote) && $existingReviewNote !== ''): ?>
                <div class="alert alert-warning mt-3 mb-0"><strong>Manager feedback:</strong> <?= nl2br(htmlspecialchars($existingReviewNote, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</form>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white fw-semibold">Your AI campaign drafts</div>
    <div class="list-group list-group-flush">
        <?php if ($draftList === []): ?>
            <div class="list-group-item text-muted">No AI campaign drafts saved yet.</div>
        <?php else: ?>
            <?php foreach ($draftList as $savedDraft): ?>
                <a class="list-group-item list-group-item-action d-flex justify-content-between align-items-center"
                   href="<?= SITE_URL ?>/campaign_staff/ai_campaign_generator.php?campaign_id=<?= (int) $savedDraft['id'] ?>">
                    <span><?= htmlspecialchars($savedDraft['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                    <span class="badge text-bg-secondary"><?= htmlspecialchars(str_replace('_', ' ', $savedDraft['review_status']), ENT_QUOTES, 'UTF-8') ?></span>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<script>
document.getElementById('aiGenerateForm')?.addEventListener('submit', function () {
    const btn = document.getElementById('aiGenerateBtn');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Generating proposal...';
    }
});
</script>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
