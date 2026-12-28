<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Подтверждение доступа — NABILET</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px;
               font: 15px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
               color: #0f172a; background: #f1f5f9; }
        .card { width: 100%; max-width: 520px; background: #fff; border-radius: 16px; padding: 28px;
                box-shadow: 0 12px 40px rgba(15,23,42,.08); border: 1px solid #e2e8f0; }
        h1 { font-size: 20px; margin: 0 0 6px; }
        .sub { color: #64748b; margin: 0 0 18px; font-size: 14px; }
        .perms { border: 1px solid #e2e8f0; border-radius: 12px; overflow: hidden; margin-bottom: 20px; }
        .perm { padding: 12px 14px; border-bottom: 1px solid #f1f5f9; font-size: 14px; }
        .perm:last-child { border-bottom: 0; }
        .perm::before { content: '✓'; color: #059669; font-weight: 700; margin-right: 10px; }
        code { display: block; font-size: 11px; color: #64748b; word-break: break-all;
               background: #f8fafc; padding: 10px; border-radius: 8px; }
        .row { display: flex; gap: 10px; }
        button { flex: 1; padding: 12px; border-radius: 10px; font: 600 15px inherit; cursor: pointer; }
        .primary { border: 0; background: #4f46e5; color: #fff; }
        .ghost { border: 1px solid #cbd5e1; background: #fff; color: #334155; }
        .note { font-size: 12px; color: #94a3b8; margin-top: 16px; }
        .err { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; border-radius: 10px;
               padding: 10px 12px; margin-bottom: 16px; font-size: 13px; }
        .err[hidden] { display: none; }
    </style>
</head>
<body>
<div class="card">
    <h1>Разрешить «{{ $client->name }}»?</h1>
    <p class="sub">Приложение запрашивает доступ к вашим данным NABILET.</p>

    <div class="perms">
        @foreach ($scopes as $label)
            <div class="perm">{{ $label }}</div>
        @endforeach
    </div>

    <code>{{ $resource }}</code>

    <div class="err" id="oauth-error" role="alert" hidden></div>

    <div class="row">
        <form method="POST" action="/oauth/authorize" class="oauth-consent" data-busy-label="Отправляем…">
            @csrf
            <input type="hidden" name="nonce" value="{{ e($nonce) }}">
            <input type="hidden" name="decision" value="approve">
            <button class="primary" type="submit">Разрешить</button>
        </form>
        <form method="POST" action="/oauth/authorize" class="oauth-consent" data-busy-label="Отправляем…">
            @csrf
            <input type="hidden" name="nonce" value="{{ e($nonce) }}">
            <input type="hidden" name="decision" value="deny">
            <button class="ghost" type="submit">Отклонить</button>
        </form>
    </div>

    <p class="note">Можно отозвать доступ в любой момент в админке: «ИИ-агент» → OAuth.</p>
</div>
<script>
(function () {
    var forms = Array.prototype.slice.call(document.querySelectorAll('form.oauth-consent'));
    var err = document.getElementById('oauth-error');
    var timer = null;
    function showError(message) {
        if (!err) { return; }
        err.textContent = message;
        err.hidden = false;
    }
    function reset() {
        if (timer !== null) { window.clearTimeout(timer); timer = null; }
        forms.forEach(function (form) {
            delete form.dataset.submitting;
            var btn = form.querySelector('button[type="submit"]');
            if (btn) { btn.disabled = false; btn.textContent = btn.dataset.label || btn.textContent; }
        });
    }
    function lock(form) {
        if (err) { err.hidden = true; }
        forms.forEach(function (other) {
            other.dataset.submitting = '1';
            var btn = other.querySelector('button[type="submit"]');
            if (btn) {
                btn.dataset.label = btn.textContent;
                btn.disabled = true;
                if (other === form) { btn.textContent = form.dataset.busyLabel || 'Отправляем…'; }
            }
        });
    }
    forms.forEach(function (form) {
        form.addEventListener('submit', function (event) {
            // Защита от двойного клика и повторной отправки: второй POST
            // с тем же nonce не нужен, код всё равно выдаётся один раз.
            if (forms.some(function (f) { return f.dataset.submitting === '1'; })) {
                event.preventDefault();
                return;
            }
            lock(form);
            timer = window.setTimeout(function () {
                if (document.visibilityState !== 'visible') { return; }
                reset();
                showError('Не удалось завершить подключение. Проверьте подключение к интернету и попробуйте снова или запустите подключение заново из ChatGPT.');
            }, 15000);
        });
    });
    window.addEventListener('pageshow', reset);
})();
</script>
</body>
</html>
