<?php

declare(strict_types=1);

namespace Nabilet\Modules\Agent\Mcp;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Nabilet\Modules\Agent\Mcp\Tools\ConfirmAgentActionTool;
use Nabilet\Modules\Agent\Mcp\Tools\ContentTool;
use Nabilet\Modules\Agent\Mcp\Tools\CreateEventTool;
use Nabilet\Modules\Agent\Mcp\Tools\DiagnosticsTool;
use Nabilet\Modules\Agent\Mcp\Tools\PrepareContentTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetApiCapabilitiesTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetApplicationVersionTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetBackupStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetErrorStatisticsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetLastRestoreTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetMcpDiagnosticsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetMigrationStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetOAuthDiagnosticsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetReleaseIdentityTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetSchedulerStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetStorageStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetSystemDiagnosticReportTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetTestCapabilitiesTool;
use Nabilet\Modules\Agent\Mcp\Tools\SearchErrorsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetRestorePlanTool;
use Nabilet\Modules\Agent\Mcp\Tools\ListBackupsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetHallSchemaTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetPageTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetSeoReportTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetSiteSettingsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetThemeSettingsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetCronStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetDatabaseStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetEventTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetFailedJobsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetInstallationReportTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetIntegrationStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetModuleStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetOrderTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetQueueStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetRecentErrorsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetRouteStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetSystemRequirementsTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetSystemStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\GetUpdateStatusTool;
use Nabilet\Modules\Agent\Mcp\Tools\PrepareCreatePageTool;
use Nabilet\Modules\Agent\Mcp\Tools\PrepareUpdateEventTool;
use Nabilet\Modules\Agent\Mcp\Tools\PrepareUpdatePageTool;
use Nabilet\Modules\Agent\Mcp\Tools\PrepareUpdateSeoTool;
use Nabilet\Modules\Agent\Mcp\Tools\PrepareUpdateThemeTool;
use Nabilet\Modules\Agent\Mcp\Tools\PublishSchemaTool;
use Nabilet\Modules\Agent\Mcp\Tools\RefundTool;
use Nabilet\Modules\Agent\Mcp\Tools\RunReadonlySelfcheckTool;
use Nabilet\Modules\Agent\Mcp\Tools\SalesSummaryTool;
use Nabilet\Modules\Agent\Mcp\Tools\SearchEventsTool;
use Nabilet\Modules\Agent\Mcp\Tools\SearchHallsTool;
use Nabilet\Modules\Agent\Mcp\Tools\SearchMediaTool;
use Nabilet\Modules\Agent\Mcp\Tools\SearchOrdersTool;
use Nabilet\Modules\Agent\Mcp\Tools\SearchPagesTool;
use Nabilet\Modules\Agent\Mcp\Tools\SearchVenuesTool;
use Nabilet\Modules\Agent\Mcp\Tools\ValidateEventTool;
use Nabilet\Modules\Agent\Mcp\Tools\ValidateHallSchemaTool;
use Nabilet\Modules\Agent\Mcp\Tools\ValidatePaymentConfigurationTool;
use Nabilet\Modules\Agent\Mcp\Tools\ValidateTicketTemplateTool;
use Nabilet\Modules\QA\Mcp\Tools\CancelTestRunTool;
use Nabilet\Modules\QA\Mcp\Tools\CleanupTestRunTool;
use Nabilet\Modules\QA\Mcp\Tools\CompareTestRunsTool;
use Nabilet\Modules\QA\Mcp\Tools\GetTestArtifactsTool;
use Nabilet\Modules\QA\Mcp\Tools\GetTestEnvironmentStatusTool;
use Nabilet\Modules\QA\Mcp\Tools\GetTestRunLogsTool;
use Nabilet\Modules\QA\Mcp\Tools\GetTestRunResultTool;
use Nabilet\Modules\QA\Mcp\Tools\GetTestRunStatusTool;
use Nabilet\Modules\QA\Mcp\Tools\ListTestRunsTool;
use Nabilet\Modules\QA\Mcp\Tools\ListTestScenariosTool;
use Nabilet\Modules\QA\Mcp\Tools\QATool;
use Nabilet\Modules\QA\Mcp\Tools\RunTestScenarioTool;
use Nabilet\Modules\QA\Mcp\Tools\RunTestSuiteTool;

