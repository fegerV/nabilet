<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Nabilet\Core\Support\Sha256Hex;
use Nabilet\Modules\QA\Support\TestScenarioRegistry;
use Nabilet\Modules\System\Services\HealthProbe;
use Nabilet\Modules\System\Services\HostChecks;
use Nabilet\Modules\System\Services\InstalledRelease;
use Nabilet\Modules\System\Services\LogReader;
use Nabilet\Modules\Updater\Services\UpdateStorage;

/**
 * Обезличенные диагностические срезы для MCP-агента.
 *
 * Одно место на все диагностические инструменты: агент видит те же правила,
 * что админка и `system:selfcheck`, но НЕ видит секретов, токенов, конфиден-
 * циальных полей БД и персональных данных. Здесь сознательно нет:
 *   - значений .env (только факты «настроено/не настроено»);
 *   - payload и exception failed jobs (там бывают e-mail и номера заказов);
 *   - полей webhooks.secret_encrypted, api_keys, personal_access_tokens;
 *   - произвольного SQL или записи файлов.
 *
 * Все методы read-only и не пишут в БД, кеш или логи (кроме чтения логов).
 */
final class AgentDiagnostics
{
    public function __construct(
        private readonly HealthProbe $probe,
        private readonly HostChecks $host,
        private readonly LogReader $logs,
        private readonly UpdateStorage $updateStorage,
    ) {
    }

    /** @return array<string, mixed> */
    public function applicationVersion(): array
    {
        return [
            'version' => (string) config('nabilet.version', '0.0.0'),
            'laravel' => app()->version(),
            'php' => PHP_VERSION,
            'environment' => (string) config('app.env', 'unknown'),
            'debug' => (bool) config('app.debug', false),
            'installed' => is_file(storage_path('install.lock')),
        ];
    }

