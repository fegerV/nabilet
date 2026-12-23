<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Nabilet\Core\Http\ApiExceptionRenderer;

/**
 * Application bootstrap (Laravel 13 style).
 *
 * Two things here carry architectural weight:
 *
 *  1. Middleware ORDER. It is fixed and explicit because several middlewares are
 *     load-bearing for security:
 *       request-id  -> so every log line and error response is correlatable
 *       tenancy     -> resolves organization_id BEFORE any policy or scope runs
 *       auth        -> after tenancy, because the user's organization comes from
 *                      the authenticated principal
 *       idempotency -> after auth, so a replay cannot be attributed to another user
 *     Getting this order wrong produces bugs that look random.
 *
 *  2. Error rendering. Every deliberate failure is an AppError carrying a stable
 *     `errorCode`. The wire format is the §66 envelope
 *     `{"error":{"code","message","details","request_id"}}` — never RFC 7807.
 *     Non-operational errors (bugs) are logged and replaced by a generic 500 —
 *     stack traces and internal messages must never reach a client.
 */
return Application::configure(basePath: dirname(__DIR__))
    // Контекст арендатора ОБЯЗАН быть одним объектом на запрос.
    //
    // `NabiletServiceProvider` объявляет его singleton'ом, но сам не
    // зарегистрирован (он бутит все модули разом и вернул бы маршруты вне
    // /api/v1 — см. предупреждение ниже). Без биндинга контейнер отдавал
    // КАЖДОМУ потребителю новый экземпляр: `ResolveOrganizationContext` писал
    // организацию в свой, а контроллер читал пустой. Следствие — админские
    // tenant-scoped пути отвечали 500 `TenantContextMissingError` (например
    // весь CRUD /promo-codes), хотя организация у сотрудника есть.
    //
    // `withSingletons` — официальный способ Laravel 11+; биндинг создаётся
    // при регистрации провайдеров, то есть до разбора запроса.
    ->withSingletons([
        \Nabilet\Core\Tenancy\OrganizationContext::class => \Nabilet\Core\Tenancy\OrganizationContext::class,
        // Реестр хуков обязан быть ОДНИМ на процесс: add_filter() из провайдера
        // и apply_filters() из middleware иначе работали бы с разными объектами,
        // и embed-фрейм молча получал бы `frame-ancestors 'none'`.
        \Nabilet\Core\Hooks\HookRegistry::class => \Nabilet\Core\Hooks\HookRegistry::class,
    ])
    // Providers here are kept explicit and minimal on purpose (see the note below).
    // The Installer provider is registered so its Blade view namespace (`installer::`)
    // is mounted — without it `GET /install` would 500 with "view not found". It no
    // longer loads routes (those are required from routes/web.php), so this is safe.
    ->withProviders([
        \Nabilet\Modules\Installer\Providers\InstallerServiceProvider::class,
        // Провайдер заказов бутится явно: он вешает OrderObserver, единственную
        // точку, откуда расходятся письма и исходящие вебхуки по статусу заказа.
        // Маршруты модуля он не грузит (они подключены централизованно в
        // routes/api.php), так что регистрация здесь безопасна — префикс /api/v1
        // никуда не теряется.
        \Nabilet\Modules\Orders\Providers\OrderServiceProvider::class,
        // Провайдер уведомлений применяет SMTP-настройки из админки к runtime-
        // конфигу mail. Это нужно на КАЖДОМ бутстрапе: письма уходят и из
        // веб-запроса, и из воркера очереди, и оба обязаны видеть одно и то же.
        // Маршруты модуля тоже подключены централизованно, так что префикс не
        // теряется.
        \Nabilet\Modules\Notifications\Providers\NotificationsServiceProvider::class,
        // Провайдер клуба зрителей бутится явно по той же причине, что и
        // заказов: он вешает `SessionObserver` — единственную точку, откуда
        // подписчикам уходят письма о новом сеансе и открытии продаж
        // (docs/LOYALTY-PLAN.md, фаза 1). Маршруты модуля он не грузит (они
        // подключены централизованно в routes/api.php), так что регистрация
        // здесь безопасна — префикс /api/v1 никуда не теряется.
        \Nabilet\Modules\Loyalty\Providers\LoyaltyServiceProvider::class,
        // Провайдер канала Matrix бутится явно по той же причине: он вешает
        // `OrderMatrixObserver` — точку, откуда администраторам уходит
        // уведомление об оплате заказа, и применяет настройки Synapse к
        // runtime-конфигу. Маршруты модуля подключены централизованно в
        // routes/api.php, так что префикс /api/v1 не теряется.
        \Nabilet\Modules\Matrix\Providers\MatrixServiceProvider::class,
        // Регистрирует хук `embed.allowed_ancestors`. Без него `frame-ancestors`
        // остаётся 'none' и виджет не открывается на сайте партнёра, поэтому
        // fallback-окно при ошибке загрузки схемы тоже недостижимо. Маршрутов
        // провайдер не грузит — префикс /api/v1 не теряется.
        \Nabilet\Modules\Embed\Providers\EmbedFrameProvider::class,
    ])
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    // Commands are registered explicitly because `withProviders([])` below means no
    // module service provider ever boots (see bootstrap/providers.php for why booting
    // the whole registry is not safe yet). `routes/console.php` schedules
    // `seats:clear-expired`, and an artisan schedule that references an unregistered
    // command fails as a whole — so this one is wired up here by hand.
    ->withCommands([
        // Контролируемая процедура повторной установки (только с --force).
        \Nabilet\Modules\Installer\Console\UnlockInstallerCommand::class,
        \Nabilet\Modules\Inventory\Console\ClearExpiredHoldsCommand::class,
        // Поднимает повторы доставки вебхуков по next_retry_at. Зарегистрирован
        // здесь по той же причине, что и очистка холдов: провайдеры модулей не
        // бутятся, а планировщик ссылается на команду по имени.
        \Nabilet\Modules\Webhooks\Console\RetryPendingWebhookDeliveriesCommand::class,
        // Напоминание за сутки до мероприятия. Тоже по расписанию, поэтому
        // регистрация обязательна: неизвестная команда в routes/console.php
        // валит весь `schedule:run`, и тогда перестают работать и холды, и
        // очередь — а не только напоминания.
        \Nabilet\Modules\Orders\Console\SendEventRemindersCommand::class,
        \Nabilet\Modules\Orders\Console\RemindUnpaidOrdersCommand::class,
        \Nabilet\Modules\Cart\Console\RemindAbandonedCartsCommand::class,
        // Резервное копирование по расписанию (ТЗ §72). До этого сервис бэкапов
        // не вызывался ниоткуда: ни команды, ни задачи в планировщике — отказ
        // диска означал безвозвратную потерю данных.
        \Nabilet\Modules\Backups\Console\RunBackupCommand::class,
        // Ручная ротация старых копий (в том числе `--dry-run`). `backup:run`
        // чистит старое сам, но накопленное до появления политики нужно уметь
        // удалить, не дожидаясь следующего бэкапа, и увидеть план заранее.
        \Nabilet\Modules\Backups\Console\RotateBackupsCommand::class,
        // Сверка зависших платежей с провайдером (аудит R-10). Потерянное
        // уведомление означало «деньги есть — заказа нет» навсегда: опрос
        // провайдера не вызывался ниоткуда. По расписанию, поэтому регистрация
        // обязательна — неизвестная команда в routes/console.php валит весь
        // `schedule:run`.
        \Nabilet\Modules\Payments\Console\ReconcilePaymentsCommand::class,
        // Продажи киосков догоняют статус заказа: QR подписывается на сервере
        // webhook'ом, поэтому экран киоска не может узнать о билете сам.
        \Nabilet\Modules\Kiosk\Console\SyncKioskSalesCommand::class,
        // Автоматическое завершение прошедших событий (SEO-аудит P-06). Без него
        // `completed` ставился только вручную, прошедший концерт оставался
        // `published`, и разметка обещала Google событие в будущем с билетами в
        // наличии. По расписанию, поэтому регистрация обязательна.
        \Nabilet\Modules\Events\Console\SyncEventStatusCommand::class,
        // Запуск запланированных продаж: scheduled → on_sale, когда наступило
        // время старта (EventSalesService::launch со scheduled_at). По расписанию,
        // поэтому регистрация обязательна — неизвестная команда валит весь
        // `schedule:run`.
        \Nabilet\Modules\Events\Console\LaunchScheduledSalesCommand::class,
        // Сведение артистов из `event_artists` в канонические записи `artists`
        // (стратегия SEO, B-1). Регистрация обязательна по той же причине, что у
        // команд выше: модульные провайдеры не бутятся, а Laravel не находит
        // команды вне `app/Console/Commands/` сам. Не по расписанию: сведение
        // написаний нужно ВИДЕТЬ до применения (`--dry-run`), поэтому это
        // ручной шаг, а не cron.
        \Nabilet\Modules\Events\Console\SyncArtistsCommand::class,
        // Проверка конфигурации на безопасность для продакшена (ТЗ §79, P0-7).
        // Регистрация нужна по другой причине, чем у команд выше: эта НЕ по
        // расписанию, она — гейт деплоя (`php artisan config:validate`). Но
        // модульные провайдеры не бутятся, а команды вне `app/Console/Commands/`
        // Laravel не находит сам, поэтому без этой строки её просто не
        // существовало бы: `artisan config:validate` отвечал бы «Command not
        // defined», и гейт молча ничего не проверял.
        \Nabilet\Modules\System\Console\ConfigValidateCommand::class,
        // Самопроверка установки по расписанию (`system:selfcheck`). До неё все
        // health-сигналы были пассивными: деградации (очередь, диск, бэкап)
        // видел только тот, кто сам спросил, — а внешний uptime-монитор видит
        // лишь код ответа, и `HealthProbe` сознательно отвечает 200 на
        // `degraded`. По расписанию, поэтому регистрация обязательна по той же
        // причине, что выше: неизвестная команда валит весь `schedule:run`.
        \Nabilet\Modules\System\Console\SelfCheckCommand::class,
        // Идемпотентный бэкфилл `organization_id` таблиц класса A (фаза 1
        // мультитенантности). Не по расписанию — ручной шаг перед переходом к
        // `NOT NULL`/FK (фаза 3). Регистрация обязательна по той же причине,
        // что и у `config:validate`: модульные провайдеры не бутятся, и команды
        // вне `app/Console/Commands/` Laravel не находит сам.
        \Nabilet\Modules\System\Console\TenancyBackfillOrganizationCommand::class,
        // Выпуск/отзыв Bearer-токена внешнего ИИ-агента (`nabilet:agent-token`).
        // Не по расписанию — ручной шаг администратора; регистрация обязательна
        // по той же причине, что у команд выше: модульные провайдеры не
        // бутятся, и Laravel не находит команды вне `app/Console/Commands/` сам.
        \Nabilet\Modules\Agent\Console\IssueAgentTokenCommand::class,
        // Шаги self-update по расписанию. Не queue job: на шаред-хостинге воркер
        // очереди выходит через --max-time=50, а обновление идёт дольше. Без
        // явной регистрации `schedule:run` упадёт на неизвестной команде.
        \Nabilet\Modules\Updater\Console\UpdateTickCommand::class,
        // Постановка обновления из локального архива для SSH-развёртывания
        // staging. Только ставит задачу в тот же конечный автомат; шаги
        // выполняются отдельными процессами `nabilet:update:tick`.
        \Nabilet\Modules\Updater\Console\UpdateApplyCommand::class,
        // HTTPS Pull Deploy: проверка канала обновлений и постановка подписанного
        // обновления в очередь без входящего SSH. Регистрация обязательна по той
        // же причине, что и выше: модульные провайдеры не бутятся, а команды вне
        // `app/Console/Commands/` Laravel не находит сам.
        \Nabilet\Modules\Updater\Console\StagingPullCommand::class,
        // Очистка синтетических данных staging-QA (включая остатки после
        // аварийного завершения тестов). Запрещена на production; удаляет
        // строго организации с префиксом `QA Staging <stamp>` и их потомков
        // в порядке, совместимом с FK. Регистрация обязательна по той же
        // причине: модульные провайдеры не бутятся.
        \Nabilet\Modules\QA\Console\CleanupSyntheticCommand::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        // ── Global stack, in order ───────────────────────────────────────────
        $middleware->append(\Nabilet\Core\Http\Middleware\AssignRequestId::class);
        // Постоянные редиректы из таблицы `redirects` (ТЗ §37). Стоит в global
        // stack, а не в группе `web`, по причине, которую легко упустить:
        // групповое middleware исполняется только для СОВПАВШЕГО маршрута, а
        // переименованный адрес — это именно тот случай, когда маршрута нет.
        // Проверка идёт до tenancy: цель редиректа публична, а лишний запрос за
        // организацией на каждый переход по старому адресу не нужен.
        $middleware->append(\Nabilet\Modules\Seo\Http\Middleware\ResolveRedirect::class);
        $middleware->append(\Nabilet\Core\Http\Middleware\ResolveOrganizationContext::class);
        $middleware->append(\Nabilet\Core\Http\Middleware\ApplySecurityHeaders::class);
        // Запрет индексации служебных страниц (`X-Robots-Tag`). Стоит в global
        // stack, а не в группе `web`, потому что витрина отдаётся и из web-роутов
        // (`/`, `/checkout`), и из API (`/api/v1/my-tickets`) — а закрывать надо
        // оба входа. Подробности и список путей — в самом классе.
        $middleware->append(\Nabilet\Core\Http\Middleware\PreventIndexingOfServicePages::class);

        $middleware->api(prepend: [
            \Nabilet\Core\Http\Middleware\ForceJsonResponse::class,
        ]);

        $middleware->web(append: [
            \Nabilet\Core\Http\Middleware\SetLocale::class,
        ]);

        // Installer (WordPress-стиль мастер установки) — одноразовый pre-auth
        // эндпоинт, доступный только до создания storage/install.lock. Его POST
        // шлёт JSON без CSRF-токена (как и положено установщику), поэтому
        // PreventRequestForgery для /install отключаем. Повторный запуск всё равно
        // блокируется контроллером по install.lock.
        // Установщик больше НЕ исключён из CSRF: ключ из storage/install.key
        // и сессионный CSRF-токен защищают захват мастера посторонним.
        // Форма отдаёт токен в <meta name="csrf-token"> и шлёт его в заголовке.

        // ── Aliases ──────────────────────────────────────────────────────────
        // Only kernel middleware are aliased here. Modules register their own
        // aliases from their service providers, so that removing a module cannot
        // leave a dangling alias pointing at a missing class.
        $middleware->alias([
            'organization' => \Nabilet\Core\Http\Middleware\ResolveOrganizationContext::class,
            'permission' => \Nabilet\Core\Http\Middleware\RequirePermission::class,
            'idempotent' => \Nabilet\Core\Http\Middleware\EnsureIdempotency::class,
            'admin' => \Nabilet\Core\Http\Middleware\EnsureAdminRole::class,
            'agent.diagnostic' => \Nabilet\Modules\Agent\Http\Middleware\EnsureDiagnosticMcpEnabled::class,
            'agent.mcp-log' => \Nabilet\Modules\Agent\Http\Middleware\LogMcpRequest::class,
        ]);

        // Trusted proxies so client IPs survive a load balancer / CDN. Without this
        // every IP-based rule (rate limits, IP filters, audit log) sees the proxy.
        $middleware->trustProxies(
            at: env('TRUSTED_PROXIES') ? explode(',', (string) env('TRUSTED_PROXIES')) : null,
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every JSON failure is rendered by `ApiExceptionRenderer`, which maps both
        // `AppError` and the framework's own exceptions (validation, 404, 401, 403,
        // 429) onto the §66 envelope. Read that class before changing this: Laravel's
        // defaults are not merely differently-shaped, they leak model namespaces and
        // — with APP_DEBUG on — stack traces and absolute paths.
        $exceptions->render(function (Throwable $e, Request $request) {
            // HTML surfaces (the admin SPA, the installer) keep Laravel's own
            // rendering; a JSON envelope in a browser would be a regression.
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            return ApiExceptionRenderer::render($e, $request);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson()
        );
    })
    ->create();