/**
 * MCP-сервер NABILET для внешнего ИИ-агента.
 *
 * ГРАНИЦЫ (чтение + write с подтверждением человека):
 *
 *   - Read-инструменты объявлены `#[IsReadOnly]` + `#[IsIdempotent]` — клиенты
 *     (Claude, OpenCode) считают их безопасными и не просят подтверждения.
 *
 *   - Write-инструменты (create_event, publish_schema, refund) НЕ read-only:
 *     они лишь готовят действие и сохраняют неизменяемый снимок в agent_actions.
 *     Реально меняют данные только `confirm_agent_action`, и только после того,
 *     как человек одобрил снимок в админке. Для возврата одобрение требует
 *     отдельной фразы REFUND. Аннотации честны: доверие агента — ресурс, который
 *     зарабатывается один раз.
 *
 *   - Полномочия на маршруте (`routes/ai.php`): `auth:sanctum` +
 *     `EnsureAgentAbility` — только staff-токен с ability `agent:read`. Write-
 *     способности (`agent:events:write` и др.) проверятся ВНУТРИ инструментов.
 *
 *   - Скоуп данных: организации владельца токена (`AgentScope`); чужие данные
 *     неотличимы от несуществующих — и при чтении, и при подготовке действия.
 */
#[Name('nabilet-agent')]
#[Version('1.0.0')]
#[Instructions(
    'MCP-сервер билетной системы NABILET. Данные ограничены организациями владельца токена. '
    .'ЧТЕНИЕ: начните с search_events (вернёт public_id), затем get_event — детали и сеансы; '
    .'search_orders/get_order — заказы; sales_summary — сводные продажи. '
    .'ЗАПИСЬ: create_event, publish_schema и refund только ПОДГОТАВЛИВАЮТ действие и возвращают '
    .'action_public_id. Обязательно скажите пользователю резюме действия: администратор одобряет его '
    .'в админке (раздел «ИИ-агент» → «Ожидают подтверждения»); для возврата он вводит REFUND. '
    .'Только после одобрения вызовите confirm_agent_action с action_public_id. '
    .'Никогда не обещайте, что изменение уже применено, пока confirm не вернул результат. '
    .'ДИАГНОСТИКА (только чтение): run_readonly_selfcheck — быстрая проверка; get_system_status, '
    .'get_system_requirements, get_cron_status, get_queue_status, get_recent_errors, get_failed_jobs, '
    .'get_database_status, get_module_status, get_integration_status, get_backup_status, '
    .'get_update_status, get_application_version, get_api_capabilities, get_installation_report, '
    .'get_route_status. Диагностика не содержит секретов и персональных данных. '
    .'КОНТЕНТ И ПРОВЕРКИ (read-only): search_pages → get_page, search_media, '
    .'get_site_settings, get_theme_settings, get_seo_report, search_venues → search_halls → '
    .'get_hall_schema; validate_hall_schema, validate_event, validate_ticket_template, '
    .'validate_payment_configuration. Все данные ограничены организациями владельца токена. '
    .'ПОДГОТОВКА КОНТЕНТА (requires agent:content:write): prepare_create_page, prepare_update_page, '
    .'prepare_update_theme, prepare_update_seo, prepare_update_event — только готовят действие, '
    .'человек одобряет его в админке, затем confirm_agent_action. '
    .'Идентификаторы — public_id (26 символов), не числовые id.'
)]
class NabiletAgentServer extends Server
{
    /**
     * tools/list показывает только те инструменты, на которые у токена есть
     * полномочие. Без этого скрытый инструмент всё равно светится в перечне —
     * разведка перед атакой, даже если tools/call потом вернёт отказ.
     */
    public function createContext(): \Laravel\Mcp\Server\ServerContext
    {
        $user = \Illuminate\Support\Facades\Auth::guard('sanctum')->user() ?? \Illuminate\Support\Facades\Auth::user();
        $allowed = [];
        foreach ($this->tools as $toolClass) {
            $capability = $this->requiredCapability($toolClass);
            if ($capability === null || \Nabilet\Modules\Agent\Support\AgentCapabilities::has($user, $capability)) {
                // OpenAI/MCP клиенты включают UI привязки только когда у
                // КАЖДОГО инструмента объявлен securitySchemes. Передаём
                // реальный экземпляр с _meta — ServerContext принимает и их.
                /** @var \Laravel\Mcp\Server\Tool $instance */
                $instance = app($toolClass);
                $scope = \Nabilet\Modules\OAuth\Support\OAuthScopeService::scopeForCapability($capability ?? '');
                $instance->setMeta('securitySchemes', [[
                    'type' => 'oauth2',
                    'scopes' => $scope === null ? [] : [$scope],
                ]]);
                $allowed[] = $instance;
            }
        }
        $configured = $this->tools;
        /** @phpstan-ignore-next-line ServerContext accepts Tool instances as well as class strings. */
        $this->tools = $allowed;
        try {
            return parent::createContext();
        } finally {
            $this->tools = $configured;
        }
    }

