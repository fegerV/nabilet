<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Фаза 1 «Клуба зрителей»: избранное и подписки (`docs/LOYALTY-PLAN.md`).
 *
 * ЗАЧЕМ ДВЕ ТАБЛИЦЫ, А НЕ ОДНА С ФЛАГОМ
 *   `event_favorites` и `event_follows` структурно одинаковы и намеренно разделены.
 *   Избранное — личный список «хочу посмотреть», писем не порождает. Подписка —
 *   запрос на уведомления, порождает. Одна таблица с флагом заставила бы отвечать
 *   на вопрос «получает ли человек письма?» чтением флага, который никто не
 *   проверяет, и любая рассылка по «избранному» начала бы присылать письма тем,
 *   кто их не просил.
 *
 * ЗАЧЕМ `follow_notifications`
 *   Журнал идемпотентности отправки. Сеансы появляются регулярно, и одно письмо не
 *   должно уйти дважды: `uq_follow_notifications_dedupe` превращает повторную
 *   отправку в конфликт вставки, который обрабатывается. SELECT-then-INSERT здесь
 *   недостаточно — между ними влезает второй процесс; это та же защита, что
 *   `uq_order_reminders_order` у напоминаний (`012_application_domain.sql`).
 *
 * `follow_notifications.status` — словарь `queued|sent|failed` взят у
 * `notifications.status` (`ck_notifications_status`, сплит 017): новая колонка
 * состояния отправки не заслуживает нового словаря.
 *
 * Ни одна таблица не участвует в расчёте сумм: фаза выкатывается независимо от
 * чекаута и не может сдвинуть `ck_orders_amounts`.
 *
 * Зеркало: `nabilet_core_spec/migrations/018_loyalty_foundation.sql`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('event_favorites')) {
            Schema::create('event_favorites', function (Blueprint $table): void {
                $table->id();
                $table->char('public_id', 26);

                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('event_id');

                $table->dateTime('created_at', 6);

                // Повторное «❤️» — тот же факт, а не вторая запись.
                $table->unique(['user_id', 'event_id'], 'uq_event_favorites_user_event');
                $table->unique(['public_id'], 'uq_event_favorites_public_id');

                // «Моё избранное» — список одного пользователя по времени.
                $table->index(['user_id', 'created_at'], 'idx_event_favorites_user_created');

                $table->foreign('user_id', 'fk_event_favorites_user')
                    ->references('id')->on('users')->cascadeOnDelete();

                $table->foreign('event_id', 'fk_event_favorites_event')
                    ->references('id')->on('events')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('event_follows')) {
            Schema::create('event_follows', function (Blueprint $table): void {
                $table->id();
                $table->char('public_id', 26);

                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('event_id');

                $table->dateTime('created_at', 6);

                $table->unique(['user_id', 'event_id'], 'uq_event_follows_user_event');
                $table->unique(['public_id'], 'uq_event_follows_public_id');

                // «Кому писать о новом сеансе этого мероприятия».
                $table->index(['event_id', 'created_at'], 'idx_event_follows_event');

                $table->foreign('user_id', 'fk_event_follows_user')
                    ->references('id')->on('users')->cascadeOnDelete();

                $table->foreign('event_id', 'fk_event_follows_event')
                    ->references('id')->on('events')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('follow_notifications')) {
            Schema::create('follow_notifications', function (Blueprint $table): void {
                $table->id();
                $table->char('public_id', 26);

                $table->unsignedBigInteger('follow_id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('event_id');
                $table->unsignedBigInteger('session_id');

                // Код шаблона из `notification_templates.code`.
                $table->string('template_code', 100);
                $table->string('status', 32)->default('queued');

                // Строка в `notifications`, которая уже несла письмо.
                $table->unsignedBigInteger('notification_id')->nullable();

                $table->dateTime('sent_at', 6)->nullable();
                $table->text('error_message')->nullable();

                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);

                // Ключ идемпотентности: подписка × сеанс × шаблон — одно письмо.
                $table->unique(['follow_id', 'session_id', 'template_code'], 'uq_follow_notifications_dedupe');
                $table->unique(['public_id'], 'uq_follow_notifications_public_id');

                $table->index(['user_id', 'created_at'], 'idx_follow_notifications_user_created');
                $table->index(['status'], 'idx_follow_notifications_status');

                $table->foreign('follow_id', 'fk_follow_notifications_follow')
                    ->references('id')->on('event_follows')->cascadeOnDelete();

                $table->foreign('user_id', 'fk_follow_notifications_user')
                    ->references('id')->on('users')->cascadeOnDelete();

                $table->foreign('event_id', 'fk_follow_notifications_event')
                    ->references('id')->on('events')->cascadeOnDelete();

                $table->foreign('session_id', 'fk_follow_notifications_session')
                    ->references('id')->on('sessions')->cascadeOnDelete();

                $table->foreign('notification_id', 'fk_follow_notifications_notification')
                    ->references('id')->on('notifications')->nullOnDelete();
            });

            // Словарь `queued|sent|failed` — как у `notifications.status`
            // (`ck_notifications_status`). Blueprint CHECK на существующей
            // таблице не выражает, поэтому сырым DDL — как в остальных сплитах
            // словарей (013–017). На MySQL < 8.0.16 / MariaDB < 10.2.1
            // `ALTER TABLE ... ADD CONSTRAINT ... CHECK` не исполняется —
            // пропускаем громко, таблица и данные при этом создаются.
            if ($this->enforcesCheckConstraints()) {
                DB::statement(
                    'ALTER TABLE follow_notifications'
                    . " ADD CONSTRAINT ck_follow_notifications_status"
                    . " CHECK (status IN ('queued','sent','failed'))"
                );
            } else {
                $this->warn(
                    "\n  ! SKIPPED ck_follow_notifications_status: сервер БД не\n"
                    . "    исполняет CHECK (нужен MySQL 8.0.16+ / MariaDB 10.2.1+).\n"
                    . "    Таблица follow_notifications создана, но словарь status\n"
                    . "    держит только код. migrate:status покажет «Ran».\n\n"
                );
            }
        }
    }

    /**
     * Драйверы и версии, которые действительно исполняют CHECK:
     * MySQL 8.0.16+ и MariaDB 10.2.1+. Более старые серверы (включая
     * MySQL 5.7) разбирают `ALTER TABLE ... ADD CONSTRAINT ... CHECK` и
     * молча отбрасывают его, поэтому гард смотрит на версию сервера.
     */
    private function enforcesCheckConstraints(): bool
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

    private function serverVersion(): string
    {
        $row = DB::selectOne('select version() as srv_version');

        if (is_object($row) && property_exists($row, 'srv_version')) {
            return trim((string) $row->srv_version);
        }

        return '';
    }

    private function numericVersion(string $version): string
    {
        $version = preg_replace('/^5\.5\.\d+-/', '', $version);

        if (preg_match('/^(\d+(?:\.\d+)*)/', $version, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    /**
     * Предупреждение о пропущенном CHECK без опоры на STDERR.
     *
     * STDERR существует только в CLI: под mod_cgi/FPM на шаред-хостинге
     * константы STDERR нет, и fwrite(STDERR, ...) ронял установку
     * фатальной ошибкой «Undefined constant STDERR» (TimeWeb).
     * В веб-контексте предупреждение уходит в журнал с префиксом «Installer:».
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
        // Необратимо намеренно: удаление таблиц снимает и идемпотентность рассылки,
        // и сохранённые списки покупателя. Откатываемся новой миграцией.
    }
};
