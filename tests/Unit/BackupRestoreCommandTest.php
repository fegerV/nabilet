<?php

declare(strict_types=1);

namespace Nabilet\Tests\Unit;

use Nabilet\Modules\Backups\Services\BackupRestoreService;
use Nabilet\Modules\Backups\Services\YandexDiskBackupService;
use Nabilet\Tests\Support\TestCase;

/**
 * Накат дампа не может висеть вечно на ожидании блокировки.
 *
 * ДЕФЕКТ, который здесь закреплён. `mysql < dump.sql` содержит DDL, а DDL ждёт
 * metadata lock, удерживаемый другой сессией. `lock_wait_timeout` по умолчанию
 * равен 31536000 секундам (год), поэтому процесс не падает и не завершается:
 * админский возврат из копии висит молча. Ровно это произошло в CI: внешний
 * `mysql` ждал блокировку, которую держала открытая транзакция RefreshDatabase,
 * и job PHPUnit съел шесть часов вместо минут — снаружи это выглядело как
 * «повис тест».
 *
 * Проверка структурная (как и для дампа): команда наката обязана нести
 * `lock_wait_timeout` и `innodb_lock_wait_timeout`, а пароль не должен
 * появляться ни флагом `-p`, ни аргументом. Тест не требует Composer, MySQL и
 * файловой системы — он идёт в `php tests/run.php`.
 *
 * Отдельно закреплено, чего в командах быть НЕ должно: клиентских флагов
 * `--connect-timeout`. Добавленные «на всякий случай», они сломали рабочий дамп
 * в CI (`mysqldump exited with 7`), а от зависания дамп защищён
 * `--single-transaction`. Предел ожидания — свойство НАКАТА, и он один.
 */
final class BackupRestoreCommandTest extends TestCase
{
    private const SECRET = 's3cr3t-pa$$word';

    public function testTheRestoreCommandBoundsLockWaits(): void
    {
        $command = BackupRestoreService::buildRestoreCommand('/tmp/nabilet_restore_creds', 'nabilet', '/tmp/dump.sql');

        $this->assertStringContainsString('--defaults-extra-file=', $command);
        $this->assertStringContainsString(escapeshellarg('/tmp/nabilet_restore_creds'), $command);
        $this->assertStringContainsString('lock_wait_timeout=300', $command);
        $this->assertStringContainsString('innodb_lock_wait_timeout=300', $command);
        $this->assertStringContainsString(escapeshellarg('nabilet') . ' <', $command);
        $this->assertStringContainsString(escapeshellarg('/tmp/dump.sql'), $command);
    }

    public function testTheRestoreCommandNeverCarriesThePassword(): void
    {
        $command = BackupRestoreService::buildRestoreCommand('/tmp/creds', 'nabilet', '/tmp/dump.sql');

        $this->assertStringContainsString('mysql ', $command);
        $this->assertFalse(
            str_contains($command, ' -p'),
            'пароль не должен передаваться флагом -p: его видно через ps',
        );
        $this->assertFalse(str_contains($command, self::SECRET));
    }

    public function testTheDatabaseNameIsQuotedAsOneArgument(): void
    {
        // Имя БД приходит из конфигурации; пробел или кавычка не должны
        // превращать один аргумент в два (или в редирект).
        $command = BackupRestoreService::buildRestoreCommand('/tmp/creds', 'nabilet test; rm', '/tmp/dump.sql');

        $this->assertStringContainsString(escapeshellarg('nabilet test; rm'), $command);
        $this->assertStringContainsString('< ' . escapeshellarg('/tmp/dump.sql'), $command);
    }

    public function testNeitherCommandPassesClientConnectionFlags(): void
    {
        $dump = YandexDiskBackupService::buildDumpCommand('/tmp/creds', 'nabilet', '/tmp/out.sql');
        $restore = BackupRestoreService::buildRestoreCommand('/tmp/creds', 'nabilet', '/tmp/dump.sql');

        // Регрессия из CI: этот флаг превращал рабочий дамп в exit 7.
        $this->assertFalse(str_contains($dump, '--connect-timeout'));
        $this->assertFalse(str_contains($restore, '--connect-timeout'));
        $this->assertStringContainsString('--single-transaction', $dump);
    }
}
