<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Services;

use Illuminate\Support\Facades\DB;
use Nabilet\Modules\Agent\Support\AgentScope;
use Nabilet\Modules\Tickets\Domain\TicketTemplateConfig;
use Nabilet\Modules\Venues\Halls\Services\HallService;

/**
 * Read-only контентные срезы и валидаторы для MCP-агента.
 *
 * Правила скоупа и маскирования живут здесь, а не в тринадцати инструментах:
 * агент видит только организации владельца токена и никогда не получает
 * шифротекст/секреты из настроек. Валидация схемы и шаблона билета не
 * дублирует правила приложения — она вызывает те же владельцев.
 */
final class AgentContentService
{
    public function __construct(private readonly HallService $halls)
    {
    }

    /** @return array<string, mixed> */
    public function searchPages(?object $user, ?string $query, int $limit): array
    {
        $needle = $this->needle($query);

        return $this->scoped(function (array $orgIds) use ($needle, $limit): array {
            $rows = DB::table('pages')
                ->whereIn('organization_id', $orgIds)
                ->when($needle !== '', fn ($q) => $q->where(fn ($w) => $w
                    ->where('title', 'like', '%' . $needle . '%')
                    ->orWhere('slug', 'like', '%' . $needle . '%')))
                ->orderByDesc('updated_at')
                ->limit($this->limit($limit))
                ->get(['public_id', 'title', 'slug', 'status', 'updated_at']);

            return ['pages' => $rows->map(static fn (object $r): array => [
                'public_id' => (string) $r->public_id,
                'title' => (string) $r->title,
                'slug' => (string) $r->slug,
                'status' => (string) $r->status,
                'updated_at' => (string) $r->updated_at,
            ])->all()];
        }, $user);
    }

    /** @return array<string, mixed> */
    public function getPage(?object $user, string $publicId): array
    {
        return $this->scoped(function (array $orgIds) use ($publicId): array {
            $row = DB::table('pages')
                ->whereIn('organization_id', $orgIds)
                ->where('public_id', $publicId)
                ->first();
            if ($row === null) {
                return ['found' => false];
            }

            $seo = DB::table('seo_meta')
                ->where('entity_type', 'page')
                ->where('entity_id', (int) $row->id)
                ->get(['locale', 'title', 'description', 'canonical_url', 'og_title', 'og_image'])
                ->map(static fn (object $s): array => [
                    'locale' => (string) $s->locale,
                    'title' => $s->title,
                    'description' => $s->description,
                    'canonical_url' => $s->canonical_url,
                    'og_title' => $s->og_title,
                    'og_image' => $s->og_image,
                ])->all();

            return [
                'found' => true,
                'page' => [
                    'public_id' => (string) $row->public_id,
                    'title' => (string) $row->title,
                    'slug' => (string) $row->slug,
                    'status' => (string) $row->status,
                    'content' => (string) ($row->content ?? ''),
                    'published_at' => $row->published_at,
                ],
                'seo' => $seo,
            ];
        }, $user);
    }

    /** @return array<string, mixed> */
    public function searchMedia(?object $user, ?string $query, int $limit): array
    {
        $needle = $this->needle($query);

        return $this->scoped(function (array $orgIds) use ($needle, $limit): array {
            $rows = DB::table('media_assets')
                ->whereNull('deleted_at')
                ->whereIn('organization_id', $orgIds)
                ->when($needle !== '', fn ($q) => $q->where(fn ($w) => $w
                    ->where('filename', 'like', '%' . $needle . '%')
                    ->orWhere('title', 'like', '%' . $needle . '%')))
                ->orderByDesc('created_at')
                ->limit($this->limit($limit))
                ->get(['public_id', 'filename', 'mime_type', 'size_bytes', 'width', 'height', 'title', 'alt_text']);

            return ['media' => $rows->map(static fn (object $r): array => [
                'public_id' => (string) $r->public_id,
                'filename' => (string) $r->filename,
                'mime_type' => (string) $r->mime_type,
                'size_bytes' => (int) $r->size_bytes,
                'width' => $r->width,
                'height' => $r->height,
                'title' => $r->title,
                'alt_text' => $r->alt_text,
            ])->all()];
        }, $user);
    }

