<?php

declare(strict_types=1);

/**
 * CLI-обёртка над Nabilet\Modules\Backups\Services\BackupVerifier.
 *
 *   php tools/verify-backup.php storage/app/backups/full_2026-01-01_00-00-00.zip
 *
 * Выход: JSON с проверками и код 0/1. Для .enc нужен NABILET_BACKUP_ENCRYPTION_KEY.
 */
require_once dirname(__DIR__) . '/vendor/autoload.php';

use Nabilet\Modules\Backups\Services\BackupVerifier;

$path = $argv[1] ?? '';
if ($path === '') {
    fwrite(STDERR, "usage: php tools/verify-backup.php <backup.zip|backup.zip.enc>\n");
    exit(2);
}
$result = (new BackupVerifier())->verify($path);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
exit($result['ok'] ? 0 : 1);
