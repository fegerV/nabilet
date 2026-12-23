<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Nabilet\Modules\Agent\Support\AgentCapabilities;
use Nabilet\Modules\Core\Users\Support\StaffRole;
use Nabilet\Modules\Core\Users\Models\User;

/**
 * Выпуск и отзыв токена внешнего ИИ-агента.
 *
 * Токен — Sanctum PAT с единственной ability `agent:read`, привязанный к
 * staff-пользователю: агент наследует роли владельца, а данные ограничены
 * организациями, где он состоит. Отдельного «пользователя-агента» не заводим:
 * сотрудник создаёт токен из СВОЕЙ учётки, и при увольнении/смене пароля
 * обычный lifecycle сессий не отзывает PAT — отзыв токена отдельная команда.
 *
 * Открытый текст печатается ОДИН раз и только в консоль: в БД живёт sha256
 * (как и у всех токенов системы), повторно показать токен невозможно —
 * утерянный токен перевыпускается, а не восстанавливается.
 *
 * ПРИМЕРЫ
 *   php artisan nabilet:agent-token director@venue.ru
 *   php artisan nabilet:agent-token director@venue.ru --name="Дежурный агент"
 *   php artisan nabilet:agent-token director@venue.ru --revoke-all   # только отозвать (инцидент)
 *   php artisan nabilet:agent-token director@venue.ru --rotate       # отозвать и выдать новый
 *   php artisan nabilet:agent-token director@venue.ru --list         # показать активные
 */
class IssueAgentTokenCommand extends Command
{
    protected $signature = 'nabilet:agent-token
        {email : E-mail staff-пользователя, от имени которого работает агент}
        {--name=AI agent : Название токена (видно владельцу в списке)}
         {--abilities=agent:read : Список полномочий через запятую}
        {--days= : Срок действия токена в днях (1..365; по умолчанию бессрочно)}
        {--revoke-all : Отозвать ВСЕ agent-токены и выйти (для инцидента; новый не выпускается)}
        {--rotate : Отозвать прежние agent-токены и выпустить новый}
        {--list : Только показать активные agent-токены, ничего не выпускать}';

    protected $description = 'Выпустить (или отозвать) Bearer-токен ИИ-агента с ability agent:read';

    public function handle(): int
    {
        $email = trim((string) $this->argument('email'));

        /** @var User|null $user */
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error(sprintf('Пользователь с e-mail %s не найден.', $email));

            return self::FAILURE;
        }

        if (! StaffRole::isStaff($user)) {
            $this->error(sprintf(
                'Пользователь %s не является администратором организации — агентские токены выпускаются только администраторам.',
                $email,
            ));

            return self::FAILURE;
        }

        if ($this->option('list')) {
            $this->showTokens($user);

            return self::SUCCESS;
        }

        if ($this->option('revoke-all')) {
            // Инцидент: доступ должен исчезнуть полностью. Раньше эта команда
            // отзывала старые токены и ТУТ ЖЕ выпускала новый — документация
            // обещала «все токены отозваны», а в БД оставался живой токен.
            $revoked = $this->revokeAgentTokens($user);
            $this->info(sprintf('Отозвано agent-токенов: %d. Новый токен не выпущен.', $revoked));

            return self::SUCCESS;
        }

        if ($this->option('rotate')) {
            $revoked = $this->revokeAgentTokens($user);
            $this->info(sprintf('Отозвано прежних agent-токенов: %d.', $revoked));
        }

        $name = trim((string) $this->option('name')) ?: 'AI agent';
        $abilities = array_values(array_unique(array_filter(array_map(
            static fn (string $ability): string => trim($ability),
            explode(',', (string) $this->option('abilities')),
        ))));
        if ($abilities === []) {
            $this->error('Укажите хотя бы одно полномочие через --abilities.');

            return self::FAILURE;
        }
        foreach ($abilities as $ability) {
            if (! AgentCapabilities::isKnown($ability)) {
                $this->error('Неизвестное полномочие: ' . $ability);

                return self::FAILURE;
            }
        }
        if (in_array(AgentCapabilities::SYSTEM_READ, $abilities, true) && ! StaffRole::isPlatformAdmin($user)) {
            $this->error('agent:system:read выдаётся только системному администратору (NABILET_PLATFORM_ADMINS).');

            return self::FAILURE;
        }

        $daysOption = $this->option('days');
        $expiresAt = null;
        if ($daysOption !== null && $daysOption !== '') {
            if (preg_match('/^\d+$/', (string) $daysOption) !== 1 || (int) $daysOption < 1 || (int) $daysOption > 365) {
                $this->error('--days должен быть целым числом от 1 до 365.');

                return self::FAILURE;
            }
            $expiresAt = now()->addDays((int) $daysOption);
        }

        $token = $user->createToken($name, $abilities, $expiresAt);

        $this->info('Токен выпущен. Скопируйте его СЕЙЧАС — позже он не показывается:');
        $this->line('');
        $this->line($token->plainTextToken);
        $this->line('');
        $this->line(sprintf(
            'Подключение агента: URL https://ваш-домен/mcp, заголовок Authorization: Bearer <токен>. Срок действия: %s.',
            $expiresAt !== null ? $expiresAt->toIso8601String() : 'бессрочно',
        ));

        return self::SUCCESS;
    }

    private function showTokens(User $user): void
    {
        $tokens = $this->agentTokens($user)
            ->get(['id', 'name', 'created_at', 'expires_at'])
            ->map(fn (object $row): array => [
                'id' => $row->id,
                'name' => (string) $row->name,
                'created_at' => (string) $row->created_at,
                'expires_at' => $row->expires_at !== null ? (string) $row->expires_at : 'бессрочно',
            ]);

        if ($tokens->isEmpty()) {
            $this->line('Активных agent-токенов нет.');

            return;
        }

        $this->table(['id', 'название', 'создан', 'истекает'], $tokens->all());
    }

    private function revokeAgentTokens(User $user): int
    {
        return $this->agentTokens($user)->delete();
    }

    /**
     * Активные agent-токены пользователя (ПАТ с ability `agent:read`).
     *
     * Фильтр по подстроке в `abilities` (JSON-массив, например
     * `["agent:read"]`) безопасен: не существует способности, в которую
     * `agent:read` входит как часть (`agent:reader` не предусмотрен
     * словарём abilities проекта).
     */
    private function agentTokens(User $user): \Illuminate\Database\Query\Builder
    {
        return DB::table('personal_access_tokens')
            ->where('tokenable_type', $user::class)
            ->where('tokenable_id', $user->id)
            ->where('abilities', 'like', '%agent:%');
    }
}