    /** @return array<string, mixed> */
    public function getSiteSettings(?object $user): array
    {
        return $this->scoped(function (array $orgIds): array {
            $config = $this->storefrontConfig($orgIds);

            return [
                'settings' => $this->mask($config),
                'note' => 'Ключи с password/token/secret/key заменены на ***.',
            ];
        }, $user);
    }

    /** @return array<string, mixed> */
    public function getThemeSettings(?object $user): array
    {
        return $this->scoped(function (array $orgIds): array {
            $config = $this->storefrontConfig($orgIds);
            $theme = [];
            foreach ($config as $key => $value) {
                if (is_string($key) && str_starts_with($key, 'theme')) {
                    $theme[$key] = $value;
                }
            }

            return [
                'theme' => $this->mask($theme),
                'note' => 'Показываются только ключи с префиксом theme; секреты замаскированы.',
            ];
        }, $user);
    }

    /** @return array<string, mixed> */
    public function getSeoReport(?object $user): array
    {
        return $this->scoped(function (array $orgIds): array {
            $pages = DB::table('pages')->whereIn('organization_id', $orgIds)->get(['id', 'status']);
            $pageIds = $pages->pluck('id')->all();
            $meta = $pageIds === []
                ? collect()
                : DB::table('seo_meta')->where('entity_type', 'page')->whereIn('entity_id', $pageIds)
                    ->get(['entity_id', 'description', 'canonical_url', 'og_image']);

            $withDescription = $meta->filter(static fn (object $m): bool => trim((string) ($m->description ?? '')) !== '')->count();
            $withCanonical = $meta->filter(static fn (object $m): bool => trim((string) ($m->canonical_url ?? '')) !== '')->count();
            $withOg = $meta->filter(static fn (object $m): bool => trim((string) ($m->og_image ?? '')) !== '')->count();

            if (count($pageIds) === 0) {
                return [
                    'status' => 'no_data',
                    'pages_total' => 0,
                    'pages_published' => 0,
                    'seo_rows' => 0,
                    'with_description' => 0,
                    'with_canonical' => 0,
                    'with_og_image' => 0,
                    'coverage_percent' => 0,
                    'message' => 'Нет страниц для SEO-анализа',
                    'hint' => 'Нет страниц для SEO-анализа',
                ];
            }

            $total = count($pageIds);

            return [
                'status' => 'ok',
                'pages_total' => count($pageIds),
                'pages_published' => $pages->filter(static fn (object $p): bool => (string) $p->status === 'published')->count(),
                'seo_rows' => $meta->count(),
                'with_description' => $withDescription,
                'with_canonical' => $withCanonical,
                'with_og_image' => $withOg,
                'coverage_percent' => round($withDescription / $total * 100, 1),
                'hint' => $withDescription < count($pageIds)
                    ? 'Части страниц без SEO-описания: проверьте карточки в админке.'
                    : 'Описания заполнены у всех страниц.',
            ];
        }, $user);
    }

    /** @return array<string, mixed> */
    public function searchVenues(?object $user, ?string $query, int $limit): array
    {
        $needle = $this->needle($query);

        return $this->scoped(function (array $orgIds) use ($needle, $limit): array {
            $rows = DB::table('venues')
                ->whereIn('organization_id', $orgIds)
                ->when($needle !== '', fn ($q) => $q->where(fn ($w) => $w
                    ->where('name', 'like', '%' . $needle . '%')
                    ->orWhere('city', 'like', '%' . $needle . '%')
                    ->orWhere('slug', 'like', '%' . $needle . '%')))
                ->orderBy('name')
                ->limit($this->limit($limit))
                ->get(['public_id', 'name', 'slug', 'city', 'address', 'status']);

            return ['venues' => $rows->map(static fn (object $r): array => [
                'public_id' => (string) $r->public_id,
                'name' => (string) $r->name,
                'slug' => (string) $r->slug,
                'city' => $r->city,
                'address' => $r->address,
                'status' => (string) $r->status,
            ])->all()];
        }, $user);
    }