    private function requiredCapability(string $class): ?string
    {
        $capabilities = \Nabilet\Modules\Agent\Support\AgentCapabilities::class;

        if (is_subclass_of($class, DiagnosticsTool::class)) {
            $method = new \ReflectionMethod($class, 'section');
            $section = (string) $method->invoke(new $class());
            return in_array($section, ['applicationVersion', 'apiCapabilities'], true)
                ? $capabilities::READ
                : $capabilities::SYSTEM_READ;
        }
        if (is_subclass_of($class, ContentTool::class)) {
            return $capabilities::CONTENT_READ;
        }
        if (is_subclass_of($class, PrepareContentTool::class)) {
            return $capabilities::CONTENT_WRITE;
        }
        if (is_subclass_of($class, QATool::class)) {
            return $class::neededCapability();
        }

        return match ($class) {
            SalesSummaryTool::class, SearchEventsTool::class, GetEventTool::class,
            SearchOrdersTool::class, GetOrderTool::class => $capabilities::READ,
            CreateEventTool::class => $capabilities::EVENTS_WRITE,
            PublishSchemaTool::class => $capabilities::SCHEMAS_PUBLISH,
            RefundTool::class => $capabilities::REFUNDS_WRITE,
            ConfirmAgentActionTool::class => $capabilities::ACTIONS_CONFIRM,
            default => null,
        };
    }

    /**
     * The tools registered with this MCP server.
     *
     * @var array<int, class-string<\Laravel\Mcp\Server\Tool>>
     */
    protected array $tools = [
        SalesSummaryTool::class,
        SearchEventsTool::class,
        GetEventTool::class,
        SearchOrdersTool::class,
        GetOrderTool::class,
        CreateEventTool::class,
        PublishSchemaTool::class,
        RefundTool::class,
        ConfirmAgentActionTool::class,
        // Диагностика (read-only, без секретов и персональных данных).
        GetApplicationVersionTool::class,
        GetSystemStatusTool::class,
        GetSystemRequirementsTool::class,
        GetCronStatusTool::class,
        GetQueueStatusTool::class,
        GetRecentErrorsTool::class,
        GetFailedJobsTool::class,
        GetDatabaseStatusTool::class,
        GetModuleStatusTool::class,
        GetIntegrationStatusTool::class,
        GetBackupStatusTool::class,
        ListBackupsTool::class,
        GetLastRestoreTool::class,
        GetRestorePlanTool::class,
        GetUpdateStatusTool::class,
        GetApiCapabilitiesTool::class,
        GetInstallationReportTool::class,
        RunReadonlySelfcheckTool::class,
        GetRouteStatusTool::class,
        // Расширенная диагностика (read-only, без секретов).
        GetReleaseIdentityTool::class,
        GetMigrationStatusTool::class,
        GetStorageStatusTool::class,
        GetSchedulerStatusTool::class,
        GetOAuthDiagnosticsTool::class,
        GetMcpDiagnosticsTool::class,
        GetErrorStatisticsTool::class,
        SearchErrorsTool::class,
        GetTestCapabilitiesTool::class,
        GetSystemDiagnosticReportTool::class,
        // Контент и валидаторы (read-only, organization scope).
        SearchPagesTool::class,
        GetPageTool::class,
        SearchMediaTool::class,
        GetSiteSettingsTool::class,
        GetThemeSettingsTool::class,
        GetSeoReportTool::class,
        SearchVenuesTool::class,
        SearchHallsTool::class,
        GetHallSchemaTool::class,
        ValidateHallSchemaTool::class,
        ValidateEventTool::class,
        ValidateTicketTemplateTool::class,
        ValidatePaymentConfigurationTool::class,
        // Подготовка контентных изменений (write, только после одобрения человеком).
        PrepareCreatePageTool::class,
        PrepareUpdatePageTool::class,
        PrepareUpdateThemeTool::class,
        PrepareUpdateSeoTool::class,
        PrepareUpdateEventTool::class,
        // QA / Testing Center (agent:tests:read / agent:tests:run).
        ListTestScenariosTool::class,
        GetTestEnvironmentStatusTool::class,
        RunTestScenarioTool::class,
        RunTestSuiteTool::class,
        GetTestRunStatusTool::class,
        GetTestRunResultTool::class,
        GetTestRunLogsTool::class,
        GetTestArtifactsTool::class,
        ListTestRunsTool::class,
        CancelTestRunTool::class,
        CleanupTestRunTool::class,
        CompareTestRunsTool::class,
    ];
}
