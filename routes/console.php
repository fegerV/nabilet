<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;
use Nabilet\Modules\Backups\Services\BackupScheduleSettings;

/*
 * Closure commands and scheduled tasks live here.
 *
 * Two schedulers are required by the domain and are registered by their modules
 * in later phases, not here:
 *   - hold sweeper      — releases expired seat holds (ТЗ §24; срок берётся из
 *                         `seat_holds.expires_at`, а не из NABILET_HOLD_TTL —
 *                         см. пояснение в ClearExpiredHoldsCommand)
 *   - session expiry    — moves tickets to `expired` after a session ends
 *
 * Until then this stays empty; an artisan schedule that references missing jobs
 * fails the whole scheduler.
 */

// Очистка просроченных броней мест — запуск каждую минуту
// Требуется для шаред-хостинга где нет постоянных воркеров
// На Timeweb настроить в Crontab: * * * * * /opt/php83/bin/php /path/to/artisan schedule:run
// (именно php83: composer.json требует ^8.3 — см. аудит установщика W-4)
Schedule::command('seats:clear-expired')->everyMinute();

// Запуск запланированных продаж: когда наступило sales_start_at, сеансы
// переходят scheduled → on_sale. Без этой задачи запланированный старт не
// срабатывает, и продажи остаются закрытыми навсегда.
Schedule::command('sales:launch-scheduled')->everyMinute()->withoutOverlapping();

// Очередь: транзакционная почта и исходящие вебхуки кладутся в неё, чтобы
// сетевые вызовы не попадали в транзакцию оплаты. На шаред-хостинге нет
// постоянных воркеров, поэтому очередь разбирается порциями по крону:
// `--stop-when-empty` заставляет воркера выйти, как только она опустела, а
// `--max-time` гарантирует выход до следующей минуты.
//
// Lock снимается через 5 минут, а не через стандартные 24 часа: если воркер
// убьют, суточная блокировка остановила бы всю почту до ручного вмешательства.
Schedule::command('queue:work --stop-when-empty --max-time=50 --queue=default')
    ->everyMinute()
    ->withoutOverlapping(5);

// Повторы доставки вебхуков, у которых наступил next_retry_at. Ретрит не сама
// джоба, а эта команда: решение о повторе принимает RetryPolicy, который не
// повторяет 4xx — иначе мы превратились бы в источник нагрузки на чужой сервер.
Schedule::command('webhooks:retry-pending')->everyMinute();

// Напоминание покупателю за сутки до мероприятия: письмо с билетами, чтобы
// концерт не пропустили и QR-код был под рукой.
//
// РАЗ В ЧАС, а не раз в минуту. Свип берёт сеансы в окне [now + 24ч, now + 25ч),
// и шаг планировщика совпадает с шириной окна: каждый сеанс попадает ровно в
// один тик. Минутный запуск дал бы те же письма, но в 60 раз больше пустых
// выборок по `sessions.starts_at` — чистая нагрузка на БД без изменения
// результата.
//
// Идемпотентность — в OrderReminderSweeper (`order_reminders.order_id` UNIQUE),
// поэтому наложение двух тиков не удвоит письмо.
Schedule::command('orders:send-reminders')->hourly();

// Напоминание о незавершённой оплате: заказ «полежал» час — покупателю
// уходит письмо с суммой и ссылкой на оплату (одно письмо на заказ).
Schedule::command('orders:remind-unpaid')->hourly()->withoutOverlapping(15);

// Напоминание о брошенной корзине авторизованного покупателя: TTL корзины
// 15 минут, поэтому прогон раз в 5 минут — письмо приходит ДО истечения
// брони, пока места ещё живы. Гостевые корзины не напоминаются (контакта нет).
Schedule::command('carts:remind-abandoned')->everyFiveMinutes()->withoutOverlapping(4);

// Резервное копирование: расписание задаётся в админке (Бэкапы → Расписание),
// а не в коде. Раньше здесь был жёстко «ежедневно в 03:00», и владелец не мог
// ни выбрать режим/место хранения, ни вообще выключить задачу без правки файла.
//
// `withoutOverlapping(120)`: дамп большой базы может идти дольше часа, и второй
// запуск поверх первого только испортил бы файл.
$backupSchedule = BackupScheduleSettings::load();
if ($backupSchedule['enabled']) {
    $backupArgs = ['--mode=' . $backupSchedule['mode'], '--keep=' . $backupSchedule['keep']];
    if ($backupSchedule['location'] === 'local') {
        $backupArgs[] = '--local';
    }
    if (! $backupSchedule['encrypt']) {
        $backupArgs[] = '--no-encrypt';
    }

    $backupEvent = Schedule::command('backup:run', $backupArgs)->withoutOverlapping(120);

    match ($backupSchedule['frequency']) {
        'hourly' => $backupEvent->hourly(),
        'every_6_hours' => $backupEvent->cron('0 */6 * * *'),
        'weekly' => $backupEvent->weeklyOn((int) $backupSchedule['weekday'], (string) $backupSchedule['time']),
        default => $backupEvent->dailyAt((string) $backupSchedule['time']),
    };
}