    /** @return array<string, mixed> */
    public function searchHalls(?object $user, ?string $query, int $limit): array
    {
        $needle = $this->needle($query);

        return $this->scoped(function (array $orgIds) use ($needle, $limit): array {
            $rows = DB::table('halls')
                ->join('venues', 'venues.id', '=', 'halls.venue_id')
                ->whereIn('venues.organization_id', $orgIds)
                ->when($needle !== '', fn ($q) => $q->where('halls.name', 'like', '%' . $needle . '%'))
                ->orderBy('halls.name')
                ->limit($this->limit($limit))
                ->get(['halls.public_id', 'halls.name', 'halls.capacity', 'halls.width', 'halls.height', 'halls.status', 'venues.public_id as venue_public_id']);

            return ['halls' => $rows->map(static fn (object $r): array => [
                'public_id' => (string) $r->public_id,
                'name' => (string) $r->name,
                'capacity' => $r->capacity,
                'width' => $r->width,
                'height' => $r->height,
                'status' => (string) $r->status,
                'venue_public_id' => (string) $r->venue_public_id,
            ])->all()];
        }, $user);
    }

    /** @param mixed $hallIdentifier Числовой ID или публичный public_id зала из search_halls. @return array<string, mixed> */
    public function getHallSchema(?object $user, mixed $hallIdentifier): array
    {
        return $this->scoped(function (array $orgIds) use ($hallIdentifier): array {
            $base = DB::table('halls')
                ->join('venues', 'venues.id', '=', 'halls.venue_id')
                ->whereIn('venues.organization_id', $orgIds);

            $row = null;
            if (is_string($hallIdentifier)) {
                $row = (clone $base)->where('halls.public_id', $hallIdentifier)
                    ->first(['halls.id', 'halls.public_id', 'halls.name', 'halls.capacity']);
            }
            if ($row === null && (is_int($hallIdentifier) || (is_string($hallIdentifier) && ctype_digit($hallIdentifier)))) {
                $row = (clone $base)->where('halls.id', (int) $hallIdentifier)
                    ->first(['halls.id', 'halls.public_id', 'halls.name', 'halls.capacity']);
            }
            if ($row === null) {
                return ['found' => false];
            }

            $hallId = (int) $row->id;
            $hallPublicId = (string) $row->public_id;

            $version = DB::table('hall_schema_versions')
                ->where('hall_id', $hallId)
                ->where('status', 'published')
                ->orderByDesc('version')
                ->first(['version', 'public_id', 'schema_json', 'width', 'height', 'published_at']);
            if ($version === null) {
                return ['found' => true, 'hall_id' => $hallId, 'hall_public_id' => $hallPublicId, 'public_id' => $hallPublicId, 'published_version' => null,
                    'hint' => 'Опубликованной версии схемы нет.'];
            }

            $decoded = json_decode((string) $version->schema_json, true);

            return [
                'found' => true,
                'hall_id' => $hallId,
                'hall_public_id' => $hallPublicId,
                'public_id' => $hallPublicId,
                'hall_name' => (string) $row->name,
                'published_version' => [
                    'version' => (int) $version->version,
                    'public_id' => (string) $version->public_id,
                    'width' => $version->width,
                    'height' => $version->height,
                    'published_at' => $version->published_at,
                    'schema' => is_array($decoded) ? $decoded : [],
                ],
            ];
        }, $user);
    }

    /** @param array<string, mixed> $schema @return array<string, mixed> */
    public function validateHallSchema(array $schema): array
    {
        return $this->halls->validateForAgent($schema);
    }

