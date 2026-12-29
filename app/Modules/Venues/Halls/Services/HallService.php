<?php

declare(strict_types=1);

namespace Nabilet\Modules\Venues\Halls\Services;

use Nabilet\Modules\Venues\Models\Hall;
use Nabilet\Modules\Venues\Models\HallSchemaVersion;
use Nabilet\Modules\Venues\Models\Venue;
use Nabilet\Modules\Venues\Domain\SchemaPrice;
use Nabilet\Core\Errors\ConflictError;
use Nabilet\Core\Errors\DomainRuleViolation;
use Nabilet\Core\Errors\NotFoundError;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Core\Tenancy\OrganizationContext;
use Nabilet\Modules\HallSchemas\Domain\SchemaVersion as DomainSchemaVersion;
use Nabilet\Modules\HallSchemas\Domain\SchemaVersionPolicy;
use Nabilet\Modules\HallSchemas\Domain\SchemaVersionState;
use Nabilet\Modules\HallSchemas\Domain\VersionDecision;
use Nabilet\Modules\Venues\Halls\Domain\HallGeometryValidator;
use Nabilet\Modules\Venues\Halls\Domain\SchemaPayloadNormalizer;
use Nabilet\Modules\Venues\Halls\Repositories\HallRepository;
use Illuminate\Support\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * P2 (архитектурный дуализм Policy): этот сервис использует ЕДИНСТВЕННУЮ
 * живую политику версий — `Nabilet\Modules\HallSchemas\Domain\SchemaVersionPolicy`
 * (словарь draft/published/archived, ТЗ §20/§46/§98), а сами статусы берёт из
 * `SchemaVersionState`, а не из литералов.
 *
 * Старый статический класс `Nabilet\Modules\Venues\Halls\Domain\SchemaVersionPolicy`
 * со словарём 'active' был мёртвой зависимостью (никем не вызывался) и наконец
 * удалён: в этом докблоке удаление было записано двумя коммитами раньше, чем
 * совершено. Файл лежал на месте, а его `STATE_ACTIVE = 'active'` описывал
 * состояние, которого в БД нет (`ck_schema_status` = draft/published/archived),
 * — то есть любой, кто нашёл бы класс по имени и воспользовался им, получил бы
 * машину состояний, которая не срабатывает никогда.
 */
class HallService
{
    /** Серверные ограничения схемы: защита от OOM и бесконечных редакторских сессий. */
    private const MAX_SECTORS = 200;
    private const MAX_SEATS = 20_000;
    private const MAX_STATIC_OBJECTS = 500;
    private const MAX_STANDING_CAPACITY = 10_000;
    private const MAX_CANVAS_DIMENSION = 20_000;
    private const MAX_OBJECT_SIZE = 20_000;
    /** Поддерживаемые версии контракта: строка редактора и число legacy-экспорта. */
    private const SUPPORTED_FORMAT_VERSIONS = ['1', '1.0', 1];

    public function __construct(
        protected HallRepository $repository,
        protected SchemaVersionPolicy $schemaPolicy
    ) {}

    /**
     * Eloquent-строка → доменный `SchemaVersion` (HallSchemas).
     *
     * Статусы в БД и в домене совпадают (ck_schema_status), поэтому конверсия
     * тривиальна; `hasPayload` — только «есть ли что публиковать», сам JSON
     * через домен не гоняется.
     */
    private function toDomain(HallSchemaVersion $version): DomainSchemaVersion
    {
        $payload = $version->schema_json ?? [];

        return new DomainSchemaVersion(
            (int) $version->id,
            (int) $version->hall_id,
            (int) $version->version,
            (string) $version->status,
            self::payloadHasSeats($payload),
            $version->published_at !== null
                ? \DateTimeImmutable::createFromInterface($version->published_at)
                : null,
        );
    }

