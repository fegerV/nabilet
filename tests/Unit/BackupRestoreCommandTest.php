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
 * Проверка структурная (как и для дампа): команда обязана нести
 * `lock_wait_timeout`, `innodb_lock_wait_timeout` и `--connect-timeout`, а
 * пароль не должен появляться ни флагом `-p`, ни аргументом. Тест не требует
 * Composer, MySQL и файловой системы — он идёт в `php tests/run.php`.
 */
final class BackupRestoreCommandTest extends TestCase
{
    private const SECRET = 's3cr3t-pa$$word';

    public function testTheRestoreCommandBoundsLockWaitsAndConnectsWithATimeout(): void
    {
        $command = BackupRestoreService::buildRestoreCommand('/tmp/nabilet_restore_creds', 'nabilet', '/tmp/dump.sql');

        $this->assertStringContainsString('--defaults-extra-file=', $command);
        $this->assertStringContainsString(escapeshellarg('/tmp/nabilet_restore_creds'), $command);
        $this->assertStringContainsString('--connect-timeout=10', $command);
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

    public function testTheDumpCommandAlsoBoundsTheConnectionAttempt(): void
    {
        $command = YandexDiskBackupService::buildDumpCommand('/tmp/creds', 'nabilet', '/tmp/out.sql');

        $this->assertStringContainsString('--connect-timeout=10', $command);
        $this->assertStringContainsString('--single-transaction', $command);
    }
}
