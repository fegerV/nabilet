<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * Web routes: магазин (storefront) — собранная Vue-витрина из dist/.
 *
 * Корень отдаёт собранный SPA (dist/index.html); остальные экраны витрины —
 * на белом списке путей ниже (history-роутинг, createWebHistory).
 *
 * Ассеты витрины (dist/assets) отдаются из dist как статические файлы.
 */

Route::get('/', function () {
    return serve_storefront_shell();
});

/*
 * SPA-оболочка для history-роутинга.
 *
 * Витрина переехала с hash-истории на `createWebHistory()`: теперь каждый
 * экран SPA — настоящий URL, который браузер шлёт на сервер. Оболочка
 * (собранный `dist/index.html`) отдаётся на ЯВНОМ списке путей, зеркалящем
 * таблицу маршрутов SPA (`resources/js/router/index.ts`). Это сознательный
 * белый список, а не catch-all: `Route::fallback()` ниже продолжает
 * отвечать брендированной 404 на действительно неизвестные адреса, а
 * серверные SEO-страницы (`/event/…`, `/venue/…`, `/city/…`, `/page/…`,
 * `/category/…`, `/organizer/…`, `/artist/…`) и `/api/v1/*` не затрагиваются.
 *
 * НОВЫЙ ЭКРАН SPA = НОВАЯ СТРОКА ЗДЕСЬ. Забытая строка не ломает сборку,
 * но даёт 404 на обновлении страницы (F5) — тесты SPA-оболочки сверяют
 * этот список с таблицей маршрутов.
 *
 * Через `serve_storefront_shell()` (определение ниже): один источник
 * проверки «собрано ли» и одного Content-Type для `/` и всех остальных
 * адресов. Раньше решение жило только в маршруте `/`, и вторая копия
 * расходилась бы с первой при любом изменении.
 */

// Старый адрес экрана выбора мест: SPA перенаправляет его на страницу
// события, перенося `?session=` (см. `router/index.ts`). Регистрируется
// ДО модуля Events: иначе его съел бы SEO-канонизатор
// `/event/{slug}/{publicId}` (301 на канонический — уже без `?session=`),
// и покупатель, пришедший из письма, терял бы выбранный сеанс.
Route::get('/event/{slug}/seats', fn () => serve_storefront_shell());

if (!function_exists('serve_storefront_shell')) {
    /**
     * Отдать собранную оболочку витрины (SPA) для текущего адреса.
     *
     * Единая точка «собрано ли»: путь оболочки читается из того же ключа,
     * что и в `EventPageController` (`nabilet.storefront.shell_path`), и
     * вопрос «собрана ли витрина» обязан иметь один ответ. Не собрана —
     * честный 503 с подсказкой, а не пустой документ.
     */
    function serve_storefront_shell(): \Symfony\Component\HttpFoundation\Response
    {
        $indexFile = (string) config('nabilet.storefront.shell_path', base_path('dist/index.html'));

        if (!file_exists($indexFile)) {
            return response()->json([
                'error' => [
                    'code' => 'STORE_FRONT_NOT_BUILT',
                    'message' => 'Витрина не собрана. Запустите `npm run build` (vite.config.ts → dist/).',
                ],
            ], 503);
        }

        $html = (string) file_get_contents($indexFile);

        // `<base href>` — единственный источник базового пути установки для
        // фронтенда (Vite `base: './'`, router `createWebHistory(APP_BASE)`,
        // `apiBase.ts`). В корне: `/`; подкаталог: `/sub/`. Без тега
        // относительные ./assets с SEO-страницы /event/:slug/seats ушли бы
        // не туда, а при установке в /sub/ — на корень домена.
        $base = nabilet_base_href();
        $html = preg_replace_callback(
            '/<head>/i',
            static fn (): string => '<head><base href="' . htmlspecialchars($base, ENT_QUOTES) . '" />',
            $html,
            1
        ) ?? $html;

        return response($html)
            ->header('Content-Type', 'text/html; charset=utf-8');
    }
}

if (!function_exists('nabilet_base_href')) {
    /**
     * Путь установки с завершающим `/`: `/` в корне, `/sub/` в подкаталоге.
     * Берём из SCRIPT_NAME (через request()->getBaseUrl()), а не из APP_URL,
     * чтобы один и тот же код работал и на домене, и на подкаталоге.
     */
    function nabilet_base_href(): string
    {
        $base = trim(str_replace('\\', '/', request()->getBaseUrl()), '/');

        return $base === '' ? '/' : '/' . $base . '/';
    }
}

// Ассеты витрины: /assets/<file> → dist/assets/<file>
Route::get('/assets/{path}', function (Request $request, string $path) {
    $file = realpath(__DIR__ . '/../dist/assets/' . $path);

    if (!$file || !str_starts_with($file, realpath(__DIR__ . '/../dist/'))) {
        return response()->json(['error' => ['code' => 'NOT_FOUND']], 404);
    }

    if (!file_exists($file)) {
        return response()->json(['error' => ['code' => 'NOT_FOUND']], 404);
    }

    return response()->file($file);
});

