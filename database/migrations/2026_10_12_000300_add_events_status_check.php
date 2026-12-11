<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ck_events_status — словарь `events.status` переезжает в базу.
 *
 * ЧТО БЫЛО НЕ ТАК
 *   `events.status` — последняя колонка, за которой стоит PHP-машина состояний
 *   без CHECK в схеме. `tools/verify-state-machines.php` сообщал об этом на
 *   каждом прогоне — «no CHECK on status — machine is unenforced», — а заметка,
 *   которая повторяется каждый раз, перестаёт читаться.
 *
 *   Отличие от `inventory_items` (014) в том, что здесь дисциплинирован был КОД,
 *   а молчала только база: `EventStateMachine` и `EventStatus` называют одни и
 *   те же шесть значений, и все авторы записей идут через них —
 *   `EventService::publish()/archive()/cancel()/schedule()/complete()` берут
 *   константы `EventStatus`, `EventPublicationService` — `Event::PUBLISHED` и
 *   один литерал `'cancelled'`, дефолт колонки — `'draft'`.
 *
 *   Почему молчание было опасным, а не теоретическим: `status` СОЗНАТЕЛЬНО
 *   отсутствует в `StoreEventRequest` и `UpdateEventRequest` — раньше
 *   `PUT {"status":"published"}` публиковал событие без сеансов в обход
 *   `EventPublicationPolicy`. Теперь защита от этого — «правила нет, значит
 *   `validated()` его выбросит», то есть одна деталь реализации фреймворка.
 *   CHECK — второй замок: даже если поле вернут в правила запроса, база не
 *   примет статус, которого машина не знает.
 *
 *   `EventStateMachine` сам это и записал: написание `cancelled` (две L, как в
 *   orders/sessions/tickets) держалось «по соглашению (и тестами), а не базой».
 *   Больше держать не нужно.
 *
 * ПОЧЕМУ ЗНАЧЕНИЯ НЕ ВЫДУМАНЫ
 *   Это `EventStatus::all()` — тот же список, по которому ходит
 *   `EventStateMachine`, которым рассуждает политика публикации и который
 *   рисует бейдж админки. Ничего, чего код не считал бы допустимым, здесь нет.
 *
 * ПОЧЕМУ НЕ ПРАВКА 2026_09_20_001000
 *   Та миграция уже прошла на всех развёрнутых базах: ограничение, дописанное
 *   туда, существовало бы в бандле и больше нигде. Отдельный файл применяется и
 *   к существующим, и к свежим установкам — ровно поэтому существуют
 *   `2026_10_05_000200_constrain_carts_unique_to_active.php`,
 *   `2026_10_12_000100_add_users_status_check.php` и
 *   `2026_10_12_000200_add_inventory_items_status_check.php`.
 *
 * Зеркала: `nabilet_core_spec/migrations/015_events_status_check.sql`,
 * консолидированные `migrations.sql` (корень и бандл).
 *
 * MySQL/MariaDB ONLY — как и у остальных CHECK-ограничений: на движке, который
 * CHECK не исполняет, оператор молча получил бы необеспеченный инвариант, а
 * `migrate:status` показал бы «Ran».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->enforcesCheckConstraints()) {
            $this->warn(sprintf(
                "\n  ! SKIPPED add_events_status_check: driver \"%s\" cannot add a CHECK\n"
                . "    to an existing table. `events.status` therefore accepts any string,\n"
                . "    and ck_events_status is NOT enforced. migrate:status will still show\n"
                . "    this migration as Ran.\n\n",
                DB::connection()->getDriverName()
            ));

            return;
        }

        DB::statement(
            "ALTER TABLE events ADD CONSTRAINT ck_events_status "
            . "CHECK (status IN ('draft','scheduled','published','completed','cancelled','archived'))"
        );
    }

    /**
     * Драйверы, которые действительно исполняют CHECK на существующей таблице.
     *
     * MySQL 8.0.16+ и MariaDB 10.2.1+. Более старый MySQL разбирает и молча
     * игнорирует CHECK — именно этот случай гард и делает слышимым.
     */
    private function enforcesCheckConstraints(): bool
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return false;
        }

        // Копия порога 8.0.16 / 10.2.1 здесь НАМЕРЕННАЯ: миграция — замороженный
        // артефакт, её прогоняет и dependency-free гейт, поэтому классы приложения
        // ей недоступны. Живой владелец правила — `Core\Support\DatabaseInvariants`.
        //
        // Проверки по имени драйвера НЕДОСТАТОЧНО: на MySQL 5.7 драйвер тоже
        // «mysql», гард отвечал «да» серверу, который CHECK молча игнорирует, и
        // миграция помечалась Ran, не создав ни одного инварианта. Этот же класс
        // ошибки уже оставлял базу без 35 CHECK при зелёном migrate:status
        // (шапка tools/verify-live.php).
        $version = $this->serverVersion();

        if ($version === '') {
            return true;
        }

        $numeric = preg_replace('/[^0-9.].*$/', '', $version) ?? '';

        if (stripos($version, 'mariadb') !== false) {
            return version_compare($numeric, '10.2.1', '>=');
        }

        return version_compare($numeric, '8.0.16', '>=');
    }

    /** Версия сервера для порога CHECK; пустая строка — «неизвестна». */
    private function serverVersion(): string
    {
        $row = DB::selectOne('select version() as srv_version');

        return is_object($row) && property_exists($row, 'srv_version')
            ? trim((string) $row->srv_version)
            : '';
    }

    /**
     * Предупреждение о пропущенных CHECK-инвариантах.
     *
     * STDERR существует только в CLI: под mod_cgi/FPM на шаред-хостинге
     * константы STDERR нет, и fwrite(STDERR, ...) ронял установку
     * фатальной ошибкой «Undefined constant STDERR» (TimeWeb, 2026-11-14,
     * найдено визардом v1.1.0). В веб-контексте предупреждение уходит в
     * журнал с префиксом «Installer:» — его показывает /install/log.
     */
    private function warn(string $message): void
    {
        if (defined('STDERR')) {
            fwrite(STDERR, $message);

            return;
        }

        try {
            \Illuminate\Support\Facades\Log::warning('Installer: ' . rtrim($message));
        } catch (\Throwable) {
            // нет журнала — не блокируем миграцию
        }
    }
    public function down(): void
    {
        // Необратимо по замыслу: снятие инварианта ослабляет базу.
    }
};