// Сверка зависших платежей с провайдером (аудит R-10).
//
// Вебхук — единственный штатный сигнал об оплате, а он может не дойти: сеть,
// недоступность нашего хоста, откат транзакции на 5xx. Тогда платёж навсегда
// остаётся `pending`, заказ — `awaiting_payment`, холд истекает, места
// перепродаются, а покупатель с оплаченным по данным банка заказом не получает
// ни билета, ни возврата. Эта команда — единственное, что такой случай замечает.
//
// 10 минут, а не минута: окно ожидания оплаты — 10 минут, поэтому опрос раньше
// смысла не имеет (платёж ещё легально `pending`), а чаще — это лишние запросы к
// ЮKassa по каждому живому платежу.
//
// `withoutOverlapping(9)`: проход делает сетевые вызовы и может идти дольше
// минуты; два параллельных прохода опрашивали бы одни и те же платежи дважды.
Schedule::command('payments:reconcile')->everyTenMinutes()->withoutOverlapping(9);

// Продажи киосков: подтянуть оплату и выданные билеты (QR подписывается только
// на сервере). Идемпотентно, поэтому безопасно каждые полминуты.
Schedule::command('kiosks:sync-sales')->everyMinute()->withoutOverlapping();

// Самопроверка установки (`system:selfcheck`): БД, Redis, очередь, диск,
// свежесть бэкапа — с сигналом в канал `alerts` при ИЗМЕНЕНИИ состояния.
//
// Зачем отдельная от `/health` задача: у внешнего uptime-монитора только код
// ответа, а `HealthProbe` сознательно отвечает 200 и на `degraded` (деградация
// не выводит узел из ротации). Отказ очереди, протухший бэкап и наполняющийся
// диск иначе замечает только тот, кто сам откроет админ-диагностику.
//
// 10 минут — тот же ритм, что у сверки платежей: чаще на шаред-хостинге
// бессмысленно, реже — растягивает обнаружение на четверть часа.
// Дедупликация в команде: один и тот же состав проблем не повторяется,
// пишутся появление/эскалация/восстановление.
Schedule::command('system:selfcheck')->everyTenMinutes()->withoutOverlapping(5);

// Автоматическое завершение прошедших событий (SEO-аудит P-06).
//
// Статус `completed` ставился только вручную, поэтому прошедший концерт
// оставался `published` — а `published` в разметке означает «предстоит»:
// `eventStatus: EventScheduled` и `availability: InStock` для мероприятия,
// которое уже состоялось. Разметка, расходящаяся с реальностью, стоит доверия
// к ней целиком, а не только к одной странице.
//
// РАЗ В ЧАС, а не раз в минуту: событие становится прошедшим один раз в сутки, и
// минутный проход был бы 1440 пустыми выборками по `sessions.starts_at` в день.
// Часовая задержка перехода не видна ни пользователю, ни краулеру — Google
// переобходит страницу события не чаще, чем раз в несколько часов.
Schedule::command('events:sync-status')->hourly()->withoutOverlapping(30);

/*
 * Self-update: один шаг конечного автомата раз в минуту. HTTP-эндпоинты только
 * создают запись и возвращают 202; скачивание, проверка подписи, подмена файлов,
 * миграции и проверка выполняются здесь. `--max-time=50` у воркера очереди
 * означал бы обрыв обновления на середине, поэтому это НЕ очередь.
 *
 * `withoutOverlapping(5)` защищает от гонки двух кронов; дополнительно в БД есть
 * `system_updates.locked_at` для случая нескольких узлов.
 *
 * `evenInMaintenanceMode()` обязателен: шаг `applying` включает режим
 * обслуживания до замены файлов, а Laravel без флага не запускает события
 * расписания в обслуживании. Без него обновление навсегда застревает в
 * `migrating`, а сайт остаётся с HTTP 503. Блокировка от параллельного
 * запуска сохраняется: `withoutOverlapping(5)` и глобальный лок в оркестраторе.
 */
Schedule::command('nabilet:update:tick')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->evenInMaintenanceMode();

/*
 * HTTPS Pull Deploy: раз в 5 минут проверяет канал обновлений и, если есть
 * подписанная применимая сборка, ставит её в очередь. Само обновление выполняет
 * `nabilet:update:tick` — здесь только решение и постановка, поэтому запуск
 * укладывается в лимиты виртуального хостинга.
 *
 * Включается только при `NABILET_UPDATE_PULL_ENABLED=true`: по умолчанию
 * автоматическая подтяжка выключена, а приостановка из админки хранится в
 * `storage/app/updates/pull-paused` (см. `PullState`).
 */
Schedule::command('nabilet:update:pull')->everyFiveMinutes()->withoutOverlapping(4);

