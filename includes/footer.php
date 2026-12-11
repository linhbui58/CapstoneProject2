    </main><!-- end .page-content -->

    <!-- ── Footer ── -->
    <footer style="
        background:white;
        border-top:1px solid #e2e8f0;
        padding:16px 22px;
        display:flex;
        align-items:center;
        justify-content:space-between;
        flex-wrap:wrap;
        gap:10px;
        margin-top:auto;
    ">
        <!-- Left: brand -->
        <div style="display:flex;align-items:center;gap:9px;">
            <img src="<?= SITE_URL ?>/assets/images/vcf-logo.png" alt="VinaCapital Foundation" style="display:block;width:190px;max-width:100%;height:auto;">
        </div>

        <!-- Center: links -->
        <div style="display:flex;align-items:center;gap:16px;">
            <a href="<?= SITE_URL ?>" style="font-size:.72rem;color:#64748b;transition:color .14s;" onmouseover="this.style.color='#1447c0'" onmouseout="this.style.color='#64748b'">
                <i class="bi bi-house me-1"></i>Home
            </a>
            <a href="<?= SITE_URL ?>/auth/logout.php" style="font-size:.72rem;color:#64748b;transition:color .14s;" onmouseover="this.style.color='#ef4444'" onmouseout="this.style.color='#64748b'">
                <i class="bi bi-box-arrow-left me-1"></i>Sign Out
            </a>
        </div>

        <!-- Right: copyright -->
        <div style="font-size:.7rem;color:#cbd5e1;">
            © 2026 VinaCapital Foundation &nbsp;·&nbsp; Capstone Project II &nbsp;·&nbsp; INS3282
        </div>
    </footer>

</div><!-- end .main-content -->
</div><!-- end .wrapper -->