// Оболочка SPA из dist/index.html (нужна service worker для precache и
// навигационного fallback).
Route::get('/index.html', function () {
    $file = base_path('dist/index.html');
    if (!is_file($file)) {
        abort(404);
    }
    return response()->file($file);
});

// PWA-файлы из корня dist/: sw.js, registerSW.js, manifest.webmanifest,
// workbox-*.js. Отдаются отдельно от /assets/, иначе service worker не
// зарегистрируется и установка PWA не работает.
Route::get('/{pwaFile}', function (string $pwaFile) {
    $file = realpath(__DIR__ . '/../dist/' . $pwaFile);
    if (!$file || !str_starts_with($file, realpath(__DIR__ . '/../dist/')) || !is_file($file)) {
        abort(404);
    }
    if ($pwaFile === 'manifest.webmanifest') {
        // PWA-манифест собирается на этапе сборки с корневыми путями. При
        // установке в /sub/ переписываем их на базовый путь запроса, иначе
        // start_url и иконки уходят на корень домена.
        $manifest = json_decode((string) file_get_contents($file), true);
        if (is_array($manifest)) {
            $base = rtrim(nabilet_base_href(), '/');
            foreach (['start_url', 'scope'] as $key) {
                if (isset($manifest[$key]) && is_string($manifest[$key]) && str_starts_with($manifest[$key], '/')) {
                    $manifest[$key] = $base . $manifest[$key];
                }
            }
            foreach (($manifest['icons'] ?? []) as &$icon) {
                if (is_array($icon) && isset($icon['src']) && is_string($icon['src']) && str_starts_with($icon['src'], '/')) {
                    $icon['src'] = $base . $icon['src'];
                }
            }
            unset($icon);
            return response(json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                ->header('Content-Type', 'application/manifest+json');
        }
    }
    return response()->file($file);
})->where('pwaFile', 'sw\.js|registerSW\.js|manifest\.webmanifest|workbox-.*\.js');

/*
 * SEO-страницы мероприятий (модуль Events): /event/{slug}/{publicId}.
 * Требуются отдельно — провайдеры модулей не бутятся (см. bootstrap/providers.php).
 */
if (file_exists(__DIR__ . '/../app/Modules/Events/routes/web.php')) {
    require __DIR__ . '/../app/Modules/Events/routes/web.php';
}

/*
 * Посадочные страницы города и площадки (модуль Seo, аудит P-12):
 * /city/{slug}, /venue/{slug}.
 *
 * Подключаются ЗДЕСЬ — до `Route::fallback()` ниже. `fallback()` перехватывает
 * всё, что не совпало ни с одним зарегистрированным маршрутом, поэтому маршрут,
 * объявленный после него, не получит запрос никогда.
 */
if (file_exists(__DIR__ . '/../app/Modules/Seo/routes/web.php')) {
    require __DIR__ . '/../app/Modules/Seo/routes/web.php';
}

/*
 * Редакционные страницы CMS (модуль Content, стратегия SEO, B-2): /page/{slug}.
 *
 * Подключаются ЗДЕСЬ — до `Route::fallback()` ниже и после посадочных
 * страниц Seo. `fallback()` перехватывает всё, что не совпало ни с одним
 * зарегистрированным маршрутом, поэтому маршрут, объявленный после него, не
 * получит запрос никогда. Порядок относительно группы Seo значения не имеет —
 * префиксы `/page/`, `/venue/`, `/city/`, `/category/`, `/organizer/`,
 * `/artist/` не пересекаются.
 */
if (file_exists(__DIR__ . '/../app/Modules/Content/routes/web.php')) {
    require __DIR__ . '/../app/Modules/Content/routes/web.php';
}

/*
 * Installer (мастер установки, WordPress-стиль): /install
 * Грузится из web-роутов (а не api), чтобы URL был чистым — /install без
 * api/v1-префикса, и маршрут попадал в web-группу (сессии, общая обработка
 * ошибок), а не в api.
 *
 * ПОСЛЕ УСТАНОВКИ МАРШРУТОВ НЕТ ВООБЩЕ. Раньше они оставались зарегистрированными
 * и отвечали 302/403 — то есть существование мастера всё ещё было видно, а при
 * ошибке в контроллере страница установки могла открыться снова. Теперь presence
 * `storage/install.lock` решает вопрос на этапе загрузки маршрутов: /install
 * попадает в брендированную 404. `markAsInstalled()` дополнительно сбрасывает
 * кеш маршрутов, чтобы это правило подействовало и на закешированном сайте.
 */
if (! file_exists(storage_path('install.lock'))
    && file_exists(__DIR__ . '/../app/Modules/Installer/routes/web.php')) {
    require __DIR__ . '/../app/Modules/Installer/routes/web.php';
}

/*
 * OAuth-соц-вход (модуль Auth): /auth/{yandex|vk}/start и /auth/{provider}/callback.
 *
 * Web, а не api: `start` — это переход браузера на страницу провайдера, `callback`
 * — возврат с неё, и ответ в обоих случаях 302, а не JSON. Пути объявлены без
 * `/api/v1` в `openapi.yaml` (`yandexStart`/`yandexCallback` и пары VK), поэтому
 * живут здесь.
 *
 * Подключается ЗДЕСЬ — до `Route::fallback()` ниже. Префикс `/auth/` не
 * пересекается ни с `/page/`, ни с `/venue/`, ни с `/install`, поэтому порядок
 * относительно соседей значения не имеет.
 */
if (file_exists(__DIR__ . '/../app/Modules/Auth/routes/web.php')) {
    require __DIR__ . '/../app/Modules/Auth/routes/web.php';
}

/*
 * OAuth 2.1 discovery и consent (модуль OAuth). До SPA fallback, чтобы
 * well-known и /oauth/authorize не перехватывались витринной оболочкой.
 */
if (file_exists(__DIR__ . '/../app/Modules/OAuth/routes/web.php')) {
    require __DIR__ . '/../app/Modules/OAuth/routes/web.php';
}

/*
 * Sitemap routes are handled by the SEO module via api.php.
 */

/*
 * SPA-оболочка на белом списке путей витрины (history-роутинг).
 *
 * Регистрируется ПОСЛЕ модулей (Events/Seo/Content/Installer/Auth — их
 * серверные маршруты приоритетнее) и ДО `Route::fallback()` — после него
 * маршрут не получил бы запрос никогда.
 *
 * Префиксы не пересекаются с серверными SEO-страницами, кроме `/event`:
 *   — `/event/{slug}` остаётся серверной SEO-страницей (`EventPageController`),
 *     поверх которой SPA «оживает» на том же адресе;
 *   — `/event/{slug}/seats` отдан оболочкой ВЫШЕ (до модуля Events), чтобы
 *     сохранить `?session=` при клиентском перенаправлении.
 *
 * Список зеркалит `resources/js/router/index.ts`. Обновили роутер —
 * дополните и его, и этот список.
 */
foreach ([
    // Покупка и результат оплаты
    'checkout',
    'checkout/demo-pay',
    'payment/{result}',
    // Билеты и кабинет
    'tickets',
    'login',
    'register',
    'auth/callback',
    'forgot-password',
    'reset-password',
    'account',
    // Клуб зрителей
    'favorites',
    'subscriptions',
    'bonus',
    'club',
    'my-raffles',
    'r/{code}',
    'raffles/{publicId}',
    // Разделы верхнего меню витрины
    'calendar',
    'venues',
    'promos',
    // Админка: вход и сам раздел. `/admin/{any}` — оставлен wild-card
    // НАРОЧНО: неизвестный раздел админки отдаётся оболочке и SPA
    // показывает свой «Раздел не найден» (`admin-not-found`), а не 404
    // витрины. Всё, что ниже `/admin/`, — зона SPA.
    'admin',
    'admin/login',
] as $spaPath) {
    Route::get('/' . $spaPath, fn () => serve_storefront_shell());
}

Route::get('/admin/{any}', fn () => serve_storefront_shell())->where('any', '.*');

/*
 * Брендированная 404 для любого несуществующего пути (SEO-аудит P-16).
 *
 * `Route::fallback()`, А НЕ `Route::any('/{any}')`. Это принципиально:
 * `withRouting()` регистрирует web-маршруты РАНЬШЕ api-маршрутов, поэтому
 * catch-all с маской `{any}` перехватил бы `/api/v1/...` — то есть весь API
 * начал бы отвечать HTML-страницей 404. `fallback()` роутер проверяет ТОЛЬКО
 * после того, как не совпал ни один обычный маршрут, независимо от порядка
 * регистрации: он и создан для этого случая.
 *
 * Почему вообще нужно: без него неизвестный путь отдавал ответ фреймворка
 * (JSON или голый HTML без навигации). Человек, пришедший по устаревшей ссылке,
 * оставался в тупике, а робот не получал ни одной ссылки, по которой можно
 * пройти дальше. См. `Nabilet\Core\Http\NotFoundPage` — там же объяснение,
 * почему страница не зависит от сборки витрины и от внешних ресурсов.
 *
 * `follow`, а не `nofollow`: единственный осмысленный сигнал отсюда ведёт в
 * каталог, и передавать по нему вес полезно.
 *
 * ЗАПРОСЫ К API И ОЖИДАЮЩИЕ JSON ОТДАЮТСЯ КАК ПРЕЖДЕ — через `abort(404)`.
 * Это не «частный случай», а восстановление контракта: до появления fallback
 * неизвестный путь внутри API обрабатывался исключением и рендерился
 * `ApiExceptionRenderer` в конверт §66. HTML-страница в ответ на
 * `Accept: application/json` — ошибка контракта, которую замечает не каждый
 * клиент, поэтому для API путь остаётся ровно тем же, что и был.
 */
Route::fallback(function (Request $request) {
    if ($request->is('api/*') || $request->expectsJson()) {
        abort(404);
    }

    return \Nabilet\Core\Http\NotFoundPage::response($request->getPathInfo());
});