    /** @param mixed $user @param array<string, mixed> $event @return array<string, mixed> */
    public function validateEvent(mixed $user = null, array $event = []): array
    {
        if (is_array($user) && $event === []) {
            // Обратная совместимость: validateEvent(array $event)
            $event = $user;
            $user = null;
        }

        // Fail-closed: resolve scope first; no orgs => reject.
        $scope = \Nabilet\Modules\Agent\Support\AgentScope::resolve(is_object($user) ? $user : null);
        if ($scope === null) {
            return ['valid' => false, 'errors' => ['organization_id' => ['Токен не привязан ни к одной организации.']], 'message' => 'Мероприятие не прошло проверку.'];
        }
        $orgIds = $scope->organizationIds;

        $validator = validator($event, [
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'venue_id' => ['nullable'],
            'venue_public_id' => ['nullable', 'string', 'max:64'],
            'schema_version_id' => ['nullable'],
            'schema_version_public_id' => ['nullable', 'string', 'max:64'],
            'age_limit' => ['nullable', 'string', 'max:16'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'min_price' => ['nullable', 'integer', 'min:0'],
            'max_price' => ['nullable', 'integer', 'min:0'],
        ]);

        $errors = [];
        if ($validator->fails()) {
            $errors = $validator->errors()->toArray();
        }

        // IANA timezone check (not just DateTimeZone constructibility).
        if (isset($event['timezone']) && $event['timezone'] !== null && trim((string) $event['timezone']) !== '') {
            if (! in_array((string) $event['timezone'], \DateTimeZone::listIdentifiers(), true)) {
                $errors['timezone'] = array_merge($errors['timezone'] ?? [], ['Некорректный часовой пояс IANA.']);
            }
        }

        // Determine draft/partial mode: missing venue/schema allowed.
        $draft = false;
        if (! empty($event['draft']) || ! empty($event['partial'])) {
            $draft = true;
        }
        if (isset($event['mode']) && in_array((string) $event['mode'], ['draft', 'partial'], true)) {
            $draft = true;
        }

        // Resolve venue identifier (numeric or public_id) within org scope.
        $hasVenueId = array_key_exists('venue_id', $event) && $event['venue_id'] !== null && $event['venue_id'] !== '';
        $hasVenuePublicId = array_key_exists('venue_public_id', $event) && $event['venue_public_id'] !== null && $event['venue_public_id'] !== '';

        $venueRow = null;
        $venueResolvedId = null;
        $venueIdsResolved = [];

        // Bad types.
        foreach (['venue_id' => $hasVenueId, 'venue_public_id' => $hasVenuePublicId] as $key => $present) {
            if (! $present) {
                continue;
            }
            $val = $event[$key];
            if (is_bool($val) || is_array($val) || is_object($val)) {
                $errors[$key === 'venue_public_id' ? 'venue_id' : $key] = array_merge($errors['venue_id'] ?? [], ['Некорректный идентификатор площадки.']);
                // mark as processed by clearing presence
                if ($key === 'venue_id') { $hasVenueId = false; }
                else { $hasVenuePublicId = false; }
            }
        }

        $resolveVenueRow = function (mixed $identifier) use ($orgIds): ?object {
            if (is_int($identifier) || (is_string($identifier) && ctype_digit($identifier))) {
                return DB::table('venues')
                    ->whereIn('organization_id', $orgIds)
                    ->where('id', (int) $identifier)
                    ->first(['id', 'organization_id']);
            }
            return DB::table('venues')
                ->whereIn('organization_id', $orgIds)
                ->where('public_id', (string) $identifier)
                ->first(['id', 'organization_id']);
        };

        if ($hasVenueId) {
            $row = $resolveVenueRow($event['venue_id']);
            if ($row === null) {
                $errors['venue_id'] = array_merge($errors['venue_id'] ?? [], ['Площадка не найдена.']);
            } else {
                $venueIdsResolved[] = (int) $row->id;
                if ($venueRow === null) { $venueRow = $row; }
            }
        }
        if ($hasVenuePublicId) {
            $row = $resolveVenueRow($event['venue_public_id']);
            if ($row === null) {
                $errors['venue_id'] = array_merge($errors['venue_id'] ?? [], ['Площадка не найдена.']);
            } else {
                $venueIdsResolved[] = (int) $row->id;
                if ($venueRow === null) { $venueRow = $row; }
            }
        }
        if (count(array_unique($venueIdsResolved)) > 1) {
            $errors['venue_id'] = array_merge($errors['venue_id'] ?? [], ['Конфликтующие идентификаторы площадки.']);
        }
        if ($venueRow !== null) {
            $venueResolvedId = (int) $venueRow->id;
        }

        // Required venue for non-draft.
        if (! $draft && ! $hasVenueId && ! $hasVenuePublicId && ! isset($errors['venue_id'])) {
            $errors['venue_id'] = array_merge($errors['venue_id'] ?? [], ['Площадка обязательна.']);
        }

        // Resolve schema version identifier (numeric or public_id) within org scope.
        $hasSchemaId = array_key_exists('schema_version_id', $event) && $event['schema_version_id'] !== null && $event['schema_version_id'] !== '';
        $hasSchemaPublicId = array_key_exists('schema_version_public_id', $event) && $event['schema_version_public_id'] !== null && $event['schema_version_public_id'] !== '';

        foreach (['schema_version_id' => $hasSchemaId, 'schema_version_public_id' => $hasSchemaPublicId] as $key => $present) {
            if (! $present) {
                continue;
            }
            $val = $event[$key];
            if (is_bool($val) || is_array($val) || is_object($val)) {
                $errors['schema_version_id'] = array_merge($errors['schema_version_id'] ?? [], ['Некорректный идентификатор версии схемы.']);
                if ($key === 'schema_version_id') { $hasSchemaId = false; }
                else { $hasSchemaPublicId = false; }
            }
        }

        $schemaRow = null;
        $schemaIdsResolved = [];
        $resolveSchemaRow = function (mixed $identifier) use ($orgIds): ?object {
            if (is_int($identifier) || (is_string($identifier) && ctype_digit($identifier))) {
                return DB::table('hall_schema_versions')
                    ->whereIn('organization_id', $orgIds)
                    ->where('id', (int) $identifier)
                    ->first(['id', 'organization_id', 'hall_id', 'venue_id', 'status']);
            }
            return DB::table('hall_schema_versions')
                ->whereIn('organization_id', $orgIds)
                ->where('public_id', (string) $identifier)
                ->first(['id', 'organization_id', 'hall_id', 'venue_id', 'status']);
        };

        if ($hasSchemaId) {
            $row = $resolveSchemaRow($event['schema_version_id']);
            if ($row === null) {
                $errors['schema_version_id'] = array_merge($errors['schema_version_id'] ?? [], ['Версия схемы не найдена.']);
            } else {
                $schemaIdsResolved[] = (int) $row->id;
                if ($schemaRow === null) { $schemaRow = $row; }
            }
        }
        if ($hasSchemaPublicId) {
            $row = $resolveSchemaRow($event['schema_version_public_id']);
            if ($row === null) {
                $errors['schema_version_id'] = array_merge($errors['schema_version_id'] ?? [], ['Версия схемы не найдена.']);
            } else {
                $schemaIdsResolved[] = (int) $row->id;
                if ($schemaRow === null) { $schemaRow = $row; }
            }
        }
        if (count(array_unique($schemaIdsResolved)) > 1) {
            $errors['schema_version_id'] = array_merge($errors['schema_version_id'] ?? [], ['Конфликтующие идентификаторы версии схемы.']);
        }

        // Required schema for non-draft.
        if (! $draft && ! $hasSchemaId && ! $hasSchemaPublicId && ! isset($errors['schema_version_id'])) {
            $errors['schema_version_id'] = array_merge($errors['schema_version_id'] ?? [], ['Версия схемы обязательна.']);
        }

        if ($schemaRow !== null) {
            if ((string) $schemaRow->status !== 'published') {
                $errors['schema_version_id'] = array_merge($errors['schema_version_id'] ?? [], ['Использовать можно только опубликованную версию схемы.']);
            }
            if ($venueRow !== null) {
                // Venue and schema must belong to the same organization.
                if ((int) $schemaRow->organization_id !== (int) $venueRow->organization_id) {
                    $errors['schema_version_id'] = array_merge($errors['schema_version_id'] ?? [], ['Схема не принадлежит выбранной площадке.']);
                }

                $schemaHallId = $schemaRow->hall_id === null ? null : (int) $schemaRow->hall_id;
                $schemaVenueId = $schemaRow->venue_id === null ? null : (int) $schemaRow->venue_id;
                $belongs = false;
                if ($schemaVenueId !== null && $schemaVenueId === $venueResolvedId) {
                    $belongs = true;
                }
                if ($schemaHallId !== null && $schemaHallId === $venueResolvedId
                    && ($schemaVenueId === null || $schemaVenueId === $venueResolvedId)) {
                    $belongs = true;
                }
                if ($schemaHallId !== null && $schemaVenueId !== null && $schemaHallId !== $schemaVenueId) {
                    $belongs = false;
                }
                if (! $belongs) {
                    $errors['schema_version_id'] = array_merge($errors['schema_version_id'] ?? [], ['Схема не принадлежит выбранной площадке.']);
                }
            }
        }

        // Price constraints.
        if (isset($event['min_price'], $event['max_price']) && is_numeric($event['min_price']) && is_numeric($event['max_price'])) {
            if ((int) $event['min_price'] > (int) $event['max_price']) {
                $errors['max_price'] = array_merge($errors['max_price'] ?? [], ['Максимальная цена не может быть меньше минимальной.']);
            }
        }

        if ($errors !== []) {
            return ['valid' => false, 'errors' => $errors, 'message' => 'Мероприятие не прошло проверку.'];
        }

        return ['valid' => true, 'errors' => [], 'message' => 'Мероприятие прошло проверку.'];
    }

    /** @param array<string, mixed> $template @return array<string, mixed> */
    public function validateTicketTemplate(array $template): array
    {
        try {
            $canonical = TicketTemplateConfig::normalize($template);
            TicketTemplateConfig::validate($canonical);

            return ['valid' => true, 'errors' => [], 'message' => 'Шаблон билета корректен.', 'format' => $canonical['version'] ?? null];
        } catch (\Nabilet\Core\Errors\ValidationError $e) {
            return ['valid' => false, 'errors' => $e->errors, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            return ['valid' => false, 'errors' => [], 'message' => get_class($e) . ': не удалось нормализовать шаблон.'];
        }
    }

    /** @return array<string, mixed> */
    public function validatePaymentConfiguration(): array
    {
        $shop = trim((string) config('nabilet.payments.yookassa.shop_id', ''));
        $secret = trim((string) config('nabilet.payments.yookassa.secret_key', ''));
        $webhook = trim((string) config('nabilet.payments.yookassa.webhook_secret', ''));
        $providers = array_values((array) config('nabilet.payments.providers', []));
        $default = (string) config('nabilet.payments.default_provider', 'yookassa');
        $problems = [];

        if (! in_array('yookassa', $providers, true)) {
            $problems[] = 'ЮKassa не входит в список провайдеров.';
        }
        if (! in_array($default, $providers, true)) {
            $problems[] = 'Провайдер по умолчанию не включён в список.';
        }
        if ($shop === '' || $secret === '') {
            $problems[] = 'Не заданы Shop ID или секретный ключ ЮKassa.';
        }
        if ($webhook === '') {
            $problems[] = 'Не задан секрет вебхука: подпись входящих уведомлений проверить нельзя.';
        }

        return [
            'valid' => $problems === [],
            'problems' => $problems,
            'configured' => ['shop_id' => $shop !== '', 'secret_key' => $secret !== '', 'webhook_secret' => $webhook !== ''],
            'hint' => 'Проверка конфигурации не проверяет доступность API провайдера.',
        ];
    }

    /** @return array<string, mixed> */
    private function scoped(callable $callback, ?object $user): array
    {
        $scope = AgentScope::resolve($user);
        if ($scope === null) {
            return ['error_message' => 'Токен не привязан ни к одной организации.'];
        }

        /** @var array<string, mixed> $result */
        $result = $scope->run($callback);

        return $result;
    }

    /** @param array<int, int> $orgIds @return array<string, mixed> */
    private function storefrontConfig(array $orgIds): array
    {
        $row = DB::table('storefront_settings')
            ->whereIn('organization_id', $orgIds)
            ->orderByDesc('id')
            ->first(['config']);
        if ($row === null) {
            return [];
        }
        $decoded = json_decode((string) $row->config, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function needle(?string $query): string
    {
        return mb_substr(trim((string) $query), 0, 120);
    }

    private function limit(int $limit): int
    {
        return max(1, min(50, $limit));
    }

    /** @param mixed $value @return mixed */
    private function mask(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match('/(password|secret|token|api_?key|credential|authorization)/i', $key) === 1) {
                $out[$key] = '***';
                continue;
            }
            $out[$key] = $this->mask($item);
        }

        return $out;
    }
}