<style>
#vcf-chat-root { position:fixed; right:22px; bottom:22px; z-index:1050; font-family:inherit; }
#vcf-chat-toggle { width:58px; height:58px; border:0; border-radius:50%; color:#fff; background:#1447c0; box-shadow:0 6px 24px rgba(20,71,192,.35); font-size:1.45rem; cursor:pointer; }
#vcf-chat-panel { width:min(370px, calc(100vw - 28px)); height:min(540px, calc(100vh - 105px)); min-height:340px; display:flex; flex-direction:column; overflow:hidden; background:#fff; border:1px solid #dbe3ef; border-radius:16px; box-shadow:0 16px 48px rgba(15,23,42,.22); }
#vcf-chat-panel[hidden], #vcf-chat-toggle[hidden] { display:none; }
.vcf-chat-head { display:flex; align-items:center; justify-content:space-between; padding:14px 16px; color:#fff; background:#1447c0; }
.vcf-chat-title { font-weight:700; font-size:.95rem; }
.vcf-chat-subtitle { margin-top:3px; font-size:.7rem; color:rgba(255,255,255,.82); }
.vcf-chat-close { border:0; background:transparent; color:#fff; font-size:1.35rem; line-height:1; cursor:pointer; }
#vcf-chat-messages { flex:1; overflow:auto; padding:14px; background:#f8fafc; }
.vcf-chat-message { max-width:90%; margin:0 0 10px; padding:9px 12px; border-radius:13px; font-size:.82rem; line-height:1.5; white-space:pre-wrap; overflow-wrap:anywhere; }
.vcf-chat-message.assistant { color:#1e293b; background:#fff; border:1px solid #e2e8f0; border-top-left-radius:4px; }
.vcf-chat-message.user { margin-left:auto; color:#fff; background:#1447c0; border-top-right-radius:4px; }
.vcf-chat-suggestions { display:flex; flex-wrap:wrap; gap:6px; padding:0 12px 10px; background:#f8fafc; }
.vcf-chat-suggestions button { padding:6px 9px; color:#1447c0; background:#fff; border:1px solid #bfdbfe; border-radius:14px; font-size:.68rem; cursor:pointer; }
.vcf-chat-form { display:flex; gap:8px; padding:10px 12px; border-top:1px solid #e2e8f0; }
#vcf-chat-input { min-width:0; flex:1; padding:9px 11px; border:1px solid #cbd5e1; border-radius:10px; font:inherit; font-size:.82rem; outline-color:#1447c0; }
#vcf-chat-send { width:40px; border:0; border-radius:10px; color:#fff; background:#1447c0; cursor:pointer; }
#vcf-chat-send:disabled { opacity:.55; cursor:wait; }
@media (max-width:480px) { #vcf-chat-root { right:12px; bottom:12px; } #vcf-chat-panel { width:calc(100vw - 24px); height:min(70vh, 540px); } }
@media print { #vcf-chat-root { display:none!important; } }
</style>
<div id="vcf-chat-root">
    <button id="vcf-chat-toggle" type="button" aria-label="Open chat assistant" aria-expanded="false"><i class="bi bi-chat-dots-fill"></i></button>
    <section id="vcf-chat-panel" aria-label="Public chat assistant" hidden>
        <div class="vcf-chat-head">
            <div><div class="vcf-chat-title">VCF Assistant</div><div class="vcf-chat-subtitle">Public campaign information</div></div>
            <button class="vcf-chat-close" type="button" aria-label="Close chat">&times;</button>
        </div>
        <div id="vcf-chat-messages" role="log" aria-live="polite"></div>
        <div class="vcf-chat-suggestions">
            <button type="button" data-chat-prompt="List active campaigns">Active campaigns</button>
            <button type="button" data-chat-prompt="How much has been raised?">Donation totals</button>
            <button type="button" data-chat-prompt="Show completed campaigns">Completed campaigns</button>
        </div>
        <form class="vcf-chat-form">
            <input id="vcf-chat-input" type="text" maxlength="1000" placeholder="Ask about campaigns and verified donations" autocomplete="off" required>
            <button id="vcf-chat-send" type="submit" aria-label="Send message"><i class="bi bi-send-fill"></i></button>
        </form>
    </section>
</div>
<?php
if (empty($_SESSION['public_chat_csrf'])) {
    $_SESSION['public_chat_csrf'] = bin2hex(random_bytes(32));
}
$chatCsrfToken = $_SESSION['public_chat_csrf'];
?>
<script>
(function () {
    const root = document.getElementById('vcf-chat-root');
    if (!root) return;
    const panel = root.querySelector('#vcf-chat-panel');
    const toggle = root.querySelector('#vcf-chat-toggle');
    const close = root.querySelector('.vcf-chat-close');
    const messages = root.querySelector('#vcf-chat-messages');
    const form = root.querySelector('.vcf-chat-form');
    const input = root.querySelector('#vcf-chat-input');
    const send = root.querySelector('#vcf-chat-send');
    const storageKey = 'vcf-public-chat-history-v2';
    const csrfToken = <?= json_encode($chatCsrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const history = [];

    function saveHistory() {
        try { sessionStorage.setItem(storageKey, JSON.stringify(history.slice(-12))); } catch (error) {}
    }
    function renderAssistantText(element, text) {
        const boldPattern = /\*\*([^*\n]+)\*\*/g;
        let lastIndex = 0;
        let match;
        while ((match = boldPattern.exec(text)) !== null) {
            element.appendChild(document.createTextNode(text.slice(lastIndex, match.index)));
            const strong = document.createElement('strong');
            strong.textContent = match[1];
            element.appendChild(strong);
            lastIndex = boldPattern.lastIndex;
        }
        element.appendChild(document.createTextNode(text.slice(lastIndex)));
    }
    function addMessage(role, text, persist) {
        const bubble = document.createElement('div');
        bubble.className = 'vcf-chat-message ' + role;
        if (role === 'assistant') {
            renderAssistantText(bubble, text);
        } else {
            bubble.textContent = text;
        }
        messages.appendChild(bubble);
        messages.scrollTop = messages.scrollHeight;
        history.push({ role: role, text: text });
        if (persist !== false) saveHistory();
    }
    try {
        const stored = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
        if (Array.isArray(stored)) {
            stored.slice(-12).forEach(function (item) {
                if (item && ['assistant', 'user'].includes(item.role) && typeof item.text === 'string') {
                    addMessage(item.role, item.text, false);
                }
            });
        }
    } catch (error) {}
    if (history.length === 0) {
        addMessage('assistant', 'Hello! I can help with public campaign details, verified donation totals, and the donation and verification process.');
    }
    function setOpen(open) {
        panel.hidden = !open;
        toggle.hidden = open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) input.focus();
    }
    toggle.addEventListener('click', function () { setOpen(true); });
    close.addEventListener('click', function () { setOpen(false); toggle.focus(); });
    async function submitMessage(text) {
        const question = text.trim();
        if (!question || send.disabled) return;
        addMessage('user', question);
        input.value = '';
        send.disabled = true;
        const waiting = document.createElement('div');
        waiting.className = 'vcf-chat-message assistant';
        waiting.textContent = 'Thinking…';
        messages.appendChild(waiting);
        messages.scrollTop = messages.scrollHeight;
        try {
            const response = await fetch('<?= htmlspecialchars(SITE_URL . '/index.php?chat_assistant=1', ENT_QUOTES, 'UTF-8') ?>', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ message: question, csrf_token: csrfToken })
            });
            let result;
            try {
                result = await response.json();
            } catch (error) {
                waiting.remove();
                addMessage('assistant', 'The assistant returned an unexpected response (HTTP ' + response.status + '). Please try again later.');
                return;
            }
            waiting.remove();
            addMessage('assistant', result.answer || result.error || 'The assistant could not answer that request. Please try again.');
        } catch (error) {
            waiting.remove();
            addMessage('assistant', 'Could not connect to the assistant service. Check your connection and try again.');
        } finally {
            send.disabled = false;
            input.focus();
        }
    }
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        submitMessage(input.value);
    });
    root.querySelectorAll('[data-chat-prompt]').forEach(function (button) {
        button.addEventListener('click', function () { submitMessage(button.dataset.chatPrompt); });
    });
})();
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= SITE_URL ?>/assets/js/main.js"></script>
</body>
</html>
<?php ob_end_flush(); ?>
