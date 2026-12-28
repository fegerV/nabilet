<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Вход для подключения — NABILET</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px;
               font: 15px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
               color: #0f172a; background: #f1f5f9; }
        .card { width: 100%; max-width: 440px; background: #fff; border-radius: 16px; padding: 28px;
                box-shadow: 0 12px 40px rgba(15,23,42,.08); border: 1px solid #e2e8f0; }
        h1 { font-size: 20px; margin: 0 0 6px; }
        p { color: #64748b; margin: 0 0 20px; font-size: 14px; }
        label { display: block; font-size: 13px; font-weight: 600; margin: 14px 0 6px; }
        input { width: 100%; padding: 11px 12px; border: 1px solid #cbd5e1; border-radius: 10px; font: inherit; }
        button { width: 100%; margin-top: 22px; padding: 12px; border: 0; border-radius: 10px;
                 background: #4f46e5; color: #fff; font: 600 15px inherit; cursor: pointer; }
        button:disabled { opacity: .65; cursor: default; }
        .err { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; border-radius: 10px;
               padding: 10px 12px; margin-bottom: 16px; font-size: 13px; }
        .err[hidden] { display: none; }
        .hint { margin-top: 16px; font-size: 12px; color: #94a3b8; }
    </style>
</head>
<body>
<div class="card">
    <h1>Подключение «{{ $client->name }}»</h1>
    <p>Войдите под учётной записью администратора, чтобы продолжить. Пароль проверяется той же системой входа, что и админка.</p>

    <div class="err" id="oauth-error" role="alert" @if (! session('oauth_error')) hidden @endif>{{ session('oauth_error') }}</div>

    <form method="POST" action="/oauth/authorize/login" class="oauth-login" data-busy-label="Входим…">
        @csrf
        <input type="hidden" name="nonce" value="{{ e($nonce) }}">
        <label for="email">E-mail</label>
        <input id="email" name="email" type="email" required autocomplete="username" autofocus>
        <label for="password">Пароль</label>
        <input id="password" name="password" type="password" required autocomplete="current-password">
        <button type="submit">Войти и продолжить</button>
    </form>

    <p class="hint">Страница выпускает только одноразовый код доступа — она не открывает админку и не сохраняет ваш пароль.</p>
</div>
<script>
(function () {
    var form = document.querySelector('form.oauth-login');
    if (!form) { return; }
    var btn = form.querySelector('button[type="submit"]');
    var err = document.getElementById('oauth-error');
    var timer = null;

    function showError(message) {
        if (!err) { return; }
        err.textContent = message;
        err.hidden = false;
    }

    function reset() {
        if (timer !== null) { window.clearTimeout(timer); timer = null; }
        delete form.dataset.submitting;
        if (btn) {
            btn.disabled = false;
            if (btn.dataset.label) { btn.textContent = btn.dataset.label; }
        }
    }

    form.addEventListener('submit', function (event) {
        if (form.dataset.submitting === '1') { event.preventDefault(); return; }
        form.dataset.submitting = '1';
        if (err) { err.hidden = true; }
        if (btn) {
            btn.dataset.label = btn.dataset.label || btn.textContent;
            btn.disabled = true;
            btn.textContent = form.dataset.busyLabel || 'Отправляем…';
        }
        // Если переход не завершился (сеть, блокировка перехода браузером,
        // ошибка сервера), кнопка не должна оставаться в «Входим…» навсегда.
        timer = window.setTimeout(function () {
            if (document.visibilityState !== 'visible') { return; }
            reset();
            showError('Не удалось перейти к следующему шагу. Проверьте подключение к интернету и повторите вход. Если ошибка повторяется, откройте подключение заново из ChatGPT.');
        }, 15000);
    });

    window.addEventListener('pageshow', reset);
})();
</script>
</body>
</html>
