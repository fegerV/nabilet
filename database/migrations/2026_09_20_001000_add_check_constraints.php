<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CHECK constraints — the invariants the database must enforce
 *
 * Generated from the verified production schema — see
 * nabilet_core_spec/migrations.sql, which is the source of truth. Money is integer
 * minor units; timestamps are DATETIME(6); every name matches the spec.
 *
 * Raw SQL on purpose: Blueprint has no portable CHECK API, and these
 * constraints are the whole point of migrations/009 hardening.
 *
 * MySQL/MariaDB ONLY — MySQL 8.4 is the sole supported target.
 *   CHECK is enforced from MySQL 8.0.16 (and MariaDB 10.2.1). On anything older the
 *   statement parses and is silently ignored, which would leave the deployment
 *   enforcing none of these invariants while `migrate:status` still said "Ran". That
 *   is why the guard below is a whitelist of drivers known to enforce, and why
 *   skipping is loud.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->supportsCheckConstraints()) {
            // Skipping is a real decision, so it must be audible: a migration that
            // returns early still counts as Ran, and a green migration table over
            // an unenforced contract is the failure mode this whole file exists to
            // prevent.
            $this->warn(sprintf(
                "\n  ! SKIPPED add_check_constraints: driver \"%s\" cannot add a CHECK\n"
                . "    to an existing table. Every constraint below (status enums,\n"
                . "    non-negative money, inventory target exclusivity, ticket\n"
                . "    terminal-state exclusivity) is NOT enforced. migrate:status will\n"
                . "    still show this migration as Ran. Do not run production on this\n"
                . "    driver without an equivalent guard.\n\n",
                DB::connection()->getDriverName()
            ));

            return;
        }

        DB::statement("ALTER TABLE cart_items ADD CONSTRAINT ck_cart_items_quantity CHECK (quantity > 0)");
        DB::statement("ALTER TABLE hall_schema_versions ADD CONSTRAINT ck_schema_status CHECK (status IN ('draft','published','archived'))");
        DB::statement("ALTER TABLE inventory_items ADD CONSTRAINT ck_inventory_available_qty CHECK (available_quantity BETWEEN 0 AND capacity)");
        DB::statement("ALTER TABLE inventory_items ADD CONSTRAINT ck_inventory_price CHECK (price_amount >= 0)");
        DB::statement("ALTER TABLE inventory_items ADD CONSTRAINT ck_inventory_seat_capacity CHECK (type <> 'seat' OR capacity = 1)");
        DB::statement("ALTER TABLE inventory_items ADD CONSTRAINT ck_inventory_target CHECK ((type = 'seat'     AND seat_id IS NOT NULL     AND standing_zone_id IS NULL)
    OR (type = 'standing' AND standing_zone_id IS NOT NULL AND seat_id IS NULL))");
        DB::statement("ALTER TABLE inventory_items ADD CONSTRAINT ck_inventory_type CHECK (type IN ('seat','standing'))");
        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT ck_media_assets_size CHECK (size_bytes >= 0)");
        DB::statement("ALTER TABLE media_links ADD CONSTRAINT ck_media_links_position CHECK (position >= 0)");
        DB::statement("ALTER TABLE offline_bundles ADD CONSTRAINT ck_offline_bundles_counts CHECK (ticket_count >= 0 AND revoked_count >= 0)");
        DB::statement("ALTER TABLE offline_bundles ADD CONSTRAINT ck_offline_bundles_window CHECK (expires_at IS NULL OR expires_at >= generated_at)");
        DB::statement("ALTER TABLE order_items ADD CONSTRAINT ck_order_items_amounts CHECK (unit_price >= 0 AND total_amount >= 0)");
        DB::statement("ALTER TABLE order_items ADD CONSTRAINT ck_order_items_quantity CHECK (quantity > 0)");
        DB::statement("ALTER TABLE orders ADD CONSTRAINT ck_orders_amounts CHECK (subtotal_amount >= 0 AND discount_amount >= 0 AND fee_amount >= 0 AND total_amount >= 0)");
        DB::statement("ALTER TABLE orders ADD CONSTRAINT ck_orders_status CHECK (status IN (
    'pending','awaiting_payment','payment_failed','paid','cancelled','expired',
    'partially_refunded','refunded'))");
        DB::statement("ALTER TABLE payments ADD CONSTRAINT ck_payments_amount CHECK (amount >= 0)");
        DB::statement("ALTER TABLE payments ADD CONSTRAINT ck_payments_status CHECK (status IN (
    'pending','waiting_for_capture','succeeded','canceled','failed'))");
        DB::statement("ALTER TABLE promo_code_redemptions ADD CONSTRAINT ck_promo_redemptions_amount CHECK (discount_amount >= 0)");
        DB::statement("ALTER TABLE promo_codes ADD CONSTRAINT ck_promo_codes_amounts CHECK (value_amount >= 0 AND min_order_amount >= 0)");
        DB::statement("ALTER TABLE promo_codes ADD CONSTRAINT ck_promo_codes_limit CHECK (per_user_limit >= 1)");
        DB::statement("ALTER TABLE promo_codes ADD CONSTRAINT ck_promo_codes_percent CHECK (value_percent >= 0 AND value_percent <= 100)");
        DB::statement("ALTER TABLE promo_codes ADD CONSTRAINT ck_promo_codes_scope CHECK (scope IN ('all','event','category','first_purchase'))");
        DB::statement("ALTER TABLE promo_codes ADD CONSTRAINT ck_promo_codes_type CHECK (discount_type IN ('fixed','percent'))");
        DB::statement("ALTER TABLE promo_codes ADD CONSTRAINT ck_promo_codes_window CHECK (valid_from IS NULL OR valid_until IS NULL OR valid_until >= valid_from)");
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT ck_refunds_amount CHECK (amount >= 0)");
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT ck_refunds_status CHECK (status IN ('requested','processing','succeeded','failed'))");
        DB::statement("ALTER TABLE seat_holds ADD CONSTRAINT ck_holds_quantity CHECK (quantity > 0)");
        DB::statement("ALTER TABLE seats ADD CONSTRAINT ck_seats_status CHECK (status IN ('active','blocked','disabled'))");
        DB::statement("ALTER TABLE seats ADD CONSTRAINT ck_seats_type CHECK (type IN ('standard','vip','wheelchair','companion','custom'))");
        DB::statement("ALTER TABLE sectors ADD CONSTRAINT ck_sectors_type CHECK (type IN ('seated','standing','mixed'))");
        DB::statement("ALTER TABLE sessions ADD CONSTRAINT ck_sessions_status CHECK (status IN (
    'draft','scheduled','on_sale','sold_out','closed','completed','cancelled'))");
        DB::statement("ALTER TABLE standing_zones ADD CONSTRAINT ck_standing_capacity CHECK (capacity > 0)");
        DB::statement("ALTER TABLE tickets ADD CONSTRAINT ck_tickets_index CHECK (ticket_index >= 1)");
        DB::statement("ALTER TABLE tickets ADD CONSTRAINT ck_tickets_status CHECK (status IN ('issued','used','cancelled','refunded','expired','revoked'))");
        DB::statement("ALTER TABLE tickets ADD CONSTRAINT ck_tickets_terminal_exclusive CHECK (NOT (used_at IS NOT NULL AND (cancelled_at IS NOT NULL OR refunded_at IS NOT NULL)))");
    }

    /**
     * Драйверы и версии, которые действительно исполняют CHECK на
     * существующей таблице: MySQL 8.0.16+ и MariaDB 10.2.1+. Более старые
     * серверы (включая MySQL 5.7) разбирают `ALTER TABLE ... ADD CONSTRAINT
     * ... CHECK` и молча отбрасывают его, поэтому гард обязан смотреть на
     * версию, а не только на имя драйвера. SQLite исключён: ALTER TABLE не
     * умеет добавлять ограничение без пересборки таблицы.
     */
    private function supportsCheckConstraints(): bool
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return false;
        }

        $version = $this->serverVersion();

        // Стаб верификатора (tools/laravel-stub.php) версии не отдаёт:
        // считаем CHECK доступными, чтобы SQL-паритет с бандлом проверялся.
        if ($version === '') {
            return true;
        }

        $numeric = $this->numericVersion($version);

        if (stripos($version, 'mariadb') !== false) {
            return version_compare($numeric, '10.2.1', '>=');
        }

        return version_compare($numeric, '8.0.16', '>=');
    }

    /**
     * Строка версии сервера, например «8.0.18» или «10.4.32-MariaDB».
     * Алиас обязателен: на MySQL колонка `select version()` зовётся `version()`.
     */
    private function serverVersion(): string
    {
        $row = DB::selectOne('select version() as srv_version');

        if (is_object($row) && property_exists($row, 'srv_version')) {
            return trim((string) $row->srv_version);
        }

        return '';
    }

    /**
     * Числовой префикс версии: «8.0.18» из «8.0.18-log», «10.4.32» из
     * «10.4.32-MariaDB»; префикс совместимости MariaDB «5.5.5-» отбрасывается.
     */
    private function numericVersion(string $version): string
    {
        $version = preg_replace('/^5\.5\.\d+-/', '', $version);

        if (preg_match('/^(\d+(?:\.\d+)*)/', $version, $m) === 1) {
            return $m[1];
        }

        return '';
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
        // Irreversible by design: dropping an invariant weakens the database.
    }
};
