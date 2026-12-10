<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use PHPUnit\Framework\TestCase;

/**
 * Регрессия ложного успеха `restore.sh --verify-only`.
 *
 * Раньше скрипт печатал «Backup verification completed successfully!» и
 * возвращал 0 для ЛЮБОГО непустого файла — в том числе для текстового файла
 * с расширением `.zip` и без контрольной суммы. Здесь проверяется, что флаг
 * действительно проверяет содержимое и честно сообщает: восстановление НЕ
 * выполнялось (к базе этот тест не обращается).
 */
final class RestoreScriptVerificationTest extends TestCase
{
    private ?string $workDir = null;

    protected function tearDown(): void
    {
        if ($this->workDir !== null && is_dir($this->workDir)) {
            foreach (array_diff(scandir($this->workDir) ?: [], ['.', '..']) as $entry) {
                @unlink($this->workDir . '/' . $entry);
            }
            @rmdir($this->workDir);
        }
        parent::tearDown();
    }

    public function test_verify_only_rejects_a_text_file_named_backup_zip(): void
    {
        $bash = self::bashBinary();
        if ($bash === null) {
            $this->markTestSkipped('Требуется bash (Git Bash / Unix shell).');
        }

        $file = $this->workDir() . '/backup.zip';
        file_put_contents($file, 'Это обычный текстовый файл, а не архив.');

        [$code, $output] = $this->runVerifyOnly($bash, $file);

        $this->assertNotSame(0, $code, '--verify-only не должен возвращать успех для подменённого архива: ' . $output);
        $this->assertStringNotContainsString('verification completed successfully', $output);
        $this->assertStringContainsString('не является резервной копией', $output);
    }

    public function test_verify_only_accepts_a_real_zip_and_a_real_sql_dump(): void
    {
        $bash = self::bashBinary();
        if ($bash === null) {
            $this->markTestSkipped('Требуется bash (Git Bash / Unix shell).');
        }

        $dir = $this->workDir();
        $zipPath = $dir . '/backup.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('database.sql', "CREATE TABLE orders (id INT NOT NULL);\n");
        $zip->close();

        $sqlPath = $dir . '/db_backup.sql';
        file_put_contents($sqlPath, str_repeat("-- dump header\n", 90) . "CREATE TABLE orders (id INT NOT NULL);\n");

        foreach ([$zipPath, $sqlPath] as $file) {
            [$code, $output] = $this->runVerifyOnly($bash, $file);
            $this->assertSame(0, $code, 'Корректная копия должна проходить проверку: ' . $output);
            $this->assertStringContainsString('Content format verified', $output);
            $this->assertStringContainsString('verification completed successfully', $output);
            $this->assertStringContainsString('no restore performed', $output);
        }
    }

    /** @return array{int, string} */
    private function runVerifyOnly(string $bash, string $file): array
    {
        $script = dirname(__DIR__, 3) . '/database/backup/restore.sh';
        $command = [$bash, $script, $file, '--verify-only'];

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out . $err];
    }

    private function workDir(): string
    {
        if ($this->workDir === null) {
            $this->workDir = sys_get_temp_dir() . '/nabilet-restore-sh-' . bin2hex(random_bytes(6));
            @mkdir($this->workDir, 0775, true);
        }

        return $this->workDir;
    }

    /** Git Bash на Windows, обычный bash на Unix. WSL-заглушка не подходит. */
    private static function bashBinary(): ?string
    {
        $candidates = [
            'C:\\Program Files\\Git\\bin\\bash.exe',
            '/usr/bin/bash',
            '/bin/bash',
        ];
        foreach ($candidates as $candidate) {
            if (! is_file($candidate) && ! is_executable($candidate)) {
                continue;
            }
            $process = proc_open([$candidate, '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (! is_resource($process)) {
                continue;
            }
            $version = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            if (str_contains($version, 'GNU bash')) {
                return $candidate;
            }
        }

        return null;
    }
}