    /**
     * Есть ли в схеме хоть одно продаваемое место/зона.
     *
     * Понимает оба формата payload (редакторский `sectors[].seats[]` и
     * БД-формат `sectors[].rows[].seats[]`), иначе легаси-схема прошла бы
     * проверку «пустоты» неверно.
     *
     * @param array<string, mixed>|null $payload
     */
    public static function payloadHasSeats(?array $payload): bool
    {
        if ($payload === null) {
            return false;
        }

        $sectors = $payload['sectors'] ?? [];
        if (is_array($sectors)) {
            foreach ($sectors as $sector) {
                if (!is_array($sector)) {
                    continue;
                }
                if (is_array($sector['seats'] ?? null) && count($sector['seats']) > 0) {
                    return true;
                }
                $rows = $sector['rows'] ?? [];
                if (!is_array($rows)) {
                    continue;
                }
                foreach ($rows as $row) {
                    if (is_array($row) && is_array($row['seats'] ?? null) && count($row['seats']) > 0) {
                        return true;
                    }
                }
            }
        }

        // Стоячие зоны продаются без рядов — схема с одной фан-зоной не
        // считается пустой.
        //
        // Столы (`kind: 'table'`) здесь СОЗНАТЕЛЬНО не считаются продаваемыми.
        // Раньше считались — и это расходилось и с `toInventoryFormat()`, и с
        // самой схемой БД: `ck_inventory_type CHECK (type IN ('seat','standing'))`
        // (database/migrations/2026_09_20_001000_add_check_constraints.php:54)
        // не допускает позицию инвентаря типа «стол», а `ck_inventory_target`
        // требует у каждой позиции либо `seat_id`, либо `standing_zone_id`.
        // В редакторе зала стол — тоже только прямоугольник-декорация: у него
        // нет ни вместимости, ни цены (HallEditorPage.vue, `createStaticAt`).
        // Из-за этой асимметрии зал «только со столами» проходил проверку
        // непустоты, публиковался — и генератор инвентаря создавал 0 позиций:
        // витрина показывала зал, в котором нечего купить. Теперь такой payload
        // отвергается как пустой (SCHEMA_EMPTY_PAYLOAD), fail-closed.
        $staticObjects = $payload['staticObjects'] ?? [];
        if (is_array($staticObjects)) {
            foreach ($staticObjects as $obj) {
                if (is_array($obj) && ($obj['kind'] ?? null) === 'standing'
                    && (int) ($obj['capacity'] ?? 0) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Доменное решение политики → HTTP-ошибка в конверте §66.
     *
     * Коды ошибки стабильны (фронт ветвится на `code`, не на текст):
     * empty_payload → SCHEMA_EMPTY_PAYLOAD (422), остальные → 409.
     */
    private function refuse(VersionDecision $decision, string $fallbackCode): never
    {
        $reason = (string) $decision->reason();

        [$code, $status] = match ($reason) {
            SchemaVersionPolicy::REASON_EMPTY_PAYLOAD => ['SCHEMA_EMPTY_PAYLOAD', 422],
            SchemaVersionPolicy::REASON_FROZEN => ['SCHEMA_VERSION_IMMUTABLE', 409],
            SchemaVersionPolicy::REASON_ANOTHER_VERSION_PUBLISHED => ['SCHEMA_VERSION_ALREADY_PUBLISHED', 409],
            default => [$fallbackCode, 409],
        };

        // Ветка 422 — ValidationError: (errors, message, context, errorCode).
        // Ветка 409 — ConflictError: (message, errorCode, context).
        // Код обязан доехать до клиента: `AppError` обещает ветвление по `code`.
        if ($status === 422) {
            throw new ValidationError(
                ['schema' => [$decision->message()]],
                $decision->message(),
                ['reason' => $reason],
                $code,
            );
        }

        throw new ConflictError($decision->message(), $code, ['reason' => $reason]);
    }

    public function createHall(array $data): Hall
    {
        // Площадка и зал — один объект (halls — VIEW над venues). Создавать
        // «второй зал» для существующей площадки нельзя: это только переименовывало
        // площадку. Настройка существующего зала делается через PUT /halls/{id}.
        if (! empty($data['venue_id'])) {
            throw new ValidationError([
                'venue_id' => ['Площадка уже имеет зал. Используйте редактирование зала, а не создание нового.'],
            ], 'Hall already exists for this venue');
        }

        // Зал — это площадка (halls заменён VIEW). Создаём площадку и
        // возвращаем совместимую модель зала с тем же id.
        $venue = \Nabilet\Modules\Venues\Models\Venue::query()->create([
            'public_id' => $data['public_id'] ?? (string) \Nabilet\Modules\Core\Support\PublicId::generate(),
            'organization_id' => $data['organization_id']
                ?? app(\Nabilet\Core\Tenancy\OrganizationContext::class)->id(),
            'name' => $data['name'],
            'slug' => \Illuminate\Support\Str::slug($data['name']) . '-' . \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6)),
            'description' => $data['description'] ?? null,
            'city' => $data['city'] ?? null,
            'address' => $data['address'] ?? null,
            'status' => $data['status'] ?? \Nabilet\Core\Support\PublicationStatus::ACTIVE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (new Hall())->forceFill([
            'id' => $venue->id,
            'public_id' => $venue->public_id,
            'venue_id' => $venue->id,
            'name' => $venue->name,
            'organization_id' => $venue->organization_id,
            'status' => $venue->status,
        ]);
    }

    public function updateHall(Hall $hall, array $data): Hall
    {
        return $this->repository->update($hall, $data);
    }

    public function deleteHall(Hall $hall): bool
    {
        return DB::transaction(function () use ($hall): bool {
            $lockedHall = Hall::query()->whereKey($hall->id)->lockForUpdate()->first();
            if ($lockedHall === null) {
                return false;
            }

            // Share the hall lock with publish/archive so this check cannot race
            // a lifecycle transition and then cascade-delete a newly frozen map.
            if ($lockedHall->schemaVersions()->whereIn('status', [SchemaVersionState::PUBLISHED, SchemaVersionState::ARCHIVED])->exists()) {
                throw new ConflictError(
                    'Нельзя удалить зал, пока у него есть опубликованные или архивные схемы.',
                    'HALL_HAS_FROZEN_SCHEMA_VERSIONS',
                );
            }

            // Зал — VIEW над площадкой: удаляем версии схемы и саму площадку
            // явно (внешнего ключа halls больше нет).
            HallSchemaVersion::query()
                ->where('venue_id', $lockedHall->venue_id)
                ->delete();

            return (bool) \Nabilet\Modules\Venues\Models\Venue::query()
                ->whereKey($lockedHall->venue_id)
                ->delete();
        });
    }

    /**
     * Read accessors.
     *
     * The controller used to call `$this->service->repository->...` directly.
     * `$repository` is protected, so every one of those calls was a fatal
     * "Cannot access protected property" — index() and show() returned 500 for
     * any hall. Reading through the service keeps the repository private and
     * gives one place to add scoping later.
     */
    /**
     * Залы площадки, адресуемой по `public_id`.
     *
     * Публичный идентификатор площадки, а не её BIGINT: путь приводится к int
     * до вызова контроллера, поэтому `GET /venues/1abc/halls` отдавал залы
     * площадки 1. Здесь площадка ищется строкой, мусор даёт 404.
     * В репозиторий уходит уже числовой FK — `halls.venue_id` им и является.
     */
    public function findByVenue(string $venuePublicId, int $limit = 15): LengthAwarePaginator
    {
        // Площадка — скоупнутая модель (тридцать девятая): гость каталога залов
        // без контекста — lookup в bypass по unguessable `public_id`.
        $venueId = app(OrganizationContext::class)->withoutScope(
            fn () => Venue::query()->where('public_id', $venuePublicId)->value('id')
        );

        if ($venueId === null) {
            throw new NotFoundError('Venue', $venuePublicId);
        }

        // Каталог залов на витрине вызывается гостем (`GET /venues/{id}/halls`
        // без auth): зал — скоупнутая модель, читаем в bypass. Выборку получает
        // lookup площадки по unguessable `public_id` — чужая площадка даёт 404.
        return app(OrganizationContext::class)->withoutScope(
            fn () => $this->repository->findByVenue((int) $venueId, $limit)
        );
    }

        /**
         * Все залы (для селекта в форме сеанса).
         */
        public function findAll(): LengthAwarePaginator
        {
            // Административная выборка для формы сеанса. Роут переведён под
            // `auth:api` + `admin` (I-3): обход скоупа здесь означал бы, что
            // admin организации A видит залы организации B. Контекст есть —
            // читаем через глобальный tenant scope.
            return $this->repository->paginate(100);
        }

    public function findByPublicId(string $publicId): ?Hall
    {
        // НЕ в bypass: метод общий для витрины и админки (update/destroy
        // резолвят зал тем же lookup'ом) — фильтр организации остаётся
        // живой изоляцией админских путей; витринные show/publishedSchema
        // делают собственный lookup в bypass в контроллере.
        return $this->repository->findByPublicId($publicId);
    }

    public function getSchemaVersions(Hall $hall): Collection
    {
        return $this->repository->getSchemaVersions($hall);
    }

    /**
     * Единственная опубликованная версия схемы зала (для публичной витрины, B10).
     *
     * Статус — из `SchemaVersionState`: `Hall::currentSchemaVersion()` ищет то
     * же самое через отношение, и два литерала в двух местах разошлись бы молча.
     *
     * Публичная схема для витрины мест читается гостем — в bypass.
     */
    public function getPublishedSchemaVersion(Hall $hall): ?HallSchemaVersion
    {
        return app(OrganizationContext::class)->withoutScope(
            fn () => HallSchemaVersion::query()
                ->where('hall_id', $hall->id)
                ->where('status', SchemaVersionState::PUBLISHED)
                ->orderByDesc('version')
                ->first()
        );
    }

    public function createSchemaDraft(Hall $hall, array $payload, int $userId, ?int $versionId = null, ?int $expectedRevision = null): HallSchemaVersion
    {
        return DB::transaction(function () use ($hall, $payload, $userId, $versionId, $expectedRevision) {
            $this->assertPayloadSize($payload);
            $this->validateSchemaPayload($payload);

            // Нормализация формы — ПОСЛЕ валидации и ПЕРЕД записью. Валидатор
            // работает с PHP-массивами (для него `rowPrices` — всегда массив),
            // а в БД поле-карта обязано лежать JSON-объектом: без этого пустая
            // карта цен по рядам сохранялась как `[]` и форма поля начинала
            // зависеть от данных (§54).
            $payload = SchemaPayloadNormalizer::normalize($payload);

            // Serialise draft creation, draft edits, publish and archive per hall.
            // This also closes the race where two first autosaves both see no draft.
            /** @var Hall|null $lockedHall */
            $lockedHall = Hall::query()->whereKey($hall->id)->lockForUpdate()->first();
            if ($lockedHall === null) {
                throw new NotFoundError('Hall', (string) $hall->public_id);
            }

            if ($versionId !== null) {
                /** @var HallSchemaVersion|null $target */
                $target = $lockedHall->schemaVersions()
                    ->where('id', $versionId)
                    ->lockForUpdate()
                    ->first();
                if ($target === null) {
                    throw new NotFoundError('HallSchemaVersion', (string) $versionId);
                }

                $editDecision = $this->schemaPolicy->canEditPayload($this->toDomain($target));
                if (!$editDecision->isAllowed()) {
                    $this->refuse($editDecision, 'SCHEMA_VERSION_NOT_DRAFT');
                }

                // Existing rows predate the revision column and remain NULL by
                // design (the migration must not backfill/alter their records).
                // Treat that legacy state as revision 1; the first edit becomes 2.
                $currentRevision = $target->revision === null ? 1 : (int) $target->revision;
                if ($expectedRevision === null || $currentRevision !== $expectedRevision) {
                    throw new ConflictError(
                        'Черновик изменён другим редактором. Перезагрузите схему перед сохранением.',
                        'SCHEMA_DRAFT_CONFLICT',
                        [
                            'version_id' => $target->id,
                            'expected_revision' => $expectedRevision,
                            'current_revision' => $currentRevision,
                        ],
                    );
                }

                $target->update([
                    'schema_json' => $payload,
                    'revision' => $currentRevision + 1,
                ]);

                return $target->fresh();
            }

            // A concurrent first save may have created a draft since this editor
            // loaded. Never overwrite it without the version id + revision token.
            $existingDraft = $lockedHall->schemaVersions()
                ->where('status', SchemaVersionState::DRAFT)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            if ($existingDraft !== null) {
                throw new ConflictError(
                    'Черновик уже создан другим редактором. Перезагрузите схему перед сохранением.',
                    'SCHEMA_DRAFT_CONFLICT',
                    ['version_id' => $existingDraft->id, 'current_revision' => $existingDraft->revision === null ? 1 : (int) $existingDraft->revision],
                );
            }

            return $this->repository->createSchemaVersion($lockedHall, $payload, SchemaVersionState::DRAFT);
        });
    }

    /**
     * Опубликовать черновик схемы зала.
     *
     * ПУБЛИЧНЫЙ API (B-scope): принимает internal-id версии и ОБЯЗАТЕЛЬНЫЙ
     * public_id зала, к которому версия должна принадлежать. Без проверки
     * принадлежности эндпоинт `/schema-versions/{id}/publish` позволял
     * опубликовать версию чужого зала, просто перебрав id (в админке id
     * автоинкрементные). Роут передаёт {publicId} из пути — то есть scope
     * задаётся залом, который оператор явно открыл.
     */
    public function publishSchemaVersion(int $versionId, int $userId, string $hallPublicId, ?int $expectedRevision = null): HallSchemaVersion
    {
        return DB::transaction(function () use ($versionId, $userId, $hallPublicId, $expectedRevision) {
            // Locking the hall serialises lifecycle transitions so two drafts
            // cannot both pass the one-published-version policy concurrently.
            $hall = Hall::query()
                ->where('public_id', $hallPublicId)
                ->lockForUpdate()
                ->first();
            if ($hall === null) {
                throw new NotFoundError('Hall', $hallPublicId);
            }

            $version = $hall->schemaVersions()
                ->where('id', $versionId)
                ->lockForUpdate()
                ->first();
            if ($version === null) {
                throw new NotFoundError('HallSchemaVersion', (string) $versionId);
            }

            $currentRevision = (int) ($version->revision ?? 1);
            if ($expectedRevision !== null && $expectedRevision !== $currentRevision) {
                throw new ConflictError(
                    'Черновик изменён другим редактором. Загрузите актуальную схему перед публикацией.',
                    'SCHEMA_DRAFT_CONFLICT',
                    ['expected_revision' => $expectedRevision, 'current_revision' => $currentRevision],
                );
            }

            $siblings = $hall->schemaVersions()->lockForUpdate()->get();
            $published = $siblings->filter(
                static fn (HallSchemaVersion $sibling): bool => $sibling->status === SchemaVersionState::PUBLISHED
            )->values();

            // Replacing the live map is one atomic lifecycle operation. Retire
            // the sole current publication through the domain archive policy,
            // then evaluate the candidate against the now-archived sibling set.
            // Corrupt state with multiple live maps is not repaired silently.
            if ($published->count() > 1) {
                throw new ConflictError(
                    'У зала уже несколько опубликованных версий. Исправьте состояние вручную.',
                    'SCHEMA_MULTIPLE_PUBLISHED_VERSIONS',
                );
            }
            if ($published->isNotEmpty()) {
                /** @var HallSchemaVersion $previouslyPublished */
                $previouslyPublished = $published->first();
                $archiveDecision = $this->schemaPolicy->canArchive($this->toDomain($previouslyPublished));
                if (!$archiveDecision->isAllowed()) {
                    $this->refuse($archiveDecision, 'SCHEMA_VERSION_NOT_PUBLISHED');
                }
                $previouslyPublished->update(['status' => SchemaVersionState::ARCHIVED]);
            }

            $siblings = $siblings
                ->map(function (HallSchemaVersion $sibling) use ($published): HallSchemaVersion {
                    if ($published->contains('id', $sibling->id)) {
                        $sibling->status = SchemaVersionState::ARCHIVED;
                    }
                    return $sibling;
                })
                ->map(fn (HallSchemaVersion $sibling): DomainSchemaVersion => $this->toDomain($sibling))
                ->all();

            $decision = $this->schemaPolicy->canPublish($this->toDomain($version), $siblings);
            if (!$decision->isAllowed()) {
                $this->refuse($decision, 'SCHEMA_VERSION_NOT_DRAFT');
            }

            // Публикация — более жёсткая граница: черновик может быть
            // незавершённым, но published-схема обязана укладываться в тот же
            // предельный размер, что и сохраняемый черновик. Неподтверждённые
            // standing-зоны (остаток Афиши/неизвестная цена) должны быть
            // подтверждены организатором до публикации.
            $this->assertPayloadSize($version->schema_json ?? []);
            $this->validateSchemaPayload($version->schema_json ?? [], true);

            return $this->repository->publishSchemaVersion($version);
        });
    }

    /** Archive a version only when it belongs to the scoped hall. */
    public function archiveSchemaVersion(int $versionId, string $hallPublicId): HallSchemaVersion
    {
        return DB::transaction(function () use ($versionId, $hallPublicId) {
            $hall = Hall::query()
                ->where('public_id', $hallPublicId)
                ->lockForUpdate()
                ->first();
            if ($hall === null) {
                throw new NotFoundError('Hall', $hallPublicId);
            }

            $version = $hall->schemaVersions()
                ->where('id', $versionId)
                ->lockForUpdate()
                ->first();
            if ($version === null) {
                throw new NotFoundError('HallSchemaVersion', (string) $versionId);
            }

            $decision = $this->schemaPolicy->canArchive($this->toDomain($version));
            if (!$decision->isAllowed()) {
                $this->refuse($decision, 'SCHEMA_VERSION_NOT_PUBLISHED');
            }

            $version->update(['status' => SchemaVersionState::ARCHIVED]);

            return $version->fresh();
        });
    }

    /**
     * Ограничение размера схемы на сервере (P2). Считаем сериализованный
     * JSON, а не «на глаз» по массиву: именно байты уходят в колонку.
     */
    protected function assertPayloadSize(array $payload): void
    {
        $maxBytes = (int) (config('nabilet.hall_schema.max_payload_bytes') ?? 2_000_000);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $size = $json === false ? PHP_INT_MAX : strlen($json);

        if ($size > $maxBytes) {
            throw new ValidationError([
                'payload' => [sprintf(
                    'Схема слишком большая: %.1f MB (максимум %.1f MB). Уменьшите фоновую картинку или удалите лишние сектора.',
                    $size / 1_048_576,
                    $maxBytes / 1_048_576,
                )],
            ], 'Hall schema payload too large');
        }
    }

    /**
     * Server-side schema validation (A7, ТЗ §49/§50).
     *
     * The editor validates prices before writing them to the model, but that
     * is UI sugar: curl with an admin token can post anything to the draft
     * endpoint. This is the real boundary. Prices are minor units (kopecks):
     * must be integers >= 1 — zero/negative/NaN/float/garbage are rejected.
     * Failures surface as ValidationError → 422 in the §66 envelope with a
     * per-field `details.fields` map, so the client can point at the sector.
     *
     * Empty payload (no sectors yet) is legal for drafts: the editor starts
     * from an empty canvas and autosaves before any sector exists. Full
     * structure checks still run on whatever IS present.
     *
     * @param array<string, mixed> $payload
     */
    /**
     * Read-only validation for the MCP agent. Delegates to the same private
     * rules the editor uses, so the agent can never approve a schema that the
     * application itself would reject (or vice versa).
     *
     * @param  array<string, mixed>  $payload
     * @return array{valid: bool, errors: array<string, mixed>, warnings: array<string, list<string>>, message: string}
     */
    public function validateForAgent(array $payload): array
    {
        $warnings = [];
        try {
            $this->validateSchemaPayload($payload, true, $warnings);

            return ['valid' => true, 'errors' => [], 'warnings' => $warnings, 'message' => 'Схема корректна.'];
        } catch (ValidationError $e) {
            return ['valid' => false, 'errors' => $e->errors, 'warnings' => $warnings, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<string>> $warnings неблокирующие предупреждения
     */
    protected function validateSchemaPayload(array $payload, bool $strict = false, array &$warnings = []): void
    {
        $errors = [];
        $problemObjects = [];

        // Версия контракта. Отсутствие поля — легаси-схема до версионирования
        // (её продолжаем принимать), но явно неподдерживаемая версия ломает
        // round-trip и обязана отвергаться с предсказуемым кодом.
        if (array_key_exists('version', $payload)
            && ! in_array($payload['version'], self::SUPPORTED_FORMAT_VERSIONS, true)) {
            $errors['version'] = ['Неподдерживаемая версия формата схемы. Ожидается "1.0".'];
            $problemObjects[] = ['id' => 'schema', 'field' => 'version'];
        }

        // Canvas dimensions, when present, must be sane positive integers.
        if (array_key_exists('canvas', $payload) && !is_array($payload['canvas'])) {
            $errors['canvas'] = ['canvas must be an object'];
        }
        $canvas = is_array($payload['canvas'] ?? null) ? $payload['canvas'] : [];
        foreach (['width', 'height'] as $dim) {
            if (array_key_exists($dim, $canvas)
                && (!$this->isPositiveInt($canvas[$dim]) || $canvas[$dim] > self::MAX_CANVAS_DIMENSION)) {
                $errors["canvas.$dim"] = ["canvas.$dim must be a positive integer no greater than " . self::MAX_CANVAS_DIMENSION];
                $problemObjects[] = ['id' => 'canvas', 'field' => "canvas.$dim"];
            }
        }

        // Принимаем любой объект с секторами (форматы редактора и импорта могут
        // отличаться: редактор — sectors[].seats, БД-формат — sectors[].rows[]).
        if (array_key_exists('sectors', $payload) && !is_array($payload['sectors'])) {
            $errors['sectors'] = ['sectors must be an array'];
        }
        $sectors = is_array($payload['sectors'] ?? null) ? $payload['sectors'] : [];

        if (count($sectors) > self::MAX_SECTORS) {
            $errors['sectors'] = ['Слишком много секторов: максимум ' . self::MAX_SECTORS . '.'];
            $problemObjects[] = ['id' => 'sectors', 'field' => 'sectors'];
        }

        $globalSeatIds = [];
        $totalSeats = 0;
        // Overlap is a property of the CANVAS, so seat positions must be
        // compared in canvas space across every sector of the schema.
        //
        // Редактор (HallEditorPage.vue) хранит координаты мест ЛОКАЛЬНО внутри
        // группы сектора (`Konva.Group({ x: sector.x, y: sector.y })`, места —
        // `seat.x/seat.y`), а смещение сектора — в `sector.x` / `sector.y`.
        // Проверка по «сырым» координатам сравнивала локальные системы разных
        // секторов: два сектора, разнесённых по холсту, имеют одинаковые
        // локальные координаты (обычно оба начинаются с (0,0)), и любой зал из
        // ≥2 секторов отвергался как «Seats must not overlap» — конструктор
        // залов не мог сохранить ни одну реальную конфигурацию.
        $positionBuckets = [];
        foreach ($sectors as $i => $sector) {
            if (!is_array($sector)) {
                $errors["sectors.$i"] = ['sector must be an object'];
                continue;
            }

            // Смещение группы сектора на холсте. Отсутствие x/y — легаси/импорт:
            // считаем, что места уже в координатах холста (offset 0).
            $sectorOffsetX = is_numeric($sector['x'] ?? null) ? (float) $sector['x'] : 0.0;
            $sectorOffsetY = is_numeric($sector['y'] ?? null) ? (float) $sector['y'] : 0.0;

            if (!isset($sector['name']) || !is_string($sector['name']) || trim($sector['name']) === '') {
                $errors["sectors.$i.name"] = ['Each sector must have a non-empty name'];
            }
            foreach (['seats', 'rows'] as $collectionKey) {
                if (array_key_exists($collectionKey, $sector) && !is_array($sector[$collectionKey])) {
                    $errors["sectors.$i.$collectionKey"] = ["$collectionKey must be an array"];
                }
            }

            // Редакторский формат: цена сектора в минорных единицах (§50).
            $sectorName = (string) ($sector['name'] ?? '(unnamed)');
            if (array_key_exists('priceMinor', $sector)) {
                $pm = $sector['priceMinor'];
                if ($pm !== null && !$this->isNonNegativeInt($pm)) {
                    $errors["sectors.$i.priceMinor"] = [
                        "Sector '{$sectorName}' priceMinor must be a non-negative integer number of kopecks",
                    ];
                }
            } elseif (array_key_exists('price', $sector)) {
                // Легаси-поле (сидеры/импорт): целые копейки, > 0.
                $p = $sector['price'];
                if ($p !== null && !$this->isNonNegativeInt($p)) {
                    $errors["sectors.$i.price"] = [
                        "Sector '{$sectorName}' price must be a non-negative integer number of kopecks",
                    ];
                }
            }

            // Цены по рядам (§50): rowPrices перекрывает цену сектора.
            if (array_key_exists('rowPrices', $sector) && !is_array($sector['rowPrices'])) {
                $errors["sectors.$i.rowPrices"] = ['rowPrices must be an object of row prices'];
            }
            $rowPrices = is_array($sector['rowPrices'] ?? null) ? $sector['rowPrices'] : [];
            foreach ($rowPrices as $row => $rp) {
                if ($rp !== null && !$this->isNonNegativeInt($rp)) {
                    $errors["sectors.$i.rowPrices.$row"] = [
                        "Row {$row} price must be a non-negative integer number of kopecks",
                    ];
                }
            }

            // Редакторский формат: идентификаторы, нумерация, геометрия и цены
            // валидируются на сервере; браузерные проверки не являются границей.
            $editorSeats = is_array($sector['seats'] ?? null) ? $sector['seats'] : [];
            $seatNumbers = [];
            foreach ($editorSeats as $j => $seat) {
                $totalSeats++;
                if (!is_array($seat)) {
                    $errors["sectors.$i.seats.$j"] = ['Seat must be an object'];
                    continue;
                }

                $rowNo = $seat['row'] ?? 1;
                $seatNo = $seat['number'] ?? null;
                if (!$this->isPositiveInt($rowNo)) {
                    $errors["sectors.$i.seats.$j.row"] = ['Seat row must be a positive integer'];
                }
                if (!$this->isPositiveInt($seatNo)) {
                    $errors["sectors.$i.seats.$j.number"] = ['Seat number must be a positive integer'];
                } elseif ($this->isPositiveInt($rowNo)) {
                    $numberKey = (string) $rowNo . ':' . (string) $seatNo;
                    if (isset($seatNumbers[$numberKey])) {
                        $errors["sectors.$i.seats.$j.number"] = ['Seat number must be unique within its row'];
                    }
                    $seatNumbers[$numberKey] = true;
                }

                if ($this->isPositiveInt($rowNo)) {
                    // Действующая цена места: приоритет «место → ряд → сектор».
                    // Цена может быть 0/null (не оценено) — геометрия сохраняется
                    // без обязательных цен; продажа неоценённых мест блокируется
                    // readiness-проверкой и корзиной. Здесь отвергаем только
                    // отрицательные/нецелые значения (они ловятся проверками полей).
                    $effectivePrice = SchemaPrice::seatOverride($seat['priceMinor'] ?? null)
                        ?? SchemaPrice::forRow($rowNo, $sector);
                    if ($effectivePrice !== null && $effectivePrice->minorUnits() < 0) {
                        $errors["sectors.$i.seats.$j.priceMinor"] = [
                            'Seat price must not be negative',
                        ];
                    }
                }

                if (isset($seat['id']) && is_string($seat['id']) && $seat['id'] !== '') {
                    if (isset($globalSeatIds[$seat['id']])) {
                        $errors["sectors.$i.seats.$j.id"] = ['Seat id must be unique within the schema'];
                    }
                    $globalSeatIds[$seat['id']] = true;
                }

                foreach (['x', 'y'] as $coordinate) {
                    if (array_key_exists($coordinate, $seat)
                        && ((!is_int($seat[$coordinate]) && !is_float($seat[$coordinate]))
                            || !is_finite((float) $seat[$coordinate])
                            || abs((float) $seat[$coordinate]) > 1_000_000)) {
                        $errors["sectors.$i.seats.$j.$coordinate"] = ["Seat $coordinate must be a finite, bounded number"];
                    }
                }

                if (array_key_exists('priceMinor', $seat)
                    && $seat['priceMinor'] !== null && !$this->isNonNegativeInt($seat['priceMinor'])) {
                    $errors["sectors.$i.seats.$j.priceMinor"] = ['Seat priceMinor must be a non-negative integer'];
                }

                // Editor canvas coordinates are pixels and seats are 16px wide.
                // Spatial buckets keep this check linear for large seat maps.
                if (isset($seat['x'], $seat['y'])
                    && is_numeric($seat['x']) && is_numeric($seat['y'])
                    && is_finite((float) $seat['x']) && is_finite((float) $seat['y'])) {
                    // Локальные координаты места + смещение группы = координаты холста.
                    $x = (float) $seat['x'] + $sectorOffsetX;
                    $y = (float) $seat['y'] + $sectorOffsetY;
                    $cellX = (int) floor($x / 16);
                    $cellY = (int) floor($y / 16);
                    for ($dx = -1; $dx <= 1; $dx++) {
                        for ($dy = -1; $dy <= 1; $dy++) {
                            foreach ($positionBuckets[($cellX + $dx) . ':' . ($cellY + $dy)] ?? [] as [$otherX, $otherY]) {
                                if (abs($x - $otherX) < 16 && abs($y - $otherY) < 16) {
                                    $errors["sectors.$i.seats.$j.position"] = ['Seats must not overlap'];
                                    break 3;
                                }
                            }
                        }
                    }
                    $positionBuckets[$cellX . ':' . $cellY][] = [$x, $y];
                }
            }

            // БД-формат: уникальные номера рядов/мест, IDs и цены в минорных единицах.
            $rows = is_array($sector['rows'] ?? null) ? $sector['rows'] : [];
            $rowNumbers = [];
            foreach ($rows as $r => $row) {
                if (!is_array($row)) {
                    $errors["sectors.$i.rows.$r"] = ['Row must be an object'];
                    continue;
                }
                $rowNo = $row['number'] ?? '?';
                $rowKey = is_scalar($rowNo) ? trim((string) $rowNo) : '';
                if ($rowKey === '') {
                    $errors["sectors.$i.rows.$r.number"] = ['Row number must be a non-empty value'];
                } elseif (isset($rowNumbers[$rowKey])) {
                    $errors["sectors.$i.rows.$r.number"] = ['Row numbers must be unique within a sector'];
                }
                $rowNumbers[$rowKey] = true;

                if (array_key_exists('price_amount', $row)
                    && $row['price_amount'] !== null && !$this->isNonNegativeInt($row['price_amount'])) {
                    $errors["sectors.$i.rows.$rowNo.price_amount"] = [
                        "Row {$rowNo} price_amount must be a non-negative integer number of kopecks",
                    ];
                }
                if (array_key_exists('seats', $row) && !is_array($row['seats'])) {
                    $errors["sectors.$i.rows.$rowNo.seats"] = ['Seats must be an array'];
                    continue;
                }
                $rowSeats = is_array($row['seats'] ?? null) ? $row['seats'] : [];
                // Цена ряда обязательна, только если хоть одно место НЕ имеет
                // своей цены: иначе «место → ряд → сектор» обрывался бы на
                // нуле. Ряд, целиком состоящий из индивидуально оценённых
                // мест (VIP-ряд, банкетный стол), валиден без цены ряда.
                $hasInheritingSeat = false;
                foreach ($rowSeats as $rowSeat) {
                    if (! is_array($rowSeat)) {
                        continue;
                    }
                    $ownPrice = $rowSeat['price_amount'] ?? $rowSeat['price'] ?? null;
                    if ($ownPrice === null || ! $this->isPositiveInt($ownPrice)) {
                        $hasInheritingSeat = true;
                        break;
                    }
                }
                if ($hasInheritingSeat && array_key_exists('price_amount', $row)
                    && $row['price_amount'] !== null && ! $this->isNonNegativeInt($row['price_amount'])) {
                    $errors["sectors.$i.rows.$rowNo.price_amount"] = [
                        'Row price_amount must be a non-negative integer in minor units '
                        . '(unless every seat in it has its own price)',
                    ];
                }

                $rowSeatNumbers = [];
                foreach ($rowSeats as $j => $seat) {
                    $totalSeats++;
                    if (!is_array($seat)) {
                        $errors["sectors.$i.rows.$rowNo.seats.$j"] = ['Seat must be an object'];
                        continue;
                    }

                    $seatId = $seat['id'] ?? null;
                    if ((is_string($seatId) || is_int($seatId)) && trim((string) $seatId) !== '') {
                        $seatIdKey = (string) $seatId;
                        if (isset($globalSeatIds[$seatIdKey])) {
                            $errors["sectors.$i.rows.$rowNo.seats.$j.id"] = ['Seat id must be unique within the schema'];
                        }
                        $globalSeatIds[$seatIdKey] = true;
                    }

                    $seatNoValue = $seat['number'] ?? null;
                    $isStandingSeat = ($seat['type'] ?? null) === 'standing';
                    if (!$isStandingSeat || ($seatNoValue !== null && trim((string) $seatNoValue) !== '')) {
                        $seatNo = trim((string) ($seatNoValue ?? ''));
                        if ($seatNo === '' || !preg_match('/^[1-9][0-9]*$/', $seatNo)) {
                            $errors["sectors.$i.rows.$rowNo.seats.$j.number"] = ['Seat number must be a positive integer'];
                        } elseif (isset($rowSeatNumbers[$seatNo])) {
                            $errors["sectors.$i.rows.$rowNo.seats.$j.number"] = ['Seat numbers must be unique within a row'];
                        }
                        $rowSeatNumbers[$seatNo] = true;
                    }
                    foreach (['price_amount', 'price'] as $key) {
                        if (array_key_exists($key, $seat)
                            && $seat[$key] !== null && !$this->isNonNegativeInt($seat[$key])) {
                            $errors["sectors.$i.rows.$rowNo.seats.$j.$key"] = [
                                "Seat {$key} must be a non-negative integer number of kopecks",
                            ];
                        }
                    }
                }
            }
        }

        if ($totalSeats > self::MAX_SEATS) {
            $errors['seats'] = ['Слишком много мест: максимум ' . self::MAX_SEATS . ' на схему.'];
            $problemObjects[] = ['id' => 'seats', 'field' => 'seats'];
        }

        if (array_key_exists('staticObjects', $payload) && !is_array($payload['staticObjects'])) {
            $errors['staticObjects'] = ['staticObjects must be an array'];
        }
        $staticObjects = is_array($payload['staticObjects'] ?? null) ? $payload['staticObjects'] : [];
        if (count($staticObjects) > self::MAX_STATIC_OBJECTS) {
            $errors['staticObjects'] = ['Слишком много объектов: максимум ' . self::MAX_STATIC_OBJECTS . '.'];
            $problemObjects[] = ['id' => 'staticObjects', 'field' => 'staticObjects'];
        }

        $allowedKinds = ['stage', 'entrance', 'label', 'table', 'standing', 'text'];
        $staticIds = [];
        foreach ($staticObjects as $i => $object) {
            if (!is_array($object)) {
                $errors["staticObjects.$i"] = ['Static object must be an object'];
                continue;
            }
            $objectId = (string) ($object['id'] ?? "index:$i");
            $kind = (string) ($object['kind'] ?? '');
            if (!in_array($kind, $allowedKinds, true)) {
                $errors["staticObjects.$i.kind"] = ['Unknown static object kind: ' . $kind];
                $problemObjects[] = ['id' => $objectId, 'field' => "staticObjects.$i.kind"];
            }
            if (isset($object['id'])) {
                if (!is_string($object['id']) || $object['id'] === '') {
                    $errors["staticObjects.$i.id"] = ['Static object id must be a non-empty string'];
                    $problemObjects[] = ['id' => $objectId, 'field' => "staticObjects.$i.id"];
                } elseif (isset($staticIds[$object['id']])) {
                    $errors["staticObjects.$i.id"] = ['Static object id must be unique within the schema'];
                    $problemObjects[] = ['id' => $objectId, 'field' => "staticObjects.$i.id"];
                }
                $staticIds[(string) $object['id']] = true;
            }
            foreach (['x', 'y', 'width', 'height', 'rotation', 'opacity'] as $field) {
                if (!array_key_exists($field, $object)) {
                    continue;
                }
                $value = $object[$field];
                if (!is_int($value) && !is_float($value)) {
                    $errors["staticObjects.$i.$field"] = ["Static object $field must be a finite number"];
                    $problemObjects[] = ['id' => $objectId, 'field' => "staticObjects.$i.$field"];
                    continue;
                }
                if (!is_finite((float) $value) || abs((float) $value) > self::MAX_OBJECT_SIZE) {
                    $errors["staticObjects.$i.$field"] = ["Static object $field is out of allowed bounds"];
                    $problemObjects[] = ['id' => $objectId, 'field' => "staticObjects.$i.$field"];
                }
            }

            if ($kind !== 'standing') {
                continue;
            }

            $capacity = $object['capacity'] ?? null;
            // Легасные зоны без provenance не помечаются как неподтверждённые:
            // их создавал оператор вручную. Неподтверждённой считается зона,
            // у которой явно указан источник «остаток Афиши» или флаг false.
            $capacityUnconfirmed = ($object['capacity_source'] ?? null) === 'availableSeatCount'
                || (array_key_exists('capacity_confirmed', $object) && ($object['capacity_confirmed'] ?? false) !== true);
            $priceUnconfirmed = ($object['price_source'] ?? null) === 'unknown';
            $organizerConfirmed = ($object['confirmed_by_organizer'] ?? false) === true;

            // Положительные capacity/priceMinor ещё НЕ значат, что данные
            // подтверждены: значения пришли из остатка и тарифа Афиши.
            if ($strict && $capacityUnconfirmed && ! $organizerConfirmed) {
                $errors["staticObjects.$i.confirmed_by_organizer"] = ['Подтвердите вместимость и тариф standing-зоны перед публикацией.'];
                $problemObjects[] = ['id' => $objectId, 'field' => "staticObjects.$i.confirmed_by_organizer"];
                continue;
            }

            // Черновик импорта обязан сохранять зоны с неизвестной вместимостью
            // и ценой — иначе администратор не сможет их подтвердить вручную.
            // Публикация остаётся строгой: продавать «зону с 0 мест» нельзя.
            if (! $strict && $capacityUnconfirmed && ! $this->isPositiveInt($capacity)) {
                continue;
            }
            if (!$this->isPositiveInt($capacity)) {
                $errors["staticObjects.$i.capacity"] = ['A sellable standing zone requires a positive integer capacity'];
                $problemObjects[] = ['id' => $objectId, 'field' => "staticObjects.$i.capacity"];
                continue;
            }
            if ($capacity > self::MAX_STANDING_CAPACITY) {
                $errors["staticObjects.$i.capacity"] = ['Standing zone capacity exceeds the server limit of ' . self::MAX_STANDING_CAPACITY];
                $problemObjects[] = ['id' => $objectId, 'field' => "staticObjects.$i.capacity"];
                continue;
            }
            $price = SchemaPrice::ofNode($object);
            if (! $strict && $priceUnconfirmed && ($price === null || ! $price->isSellable())) {
                continue;
            }
            if ($price !== null && $price->minorUnits() < 0) {
                $errors["staticObjects.$i.priceMinor"] = ['Standing zone price must not be negative'];
                $problemObjects[] = ['id' => $objectId, 'field' => "staticObjects.$i.priceMinor"];
            }
        }

        // Геометрия: пересечения мест с танцполом/твёрдыми объектами, выход за
        // границы холста (ошибки) и узкие проходы (предупреждения). Проверка
        // идёт по реальным габаритам объектов, а не по их центрам.
        $geometry = (new HallGeometryValidator())->validate($payload);
        foreach ($geometry['errors'] as $field => $messages) {
            $errors[$field] = array_values(array_unique(array_merge($errors[$field] ?? [], $messages)));
        }
        foreach ($geometry['objects'] as $problem) {
            $problemObjects[] = $problem;
        }
        foreach ($geometry['warnings'] as $field => $messages) {
            $warnings[$field] = array_values(array_unique(array_merge($warnings[$field] ?? [], $messages)));
        }

        // Фоновая подложка: только ссылка на файл или data-URI ограниченного
        // размера. Большой base64 в `background` превращал autosave в 422 и
        // раздувал JSON до 2 МБ.
        $backgrounds = [];
        foreach (['background', 'backgrounds'] as $key) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }
            $value = $payload[$key];
            $list = $key === 'backgrounds' && is_array($value) ? $value : [$value];
            if ($key === 'background' && is_array($value)) {
                $list = [$value];
            }
            foreach ($list as $index => $background) {
                if ($background === null) {
                    continue;
                }
                if (is_string($background)) {
                    $isDataUri = str_starts_with($background, 'data:image/');
                    if (! $isDataUri && ! preg_match('~^https?://~i', $background)) {
                        $errors[$key . ($key === 'backgrounds' ? ".$index" : '')] = ['Background must be an image URL or data URI'];
                        continue;
                    }
                    if ($isDataUri && strlen($background) > 1_500_000) {
                        $errors[$key . ($key === 'backgrounds' ? ".$index" : '')] = ['Background image is too large; upload it through the media library'];
                        continue;
                    }
                    $backgrounds[] = $background;
                    continue;
                }
                if (!is_array($background)) {
                    $errors[$key . ($key === 'backgrounds' ? ".$index" : '')] = ['Background must be an object, URL or null'];
                    continue;
                }
                $src = (string) ($background['src'] ?? '');
                if ($src === '' || strlen($src) > 1_500_000) {
                    $errors[$key . ($key === 'backgrounds' ? ".$index.src" : '.src')] = ['Background src is empty or too large'];
                }
            }
        }

        if ($errors !== []) {
            throw new ValidationError(
                $errors,
                'Hall schema validation failed',
                ['objects' => array_values($problemObjects)],
                'SCHEMA_VALIDATION_FAILED',
            );
        }
    }

    /** Strictly a positive JSON integer; floats and numeric strings are not money/counts. */
    private function isPositiveInt(mixed $v): bool
    {
        return is_int($v) && $v >= 1;
    }

    /** Non-negative JSON integer (0 allowed): unpriced geometry. */
    private function isNonNegativeInt(mixed $v): bool
    {
        return is_int($v) && $v >= 0;
    }
}
