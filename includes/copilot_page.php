<?php

require_once dirname(__DIR__) . '/includes/copilot.php';

$db = getApplicationDB();
$uid = (int) $user['id'];
$role = (string) $user['role'];
$baseUrl = SITE_URL . '/' . ($role === 'finance_staff' ? 'finance_staff' : 'manager') . '/campaign_copilot.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$question = '';
$answer = '';
$sources = [];
$error = '';
$answerMode = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!is_string($csrfToken) || !hash_equals($_SESSION['csrf_token'], $csrfToken)) {
        $error = 'Invalid security token. Refresh the page and try again.';
    } else {
        $question = mb_substr(trim((string) ($_POST['question'] ?? '')), 0, 500, 'UTF-8');
        if ($question === '') {
            $error = 'Enter a question about the system data.';
        } else {
            try {
                $result = answerCopilotQuestion($db, $role, $question);
                $answer = (string) ($result['answer'] ?? '');
                $sources = is_array($result['sources'] ?? null) ? $result['sources'] : [];

                if (($result['ai_eligible'] ?? true) === false) {
                    $answerMode = 'Permission-protected database result';
                } else {
                    $facts = $sources !== []
                        ? ['database_answer' => $answer, 'sources' => $sources]
                        : getCopilotOverviewContext($db);
                    if ($sources === []) {
                        $sources = [
                            ['label' => 'Verified donation and campaign aggregates', 'table' => 'donations + campaigns', 'count' => null],
                            ['label' => 'Pending verification totals', 'table' => 'transactions', 'count' => null],
                            ['label' => 'Fund allocation and disbursement totals', 'table' => 'fund_allocations + disbursement_requests', 'count' => null],
                        ];
                    }
                    try {
                        $answer = generateCopilotAnswerWithGemini($question, $facts);
                        $answerMode = 'Gemini · grounded in live database data';
                    } catch (Throwable $e) {
                        error_log('Gemini Copilot response failed: ' . $e->getMessage());
                        $error = 'Gemini could not answer: ' . $e->getMessage()
                            . ' Showing the database result where available.';
                        $answerMode = $result['sources'] !== [] ? 'Database result (AI unavailable)' : 'Data context (AI unavailable)';
                        if ($result['sources'] === []) {
                            $answer = 'Gemini is unavailable, so no generated answer could be produced. The listed database sources are available for this question.';
                        }
                    }
                }
            } catch (Throwable $e) {
                error_log('Copilot query failed: ' . $e->getMessage());
                $error = 'The live-data query could not be completed. Please try again.';
            }
        }
    }
}
?>

<style>
.copilot-shell { max-width:980px; }
.copilot-heading { display:flex;align-items:flex-end;justify-content:space-between;gap:16px;margin-bottom:18px; }
.copilot-heading h1 { margin:0;font-size:1.25rem;font-weight:750;color:#172b45; }
.copilot-heading p { margin:5px 0 0;color:#718096;font-size:.79rem; }
.copilot-card { border:1px solid #dde7ef;border-radius:14px;background:#fff;box-shadow:0 5px 18px rgba(23,43,69,.04); }
.copilot-form { padding:18px;border-bottom:1px solid #edf2f6; }
.copilot-suggestions { display:flex;flex-wrap:wrap;gap:7px;padding:13px 18px;border-bottom:1px solid #edf2f6;background:#f8fafc; }
.copilot-suggestion { border:1px solid #dbe6ee;border-radius:18px;background:#fff;color:#55718a;padding:6px 10px;font-size:.72rem;cursor:pointer; }
.copilot-answer { min-height:170px;padding:20px; }
.copilot-answer-label { color:#5b7187;font-size:.68rem;font-weight:750;text-transform:uppercase;letter-spacing:.08em; }
.copilot-answer-text { margin-top:8px;color:#2b3f54;font-size:.86rem;line-height:1.75;white-space:pre-line; }
.copilot-sources { margin-top:16px;padding-top:13px;border-top:1px solid #edf2f6; }
.copilot-source { display:inline-flex;align-items:center;gap:6px;margin:4px 6px 0 0;padding:5px 8px;border-radius:7px;background:#eff6fb;color:#4d6d86;font-size:.68rem; }
@media (max-width:575.98px) {
    .copilot-heading { align-items:flex-start; }
    .copilot-form,.copilot-answer { padding:14px; }
}
</style>

<div class="copilot-shell">
    <div class="copilot-heading">
        <div>
            <h1><i class="bi bi-stars me-2 text-primary"></i>VCF Campaign &amp; Transparency Copilot</h1>
            <p>Answers use fixed read-only queries against the live MySQL database.</p>
        </div>
    </div>

    <div class="alert alert-info py-2 small">
        <strong>Data source notice:</strong> This Copilot reports actual database records. It does not generate or execute SQL and does not predict outcomes unless the answer explicitly uses a supported forecast module.
    </div>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger py-2 small"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="copilot-card">
        <form method="POST" class="copilot-form" id="copilotForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
            <label for="copilot_question" class="form-label small fw-semibold">Ask a natural-language question</label>
            <div class="d-flex gap-2">
                <input id="copilot_question" name="question" class="form-control" maxlength="500"
                       value="<?= htmlspecialchars($question, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                       placeholder="Example: How much money was donated this month?" autocomplete="off">
                <button type="submit" class="btn btn-primary text-nowrap" id="copilotSubmit">
                    <i class="bi bi-send-fill me-1"></i>Ask
                </button>
            </div>
        </form>

        <div class="copilot-suggestions">
            <?php foreach ([
                'How much money was donated this month?',
                'Which campaign raised the most money?',
                'Which campaigns are underperforming?',
                'How many donations are awaiting verification?',
                'What is the average donation value?',
                'How much money was allocated and disbursed?',
                'Compare campaigns',
            ] as $suggestion): ?>
                <button type="button" class="copilot-suggestion" data-question="<?= htmlspecialchars($suggestion, ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($suggestion, ENT_QUOTES, 'UTF-8') ?>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="copilot-answer" aria-live="polite">
            <?php if ($answer !== ''): ?>
                <div class="copilot-answer-label"><i class="bi bi-stars me-1"></i><?= htmlspecialchars($answerMode !== '' ? $answerMode : 'Copilot answer', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                <div class="copilot-answer-text"><?= nl2br(htmlspecialchars($answer, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></div>
                <?php if ($sources !== []): ?>
                    <div class="copilot-sources">
                        <div class="copilot-answer-label mb-1">Supporting data sources</div>
                        <?php foreach ($sources as $source): ?>
                            <span class="copilot-source">
                                <i class="bi bi-table"></i>
                                <?= htmlspecialchars((string) $source['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                                <code><?= htmlspecialchars((string) $source['table'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></code>
                            </span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <div class="copilot-answer-label"><i class="bi bi-chat-square-text me-1"></i>Answer</div>
                <div class="text-muted small mt-2">Ask a question or select one of the examples above.</div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.querySelectorAll('.copilot-suggestion').forEach(function (button) {
    button.addEventListener('click', function () {
        document.getElementById('copilot_question').value = button.dataset.question;
        document.getElementById('copilotForm').submit();
    });
});
document.getElementById('copilotForm')?.addEventListener('submit', function () {
    var button = document.getElementById('copilotSubmit');
    if (button) {
        button.disabled = true;
        button.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Checking';
    }
});
</script>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
