<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ $title ?? 'Ошибка авторизации' }} — NABILET</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px;
               font: 15px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
               color: #0f172a; background: #f1f5f9; }
        .card { max-width: 480px; background: #fff; border: 1px solid #e2e8f0; border-radius: 12px;
                padding: 28px; box-shadow: 0 12px 40px rgba(15,23,42,.08); }
        h1 { font-size: 20px; margin: 0 0 10px; color: #b91c1c; }
        p { color: #475569; margin: 0; }
        .hint { margin-top: 12px; font-size: 13px; color: #64748b; }
        .meta { margin-top: 12px; font-size: 12px; color: #94a3b8; }
    </style>
</head>
<body>
<div class="card">
    <h1>{{ $title ?? 'Авторизация невозможна' }}</h1>
    <p>{{ $message }}</p>
    @if (! empty($hint))
        <p class="hint">{{ $hint }}</p>
    @endif
    <p class="meta">iss: <code>{{ $iss }}</code></p>
</div>
</body>
</html>
