<?php

declare(strict_types=1);

namespace Nabilet\Modules\Backups\Services;

/**
 * Расписание резервного копирования, управляемое из админки.
 *
 * Хранится в `storage/app/backups/schedule.json`, а не в базе: на шаред-хостинге
 * cron поднимает команду до/независимо от веб-запроса, а настройка должна
 * читаться без похода в MySQL (который в момент аварии как раз может быть
 * недоступен). Формат намеренно плоский и версионируемый.
 *
 * Значения проходят белый список: неизвестные частоты/режимы не попадают в
 * планировщик и не превращаются молча в «ежедневно».
 */
final class BackupScheduleSettings
{
    private const FILE = 'schedule.json';

    public const FREQUENCIES = [
        'hourly' => 'Каждый час',
        'every_6_hours' => 'Каждые 6 часов',
        'daily' => 'Ежедневно',
        'weekly' => 'Еженедельно',
    ];

    public const MODES = ['db', 'files', 'full'];

    public const LOCATIONS = ['local', 'yandex'];

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'enabled' => true,
            'frequency' => 'daily',
            'time' => '03:00',
            // 1 = понедельник … 7 = воскресенье (как в `weeklyOn`).
            'weekday' => 1,
            'mode' => 'full',
            'location' => 'local',
            'keep' => (int) config('nabilet.backup.keep', 7),
            'encrypt' => true,
            'verify' => false,
            'notify_email' => '',
            'updated_at' => null,
        ];
    }

    /** @return array<string, mixed> */
    public static function load(): array
    {
        $path = self::path();
        if (! is_file($path)) {
            return self::defaults();
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            return self::defaults();
        }

        // Снимаем UTF-8 BOM (PowerShell/блокнот кладут его при записи) и пробелы:
        // иначе json_decode вернёт null и настройки молча потеряются в дефолтах.
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }
        $raw = trim($raw);
        if ($raw === '') {
            return self::defaults();
        }

        $data = json_decode($raw, true);
        if (! is_array($data)) {
            return self::defaults();
        }

        return self::normalize($data + self::defaults());
    }

    /** @param array<string, mixed> $value */
    public static function save(array $value): array
    {
        $normalized = self::normalize($value + self::defaults());
        $normalized['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');

        $dir = dirname(self::path());
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог настроек резервного копирования.');
        }

        $tmp = self::path() . '.part';
        try {
            // Флаги сериализации настроек — не подписываемые байты: добавляем
            // явный отказ при ошибке кодирования, чтобы часть файла не попала
            // в .part и не была переименована в рабочий файл.
            $json = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            @unlink($tmp);

            throw new \RuntimeException('Не удалось закодировать расписание резервного копирования.', 0, $e);
        }
        if (file_put_contents($tmp, $json) === false || ! rename($tmp, self::path())) {
            @unlink($tmp);

            throw new \RuntimeException('Не удалось сохранить расписание резервного копирования.');
        }

        return $normalized;
    }

    /** @return array<string, mixed> */
    public static function forAdmin(): array
    {
        $settings = self::load();
        $settings['frequency_labels'] = self::FREQUENCIES;
        $settings['token_configured'] = (string) (config('services.yandex_disk.oauth_token') ?? '') !== '';
        $settings['yandex_required'] = $settings['location'] === 'yandex';

        return $settings;
    }

    public static function path(): string
    {
        return storage_path('app/backups/' . self::FILE);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function normalize(array $data): array
    {
        $frequency = (string) ($data['frequency'] ?? 'daily');
        $mode = (string) ($data['mode'] ?? 'full');
        $location = (string) ($data['location'] ?? 'local');
        $time = (string) ($data['time'] ?? '03:00');

        if (! isset(self::FREQUENCIES[$frequency])) {
            $frequency = 'daily';
        }
        if (! in_array($mode, self::MODES, true)) {
            $mode = 'full';
        }
        if (! in_array($location, self::LOCATIONS, true)) {
            $location = 'local';
        }
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            $time = '03:00';
        }

        $weekday = (int) ($data['weekday'] ?? 1);
        if ($weekday < 1 || $weekday > 7) {
            $weekday = 1;
        }

        $keep = (int) ($data['keep'] ?? config('nabilet.backup.keep', 7));
        $keep = max(0, min(365, $keep));

        $notify = strtolower(trim((string) ($data['notify_email'] ?? '')));
        if ($notify !== '' && filter_var($notify, FILTER_VALIDATE_EMAIL) === false) {
            $notify = '';
        }

        return [
            'enabled' => self::toBool($data['enabled'] ?? true),
            'frequency' => $frequency,
            'time' => $time,
            'weekday' => $weekday,
            'mode' => $mode,
            'location' => $location,
            'keep' => $keep,
            'encrypt' => self::toBool($data['encrypt'] ?? true),
            'verify' => self::toBool($data['verify'] ?? false),
            'notify_email' => $notify,
            'updated_at' => isset($data['updated_at']) ? (string) $data['updated_at'] : null,
        ];
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }
}