    /** @return array<string, mixed> */
    public function systemStatus(): array
    {
        $checks = $this->probe->checks();

        return [
            'status' => $this->probe->status(),
            'checks' => [
                'database' => $checks['database']['state'],
                'redis' => $checks['redis']['state'],
                'queue' => $checks['queue']['state'],
                'database_invariants' => $this->probe->databaseInvariants(),
            ],
            'disk' => $this->host->diskSpace(),
            'last_backup' => $this->host->lastBackup(),
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function systemRequirements(): array
    {
        $extensions = ['json', 'mbstring', 'openssl', 'pdo', 'pdo_mysql', 'curl', 'zip'];
        $available = [];
        foreach ($extensions as $extension) {
            $available[$extension] = extension_loaded($extension);
        }

        return [
            'php' => [
                'version' => PHP_VERSION,
                'minimum' => '8.3.0',
                'satisfied' => version_compare(PHP_VERSION, '8.3.0', '>='),
            ],
            'extensions' => $available,
            'writable' => [
                'storage' => is_writable(storage_path()),
                'bootstrap_cache' => is_writable(base_path('bootstrap/cache')),
            ],
            'limits' => [
                'memory_limit' => (string) ini_get('memory_limit'),
                'max_execution_time' => (string) ini_get('max_execution_time'),
                'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
            ],
            'https' => str_starts_with((string) config('app.url', ''), 'https://'),
        ];
    }

    /** @return array<string, mixed> */
    public function cronStatus(): array
    {
        $fresh = $this->updateStorage->heartbeatFresh(180);

        return [
            'heartbeat_fresh' => $fresh,
            'heartbeat_age_seconds' => $this->heartbeatAge(),
            'schedule_commands' => [
                'schedule:run' => 'каждую минуту',
                'nabilet:update:tick' => 'каждую минуту (через schedule:run)',
                'backup:run' => 'ежедневно',
            ],
            'suggested_cron' => sprintf(
                '* * * * * cd %s && %s artisan schedule:run >> /dev/null 2>&1',
                escapeshellarg(base_path()),
                escapeshellarg(PHP_BINARY),
            ),
            'hint' => $fresh
                ? 'Планировщик выполнялся за последние 3 минуты.'
                : 'Планировщик не запускался: проверьте cron и команду выше.',
        ];
    }

    /** @return array<string, mixed> */
    public function queueStatus(): array
    {
        return [
            'connection' => (string) config('queue.default', 'sync'),
            'pending_jobs' => $this->countTable('jobs'),
            'failed_jobs' => $this->countTable('failed_jobs'),
            'note' => 'Тела заданий и параметры выполнений не выдаются: они могут содержать персональные данные.',
        ];
    }

    /** @return array<string, mixed> */
    public function recentErrors(int $limit = 10): array
    {
        $limit = max(1, min(50, $limit));
        $result = $this->logs->read(null, ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'], null, $limit);
        $entries = [];

        foreach (($result['entries'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $date = (string) ($entry['date'] ?? '');
            $level = (string) ($entry['level'] ?? '');
            $message = mb_substr((string) ($entry['message'] ?? ''), 0, 400);
            $entries[] = [
                'date' => $date,
                'level' => $level,
                // Сообщение уже прошло RedactSensitiveData в LogReader; обрезка
                // дополнительно не даёт агенту случайно получить длинный дамп.
                'message' => $message,
                'error_id' => substr(Sha256Hex::of($date . '|' . $level . '|' . $message), 0, 12),
                // Идентификатор запроса связывает ошибку frontend/API с серверным
                // логом; это не персональные данные и не секрет.
                'request_id' => (string) ($entry['request_id'] ?? ''),
            ];
        }

        return [
            'entries' => $entries,
            'matched' => (int) ($result['matched'] ?? count($entries)),
            'truncated' => (bool) ($result['truncated'] ?? false),
            'note' => 'Стектейсы и контекст не выдаются: они могут содержать персональные данные и секреты.',
        ];
    }

    /** @return array<string, mixed> */
    public function failedJobs(int $limit = 10): array
    {
        $limit = max(1, min(50, $limit));
        try {
            $rows = DB::table('failed_jobs')
                ->orderByDesc('failed_at')
                ->limit($limit)
                ->get(['id', 'queue', 'failed_at']);
        } catch (\Throwable) {
            return ['entries' => [], 'note' => 'Таблица failed_jobs недоступна.'];
        }

        $entries = [];
        foreach ($rows as $row) {
            $entries[] = [
                'id' => (int) $row->id,
                'queue' => (string) $row->queue,
                'failed_at' => (string) $row->failed_at,
            ];
        }

        return [
            'entries' => $entries,
            'total' => $this->countTable('failed_jobs'),
            'note' => 'Текст исключения и payload не выдаются: там могут быть e-mail, заказы и токены.',
        ];
    }

    /** @return array<string, mixed> */
    public function databaseStatus(): array
    {
        try {
            $connection = DB::connection();
            $version = (string) ($connection->selectOne('select version() as v')?->v ?? '');
            $applied = $this->countTable('migrations');
            $files = count(glob(base_path('database/migrations/*.php')) ?: []);
        } catch (\Throwable $e) {
            return ['reachable' => false, 'error_message' => 'База данных недоступна: ' . get_class($e)];
        }

        return [
            'reachable' => true,
            'driver' => (string) config('database.default', 'mysql'),
            'server_version' => $version,
            'migrations_applied' => $applied,
            'migration_files' => $files,
            'pending_migrations' => max(0, $files - $applied),
            'invariants' => $this->probe->databaseInvariants(),
        ];
    }

    /** @return array<string, mixed> */
    public function moduleStatus(): array
    {
        $modules = config('nabilet.modules');
        $modules = is_array($modules) ? $modules : [];
        $registered = [];
        foreach ($modules as $name => $provider) {
            $registered[] = [
                'name' => (string) $name,
                'provider' => (string) $provider,
                'loadable' => class_exists((string) $provider),
            ];
        }

        return [
            'registered' => count($registered),
            'loadable' => count(array_filter($registered, static fn (array $m): bool => $m['loadable'])),
            'modules' => $registered,
        ];
    }

    /** @return array<string, mixed> */
    public function integrationStatus(): array
    {
        $shop = (string) config('nabilet.payments.yookassa.shop_id', '');
        $secret = (string) config('nabilet.payments.yookassa.secret_key', '');
        $smtpHost = (string) config('mail.mailers.smtp.host', config('mail.host', ''));
        $feed = (string) config('updates.feed_url', '');

        return [
            'payments' => [
                'providers' => array_values((array) config('nabilet.payments.providers', [])),
                'yookassa_configured' => $shop !== '' && $secret !== '',
            ],
            'smtp' => ['configured' => $smtpHost !== ''],
            'updates' => [
                'feed_configured' => $feed !== '',
                'public_key_configured' => trim((string) config('updates.public_key', '')) !== ''
                    || (array) config('updates.public_keys', []) !== [],
            ],
            'note' => 'Показываются только факты наличия конфигурации; ключи и пароли не выдаются.',
        ];
    }

    /** @return array<string, mixed> */
    public function backupStatus(): array
    {
        $status = $this->host->lastBackup();

        // Результат проверки последней копии: только итог и имена проваленных
        // проверок, без содержимого архива и без env.txt.
        try {
            $status['verification'] = $this->lastBackupVerification($status);
        } catch (\Throwable) {
            $status['verification'] = ['ok' => false, 'checks' => ['unavailable']];
        }

        // Даты последнего восстановления (без содержимого/секретов). Текст
        // ошибки обезличивается: в нём могут быть пути и параметры подключения.
        try {
            $restore = app(\Nabilet\Modules\Backups\Services\BackupRestoreStatus::class)->read();
            if (is_array($restore)) {
                $status['last_restore'] = [
                    'state' => $restore['state'] ?? null,
                    'file' => isset($restore['file']) ? (string) $restore['file'] : null,
                    'target' => $restore['target'] ?? null,
                    'finished_at' => $restore['finished_at'] ?? null,
                    'error' => isset($restore['error']) ? $this->anonymizeError((string) $restore['error']) : null,
                    'next_action' => isset($restore['next_action'])
                        ? $this->anonymizeError((string) $restore['next_action']) : null,
                    'result' => is_array($restore['result'] ?? null)
                        ? array_intersect_key($restore['result'], array_flip([
                            'restored_database', 'restored_files', 'verification', 'rollback',
                        ]))
                        : null,
                ];
            }
        } catch (\Throwable) {
            // Статус восстановления недоступен — не раскрываем ошибку.
        }

        // Число локальных копий и их суммарный размер (без имён и содержимого).
        try {
            $dir = storage_path('app/backups');
            $count = 0;
            $bytes = 0;
            if (is_dir($dir)) {
                foreach (glob($dir . '/*') ?: [] as $f) {
                    if (is_file($f)) {
                        $count++;
                        $bytes += (int) filesize($f);
                    }
                }
            }
            $status['local_backups'] = ['count' => $count, 'bytes' => $bytes];
        } catch (\Throwable) {
            $status['local_backups'] = ['count' => 0, 'bytes' => 0];
        }

        return $status;
    }

    /**
     * Проверка последней копии. Для .enc проверяется только HMAC и наличие
     * ключа (без распаковки архива на диск), для открытых копий — состав и
     * целостность через BackupVerifier.
     *
     * @param  array<string, mixed>  $status
     * @return array{ok:bool, checks:list<string>}
     */
    private function lastBackupVerification(array $status): array
    {
        $name = (string) ($status['file'] ?? '');
        if ($name === '' || preg_match('/^[A-Za-z0-9._-]+$/', $name) !== 1) {
            return ['ok' => false, 'checks' => ['invalid_name']];
        }
        $path = storage_path('app/backups/' . $name);
        if (! is_file($path)) {
            return ['ok' => false, 'checks' => ['file_missing']];
        }

        $key = (string) config('nabilet.backup.encryption_key', '');
        if (str_ends_with(strtolower($name), '.enc')) {
            $ok = $key !== ''
                && (new \Nabilet\Modules\Backups\Services\BackupEncryptor($key))->verifyIntegrity($path);

            return ['ok' => $ok, 'checks' => $ok ? ['hmac', 'decryption_key'] : ['hmac_or_key']];
        }

        $result = (new \Nabilet\Modules\Backups\Services\BackupVerifier($key))
            ->verify($path, \Nabilet\Modules\Backups\Services\BackupVerifier::inferType($name));
        $failed = [];
        foreach ($result['checks'] as $check) {
            if (! $check['ok']) {
                $failed[] = $check['name'];
            }
        }

        return ['ok' => (bool) $result['ok'], 'checks' => $failed === [] ? ['passed'] : $failed];
    }

    /** Убрать пути, адреса и параметры подключения из текста для агента. */
    private function anonymizeError(string $message): string
    {
        $message = preg_replace('~[A-Za-z]:[\\\\/][^\s,;]+~u', '<path>', $message) ?? $message;
        $message = preg_replace('~/(?:home|var|storage|tmp|usr|srv|opt)/[^\s,;]+~u', '<path>', $message) ?? $message;
        $message = preg_replace('~(password|token|secret|key)\s*=\s*\S+~iu', '$1=<redacted>', $message) ?? $message;
        $message = preg_replace('~[\w.+-]+@[\w.-]+~u', '<email>', $message) ?? $message;

        return mb_substr($message, 0, 300);
    }

    /**
     * Идентичность установленной сборки: версия, commit SHA, дата сборки.
     *
     * @return array<string, mixed>
     */
    public function releaseIdentity(): array
    {
        $release = app(InstalledRelease::class)->identity();

        return [
            'version' => $release['version'],
            'commit_sha' => $release['commit'],
            'build_date' => $release['build_date'],
            'channel' => $release['channel'],
            'release_json_present' => is_file(base_path(InstalledRelease::FILE)) || is_file(base_path(InstalledRelease::FALLBACK_FILE)),
            'identified' => $release['commit'] !== '',
            'note' => $release['commit'] === ''
                ? 'Коммит не определён (легас-архив без release.json) — версия сама по себе не доказывает сборку.'
                : 'Версия подтверждена файлом release.json.',
        ];
    }

    /**
     * Состояние миграций: применённые против файлов на диске.
     *
     * @return array<string, mixed>
     */
    public function migrationStatus(): array
    {
        try {
            $applied = (int) DB::table('migrations')->count();
            $files = count(glob(base_path('database/migrations/*.php')) ?: []);
            $pending = max(0, $files - $applied);
            $ok = $pending === 0;
        } catch (\Throwable $e) {
            return [
                'reachable' => false,
                'ok' => false,
                'error_message' => 'База данных недоступна: ' . get_class($e),
            ];
        }

        return [
            'reachable' => true,
            'ok' => $ok,
            'applied' => $applied,
            'files' => $files,
            'pending' => $pending,
            'note' => $ok ? 'Миграции применены полностью.' : 'Есть неприменённые миграции: выполните php artisan migrate --force.',
        ];
    }

    /**
     * Состояние хранилища: права записи и свободное место.
     *
     * @return array<string, mixed>
     */
    public function storageStatus(): array
    {
        $paths = [
            'storage' => storage_path(),
            'storage_app_public' => storage_path('app/public'),
            'storage_logs' => storage_path('logs'),
            'bootstrap_cache' => base_path('bootstrap/cache'),
        ];
        $writable = [];
        foreach ($paths as $key => $path) {
            $writable[$key] = is_dir($path) && is_writable($path);
        }

        $free = @disk_free_space(storage_path());

        return [
            'writable' => $writable,
            'all_writable' => ! in_array(false, $writable, true),
            'free_bytes' => $free === false ? null : (int) $free,
            'note' => $free === false ? 'Свободное место недоступно для проверки.' : null,
        ];
    }

    /**
     * Состояние планировщика: heartbeat и время последнего тика.
     *
     * @return array<string, mixed>
     */
    public function schedulerStatus(): array
    {
        $fresh = $this->updateStorage->heartbeatFresh(180);
        $marker = $this->updateStorage->heartbeatFile();
        $lastTick = is_file($marker) ? date('c', (int) @filemtime($marker)) : null;

        return [
            'heartbeat_fresh' => $fresh,
            'last_tick_at' => $lastTick,
            'suggested_cron' => sprintf(
                '* * * * * cd %s && %s artisan schedule:run >> /dev/null 2>&1',
                escapeshellarg(base_path()),
                escapeshellarg(PHP_BINARY),
            ),
            'ok' => $fresh,
            'note' => $fresh
                ? 'Планировщик работает.'
                : 'Планировщик не запускался за последние 3 минуты — проверьте cron.',
        ];
    }

    /**
     * Состояние OAuth без раскрытия секретов, токенов и кодов.
     *
     * @return array<string, mixed>
     */
    public function oauthDiagnostics(): array
    {
        $settings = [];
        try {
            $settings = \Nabilet\Modules\OAuth\Support\OAuthSettings::all();
        } catch (\Throwable) {
            $settings = ['cimd_enabled' => null, 'dcr_enabled' => null];
        }

        $count = static function (string $table): ?int {
            try {
                return (int) DB::table($table)->count();
            } catch (\Throwable) {
                return null;
            }
        };

        $auditEntries = null;
        $failedEntries = null;
        try {
            $auditEntries = (int) DB::table('oauth_audit')
                ->where('created_at', '>=', now()->subDay())
                ->count();
            $failedEntries = (int) DB::table('oauth_audit')
                ->where('created_at', '>=', now()->subDay())
                ->where(function ($query): void {
                    $query->where('event', 'like', '%.failed')
                        ->orWhere('event', 'like', '%_failed')
                        ->orWhere('details', 'like', '%"error"%');
                })
                ->count();
        } catch (\Throwable) {
            $auditEntries = null;
            $failedEntries = null;
        }

        return [
            'cimd_enabled' => $settings['cimd_enabled'] ?? null,
            'dcr_enabled' => $settings['dcr_enabled'] ?? null,
            'pkce_s256_required' => true,
            'clients' => $count('oauth_clients'),
            'access_tokens' => $count('oauth_access_tokens'),
            'consents' => $count('oauth_consents'),
            'pending_authorization_codes' => $count('oauth_authorization_codes'),
            'audit_entries_last_24h' => $auditEntries,
            'failed_entries_last_24h' => $failedEntries,
            'last_authorization_attempt' => $this->lastAuthorizationAttempt(),
            'note' => 'Секреты, токены и коды авторизации не раскрываются.',
        ];
    }

    /**
     * Последняя попытка OAuth-авторизации/обмена: только безопасные факты.
     * В журнале нет токенов, кодов, state и секретов — только event и
     * whitelisted-поля details.
     *
     * @return array<string, mixed>|null
     */
    public function lastAuthorizationAttempt(): ?array
    {
        try {
            $row = DB::table('oauth_audit')
                ->where(function ($query): void {
                    $query->where('event', 'like', 'authorize.%')
                        ->orWhere('event', 'like', 'token.%')
                        ->orWhere('event', 'like', 'cimd.%')
                        ->orWhere('event', 'like', 'client.%');
                })
                ->orderByDesc('id')
                ->first(['id', 'event', 'client_id_hash', 'details', 'created_at']);
            if ($row === null) {
                return null;
            }

            $details = is_string($row->details)
                ? (json_decode($row->details, true) ?: [])
                : (is_array($row->details) ? $row->details : []);
            if (! is_array($details)) {
                $details = [];
            }
            $clientName = null;
            if (is_string($row->client_id_hash) && $row->client_id_hash !== '') {
                try {
                    $clientName = DB::table('oauth_clients')
                        ->where('client_id_hash', $row->client_id_hash)
                        ->value('name');
                } catch (\Throwable) {
                    $clientName = null;
                }
            }

            $safeDetails = [];
            foreach (['error', 'reason', 'result', 'grant_type', 'scopes', 'resource', 'transaction_id', 'request_id', 'http_status'] as $key) {
                if (isset($details[$key]) && is_scalar($details[$key])) {
                    $safeDetails[$key] = (string) $details[$key];
                }
            }

            return [
                'id' => (int) $row->id,
                'event' => (string) $row->event,
                'client_name' => is_string($clientName) && $clientName !== '' ? $clientName : null,
                'client_id_hash' => is_string($row->client_id_hash) ? $row->client_id_hash : null,
                'details' => $safeDetails,
                'result' => $this->attemptResult((string) $row->event, $safeDetails),
                'created_at' => (string) $row->created_at,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Человекочитаемый итог попытки: ok / error / in_progress.
     *
     * @param array<string, string> $details
     */
    private function attemptResult(string $event, array $details): string
    {
        $error = $details['error'] ?? null;
        $result = $details['result'] ?? null;
        if (is_string($error) && $error !== '' && ! in_array($error, ['ok', 'success'], true)) {
            return 'error';
        }
        if (is_string($result)
            && (in_array($result, ['access_denied'], true)
                || str_contains($result, 'fail')
                || str_contains($result, 'error'))) {
            return 'error';
        }
        if (in_array($event, [
            'authorize.started',
            'authorize.client_resolved',
            'authorize.login',
            'authorize.consent_shown',
            'authorize.redirect_sent',
            'token.request_received',
            'token.validation_passed',
        ], true)) {
            return 'in_progress';
        }
        if (in_array($event, [
            'authorize.approved',
            'authorize.code_issued',
            'authorize.repeated',
            'token.issued',
            'token.refreshed',
            'cimd.loaded',
        ], true)) {
            return 'ok';
        }
        if (is_string($result)
            && (in_array($result, ['ok', 'success'], true) || str_contains($result, 'approved'))) {
            return 'ok';
        }

        return 'error';
    }

    /**
     * Журнал MCP-запросов: объёмы, результаты, последние сбои.
     *
     * @return array<string, mixed>
     */
    public function mcpDiagnostics(): array
    {
        try {
            $total = (int) DB::table('mcp_request_logs')->count();
            $byResult = DB::table('mcp_request_logs')
                ->select('result', DB::raw('count(*) as total'))
                ->groupBy('result')
                ->pluck('total', 'result')
                ->all();
            $lastFailures = DB::table('mcp_request_logs')
                ->where('result', '!=', 'ok')
                ->orderByDesc('created_at')
                ->limit(5)
                ->get(['route', 'method', 'status', 'duration_ms', 'created_at'])
                ->toArray();
        } catch (\Throwable) {
            return ['available' => false, 'note' => 'Журнал MCP-запросов недоступен (таблица mcp_request_logs отсутствует).'];
        }

        return [
            'available' => true,
            'total_requests' => $total,
            'by_result' => $byResult,
            'last_failures' => array_map(static fn ($row): array => (array) $row, $lastFailures),
            'note' => 'IP и user-agent хранятся и отдаются только в виде хэшей.',
        ];
    }

    /**
     * Группировка повторяющихся ошибок по безопасному сообщению.
     *
     * @return array<string, mixed>
     */
    public function errorStatistics(int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        $result = $this->logs->read(null, ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'], null, 300);
        $entries = $result['entries'] ?? [];

        $groups = [];
        foreach ($entries as $entry) {
            $message = (string) ($entry['message'] ?? '');
            $key = (string) $entry['level'] . '|' . $message;
            $groups[$key] = [
                'level' => (string) ($entry['level'] ?? ''),
                'message' => mb_substr($message, 0, 400),
                'count' => ($groups[$key]['count'] ?? 0) + 1,
                'last_seen' => (string) ($entry['date'] ?? ''),
            ];
        }
        usort($groups, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return [
            'groups' => array_slice(array_values($groups), 0, $limit),
            'scanned_entries' => count($entries),
            'total_groups' => count($groups),
        ];
    }

    /**
     * Поиск ошибок по подстроке, уровню и периоду (обы обезличенное сообщение).
     *
     * @return array<string, mixed>
     */
    public function searchErrors(?string $query = null, ?string $level = null, int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        $levels = $level !== null && in_array(strtoupper($level), LogReader::LEVELS, true)
            ? [strtoupper($level)]
            : [];
        $result = $this->logs->read(null, $levels, $query, $limit);
        if ($result === null) {
            return ['available' => false];
        }

        return [
            'available' => true,
            'query' => $query,
            'level' => $level,
            'entries' => array_map(function (array $entry): array {
                return [
                    'date' => (string) ($entry['date'] ?? ''),
                    'level' => (string) ($entry['level'] ?? ''),
                    'message' => (string) ($entry['message'] ?? ''),
                ];
            }, $result['entries']),
            'matched' => $result['matched'],
            'note' => 'Стектейсы и контекст исключены.',
        ];
    }

    /**
     * Возможности тестирования: сценарии и состояние sandbox-окружения.
     *
     * @return array<string, mixed>
     */
    public function testCapabilities(): array
    {
        $sandbox = app(\Nabilet\Modules\QA\Services\TestRunner::class)->sandboxEnvironment();

        return [
            'scenarios' => TestScenarioRegistry::all(),
            'diagnostics_mode' => TestScenarioRegistry::ids(TestScenarioRegistry::MODE_DIAGNOSTICS),
            'sandbox_mode' => TestScenarioRegistry::ids(TestScenarioRegistry::MODE_SANDBOX),
            'sandbox' => $sandbox,
            'note' => 'Сценарии с изменением данных доступны только в sandbox-окружении.',
        ];
    }

    /**
     * Единый структурированный диагностический отчёт.
     *
     * @return array<string, mixed>
     */
    public function systemDiagnosticReport(): array
    {
        $status = $this->systemStatus();
        $db = $this->databaseStatus();
        $cron = $this->cronStatus();
        $queue = $this->queueStatus();
        $backup = $this->backupStatus();
        $errors = $this->recentErrors(5);

        $problems = [];
        if (($status['status'] ?? '') !== HealthProbe::OK) {
            $problems[] = 'SYSTEM_STATUS_DEGRADED';
        }
        if (! ($db['reachable'] ?? false)) {
            $problems[] = 'DATABASE_UNREACHABLE';
        }
        if (($db['pending_migrations'] ?? 0) > 0) {
            $problems[] = 'PENDING_MIGRATIONS';
        }
        if (! ($cron['heartbeat_fresh'] ?? false)) {
            $problems[] = 'SCHEDULER_STALE';
        }
        if ((($backup['status'] ?? '') === 'error')) {
            $problems[] = 'BACKUP_MISSING';
        }
        if ($errors['matched'] > 0) {
            $problems[] = 'RECENT_ERRORS';
        }

        return [
            'checked_at' => now()->toIso8601String(),
            'ok' => $problems === [],
            'problems' => $problems,
            'version' => $this->applicationVersion(),
            'commit_sha' => $this->releaseIdentity()['commit_sha'],
            'release' => $this->releaseIdentity(),
            'system' => $status,
            'database' => $db,
            'migrations' => $this->migrationStatus(),
            'storage' => $this->storageStatus(),
            'cron' => $cron,
            'scheduler' => $this->schedulerStatus(),
            'queue' => $queue,
            'backups' => $backup,
            'updates' => $this->updateStatus(),
            'oauth' => $this->oauthDiagnostics(),
            'mcp' => $this->mcpDiagnostics(),
            'tests' => $this->testCapabilities(),
            'recent_errors' => $errors,
            'note' => 'Отчёт обезличен: секреты, токены и персональные данные исключены.',
        ];
    }

    /**
     * Список локальных копий для агента: имена, размеры, даты, тип.
     * Содержимое, хэши и любые данные из архивов не раскрываются.
     *
     * @return array<string, mixed>
     */
    public function backupList(int $limit): array
    {
        $limit = max(1, min(50, $limit));
        $dir = storage_path('app/backups');

        if (! is_dir($dir)) {
            return ['available' => true, 'count' => 0, 'items' => []];
        }

        $items = [];
        foreach (glob($dir . '/*') ?: [] as $path) {
            if (! is_file($path) || str_ends_with($path, '.part') || str_ends_with($path, '.tmp')) {
                continue;
            }
            $name = basename($path);
            $items[] = [
                'name' => $name,
                'size' => (int) filesize($path),
                'modified_at' => date('c', (int) filemtime($path)),
                'type' => $this->backupTypeByName($name),
                'encrypted' => str_ends_with(strtolower($name), '.enc'),
            ];
        }

        usort($items, static fn (array $a, array $b): int => strcmp($b['modified_at'], $a['modified_at']));

        return [
            'available' => true,
            'count' => count($items),
            'items' => array_slice($items, 0, $limit),
        ];
    }

    /** Статус последнего восстановления (даты, без содержимого).
     * @return array<string, mixed>
     */
    public function lastRestore(): array
    {
        try {
            $restore = app(\Nabilet\Modules\Backups\Services\BackupRestoreStatus::class)->read();

            return [
                'available' => true,
                'state' => $restore['state'] ?? null,
                'file' => isset($restore['file']) ? (string) $restore['file'] : null,
                'target' => $restore['target'] ?? null,
                'started_at' => $restore['started_at'] ?? null,
                'finished_at' => $restore['finished_at'] ?? null,
                'error' => isset($restore['error']) ? $this->anonymizeError((string) $restore['error']) : null,
                'next_action' => isset($restore['next_action'])
                    ? $this->anonymizeError((string) $restore['next_action']) : null,
            ];
        } catch (\Throwable) {
            return ['available' => false];
        }
    }

    /**
     * План восстановления из конкретной локальной копии. Это только ПЛАН:
     * агент не запускает восстановление. Человек подтверждает операцию в
     * админке (`confirm_in_admin_url`), потому что восстановление необратимо
     * заменяет данные.
     *
     * @return array<string, mixed>
     */
    public function restorePlan(string $file, string $target): array
    {
        $file = basename($file);
        if ($file === '' || preg_match('/^[A-Za-z0-9._-]+$/', $file) !== 1) {
            return ['ok' => false, 'error_message' => 'Некорректное имя файла резервной копии.'];
        }

        if (! in_array($target, ['full', 'database', 'files'], true)) {
            return ['ok' => false, 'error_message' => 'Цель должна быть full, database или files.'];
        }

        try {
            $details = app(\Nabilet\Modules\Backups\Services\BackupRestoreService::class)->details($file);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error_message' => mb_substr($e->getMessage(), 0, 300)];
        }

        $targets = $details['targets'];
        if (! in_array($target, $targets, true)) {
            return [
                'ok' => false,
                'file' => $details['file'],
                'error_message' => 'Копия не поддерживает выбранную цель.',
                'available_targets' => $targets,
            ];
        }

        $checks = [];
        foreach ($details['checks'] as $check) {
            $checks[] = [
                'name' => $check['name'],
                'ok' => $check['ok'],
                'detail' => $check['detail'],
            ];
        }

        return [
            'ok' => $details['ok'],
            'file' => $details['file'],
            'type' => $details['type'],
            'target' => $target,
            'encrypted' => str_ends_with(strtolower($file), '.enc'),
            'checks' => $checks,
            'requires_human_confirmation' => true,
            'confirm_in_admin_url' => '/admin/backups?restore=' . rawurlencode($details['file']) . '&target=' . $target,
            'steps' => [
                'Проверка целостности и расшифровка (уже выполнены для плана).',
                'Включение режима обслуживания и остановка фоновых задач.',
                'Создание страховочной копии текущего состояния.',
                'Замена выбранных данных (база и/или файлы).',
                'Проверка БД/файлов и сверка коммерческих данных.',
                'Выключение обслуживания и отчёт.',
            ],
            'warnings' => [
                'Восстановление заменяет данные, созданные после даты копии.',
                'Идентификаторы заказов, билетов и организаций не меняются.',
                'Операцию запускает человек в админке; агент её не выполняет.',
            ],
        ];
    }

    private function backupTypeByName(string $name): string
    {
        $base = str_ends_with(strtolower($name), '.enc') ? substr($name, 0, -4) : $name;
        if (str_starts_with($base, 'db_')) {
            return 'database';
        }
        if (str_starts_with($base, 'full_')) {
            return 'full';
        }
        if (str_starts_with($base, 'files_')) {
            return 'files';
        }
        if (str_ends_with(strtolower($base), '.sql')) {
            return 'database';
        }

        return 'unknown';
    }

    /** @return array<string, mixed> */
    public function updateStatus(): array
    {
        try {
            $row = DB::table('system_updates')
                ->orderByDesc('id')
                ->limit(1)
                ->first([
                    'from_version', 'to_version', 'source', 'status', 'step',
                    'backup_status', 'started_at', 'finished_at', 'created_at',
                ]);
        } catch (\Throwable) {
            return ['available' => false, 'note' => 'Таблица обновлений недоступна.'];
        }

        $diagnostics = ['available' => false];
        try {
            $diagnostics = app(\Nabilet\Modules\Updater\Services\UpdateOrchestrator::class)->diagnostics();
        } catch (\Throwable) {
            // Диагностика зависаний не должна ронять общий отчёт.
        }

        return [
            'available' => true,
            'latest' => $row === null ? null : (array) $row,
            'cron_heartbeat_fresh' => $this->updateStorage->heartbeatFresh(180),
            'diagnostics' => $diagnostics,
        ];
    }

    /** @param mixed $user @return array<string, mixed> */
    public function apiCapabilities(mixed $user = null): array
    {
        $serverCaps = array_keys(\Nabilet\Modules\Agent\Support\AgentCapabilities::labels());
        $userCaps = [];
        if (is_object($user)) {
            foreach ($serverCaps as $cap) {
                if (\Nabilet\Modules\Agent\Support\AgentCapabilities::has($user, $cap)) {
                    $userCaps[] = $cap;
                }
            }
        }
        $missing = array_values(array_diff($serverCaps, $userCaps));

        return [
            'transport' => 'Streamable HTTP',
            'endpoint' => '/mcp',
            'model' => 'two-phase (prepare → human approval → confirm)',
            'tool_groups' => [
                'diagnostics' => 'read-only, агент видит состояние без секретов',
                'content' => 'подготовка изменений; применяет человек',
                'testing' => 'только read-only проверки',
            ],
            'capabilities' => $serverCaps,
            'server_supported_capabilities' => $serverCaps,
            'server_capabilities' => $serverCaps,
            'supported_capabilities' => $serverCaps,
            'user_granted_capabilities' => $userCaps,
            'user_capabilities' => $userCaps,
            'granted_capabilities' => $userCaps,
            'effective_capabilities' => $userCaps,
            'missing_capabilities' => $missing,
            'denied' => [
                'произвольный SQL',
                'исполнение PHP и shell',
                'чтение .env',
                'произвольная запись файлов',
                'платежные ключи, пароли, QR-секреты',
                'полный экспорт персональных данных',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function installationReport(): array
    {
        return [
            'application' => $this->applicationVersion(),
            'requirements' => $this->systemRequirements(),
            'status' => $this->systemStatus(),
            'database' => $this->databaseStatus(),
            'cron' => $this->cronStatus(),
            'queue' => $this->queueStatus(),
            'modules' => ['registered' => $this->moduleStatus()['registered'], 'loadable' => $this->moduleStatus()['loadable']],
            'integrations' => $this->integrationStatus(),
            'backups' => $this->backupStatus(),
            'updates' => $this->updateStatus(),
            'generated_at' => now()->toIso8601String(),
            'note' => 'Отчёт обезличен: пароли, токены и персональные данные исключены.',
        ];
    }

    /** @return array<string, mixed> */
    public function readonlySelfcheck(): array
    {
        $status = $this->systemStatus();
        $database = $this->databaseStatus();
        $cron = $this->cronStatus();
        $problems = [];

        if (($status['status'] ?? '') !== HealthProbe::OK) {
            $problems[] = 'Состояние систем: ' . (string) $status['status'];
        }
        if (($database['pending_migrations'] ?? 0) > 0) {
            $problems[] = 'Есть неприменённые миграции: выполните php artisan migrate --force.';
        }
        if (! ($cron['heartbeat_fresh'] ?? false)) {
            $problems[] = 'Планировщик не запускался: проверьте cron.';
        }
        if ((($status['last_backup'] ?? [])['status'] ?? '') === 'error') {
            $problems[] = 'Свежей резервной копии нет: проверьте backup:run.';
        }

        return [
            'ok' => $problems === [],
            'problems' => $problems,
            'status' => $status['status'] ?? 'unknown',
            'checked_at' => now()->toIso8601String(),
            'note' => 'Проверка только читает состояние: алерты и уведомления не отправляются.',
        ];
    }

    /** @return array<string, mixed> */
    public function routeStatus(): array
    {
        $routes = Route::getRoutes();
        $critical = [
            'GET /api/v1/health',
            'POST /mcp',
            'GET /',
            'GET /install',
        ];
        $present = [];
        foreach ($critical as $candidate) {
            [$method, $uri] = explode(' ', $candidate, 2);
            try {
                $routes->match(\Illuminate\Http\Request::create('/' . ltrim($uri, '/'), $method));
                $found = true;
            } catch (\Throwable) {
                // NotFoundHttpException / MethodNotAllowedHttpException: маршрута нет.
                $found = false;
            }
            // Список записей вместо карты с ключами "GET /api/v1/health":
            // клиентские path-выражения не умеют точки и слеши в ключах.
            $present[] = ['method' => $method, 'uri' => ltrim($uri, '/'), 'present' => $found];
        }

        return [
            'routes_total' => count($routes->getRoutes()),
            'critical' => $present,
            'note' => 'Проверяется наличие маршрутов в реестре, а не их HTTP-вызов.',
        ];
    }

    private function countTable(string $table): int
    {
        try {
            return DB::table($table)->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function heartbeatAge(): ?int
    {
        $path = $this->updateStorage->heartbeatFile();
        if (! is_file($path)) {
            return null;
        }
        $mtime = @filemtime($path);

        return $mtime === false ? null : time() - $mtime;
    }
}
