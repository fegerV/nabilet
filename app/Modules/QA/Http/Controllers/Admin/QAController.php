<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nabilet\Core\Errors\ValidationError;
use Nabilet\Modules\Agent\Services\AgentDiagnostics;
use Nabilet\Modules\QA\Jobs\RunTestScenarioJob;
use Nabilet\Modules\QA\Jobs\RunTestSuiteJob;
use Nabilet\Modules\QA\Services\TestRunner;
use Nabilet\Modules\QA\Support\FrontendErrorStore;
use Nabilet\Modules\QA\Support\TestRunStore;
use Nabilet\Modules\QA\Support\TestScenarioRegistry;

/**
 * Admin API центра тестирования.
 *
 * Доступ: системный администратор (auth:api + admin + EnsurePlatformAdmin —
 * накладывается в routes/api.php). Агент управляет тестами через MCP-инструменты
 * с отдельными полномочиями agent:tests:read / agent:tests:run.
 */
final class QAController extends Controller
{
    public function __construct(private readonly TestRunner $runner)
    {
    }

    public function environment(): JsonResponse
    {
        return response()->json(['data' => $this->runner->sandboxEnvironment()]);
    }

    /**
     * Единый обезличенный JSON-отчёт для экспорта из QA Center.
     *
     * Собирается из того же `AgentDiagnostics`, что и MCP-отчёт, чтобы не
     * держать вторую копию правил маскирования. Дополнительно добавляет
     * состояние модулей, маршрутов и результаты QA-запусков (уже
     * прогнанные через `TestRunStore::sanitize`). Отдаётся файлом и не
     * кешируется: конфигурация и версия меняются после обновлений.
     */
    public function report(AgentDiagnostics $diagnostics): JsonResponse
    {
        $report = $diagnostics->systemDiagnosticReport();
        $report['modules'] = $diagnostics->moduleStatus();
        $report['routes'] = $diagnostics->routeStatus();
        $report['qa'] = [
            'sandbox' => $this->runner->sandboxEnvironment(),
            'scenarios' => TestScenarioRegistry::all(),
            'runs' => TestRunStore::sanitize(TestRunStore::all(20)),
        ];
        $report['frontend_errors'] = FrontendErrorStore::recent(20);
        $report['exported_at'] = now()->toIso8601String();
        $report['note'] = 'Отчёт обезличен: секреты, токены и персональные данные исключены.';

        return response()->json($report, 200, [
            'Content-Disposition' => 'attachment; filename="nabilet-qa-report-'
                . gmdate('Ymd-His') . '.json"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /**
     * Последние обезличенные ошибки фронтенда (новые первыми).
     */
    public function frontendErrors(Request $request): JsonResponse
    {
        $limit = max(1, min(200, (int) $request->input('limit', 50)));

        return response()->json(['data' => FrontendErrorStore::recent($limit)]);
    }

    private function assertRateLimit(): void
    {
        $max = max(1, (int) config('qa.max_runs_per_hour', 20));
        if (TestRunStore::countCreatedWithin(3600) >= $max) {
            throw new ValidationError(['runs' => ['Превышен лимит запусков тестов: ' . $max . ' в час.']]);
        }
    }

    public function scenarios(): JsonResponse
    {
        return response()->json(['data' => TestScenarioRegistry::all()]);
    }

    public function runs(Request $request): JsonResponse
    {
        $limit = (int) $request->input('limit', 20);
        $limit = max(1, min(200, $limit));

        return response()->json(['data' => TestRunStore::all($limit)]);
    }

    public function run(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'scenario' => ['required', 'string'],
        ]);
        $scenario = (string) $validated['scenario'];

        $this->assertRateLimit();
        if (! TestScenarioRegistry::exists($scenario)) {
            throw new ValidationError(['scenario' => ['Неизвестный сценарий.']]);
        }
        if (TestScenarioRegistry::mutates($scenario) && $request->input('confirm') !== 'TEST') {
            throw new ValidationError(['confirm' => ['Для сценария с изменением данных подтвердите запуск фразой TEST.']]);
        }

        $steps = TestScenarioRegistry::get($scenario)['steps'] ?? [];
        $run = TestRunStore::create($scenario, array_values(array_map(
            static fn (string $label): array => ['label' => $label, 'state' => 'pending', 'detail' => ''],
            $steps,
        )), (string) (TestScenarioRegistry::get($scenario)['mode'] ?? ''));

        RunTestScenarioJob::dispatch($run['id'], $scenario, (int) $request->user()->getAuthIdentifier());

        return response()->json(['data' => ['id' => $run['id'], 'scenario' => $scenario, 'state' => TestRunStore::STATE_QUEUED]], 202);
    }

    public function runSuite(Request $request): JsonResponse
    {
        $this->assertRateLimit();
        $validated = $request->validate([
            'scenarios' => ['required', 'array', 'min:1', 'max:20'],
            'scenarios.*' => ['required', 'string'],
        ]);
        $scenarios = array_values(array_unique($validated['scenarios']));
        foreach ($scenarios as $scenario) {
            if (! TestScenarioRegistry::exists($scenario)) {
                throw new ValidationError(['scenarios' => ['Неизвестный сценарий: ' . $scenario . '.']]);
            }
            if (TestScenarioRegistry::mutates($scenario) && $request->input('confirm') !== 'TEST') {
                throw new ValidationError(['confirm' => ['Для сценария с изменением данных подтвердите запуск фразой TEST.']]);
            }
        }

        $suiteId = TestRunStore::newId();
        $suite = [
            'id' => $suiteId,
            'scenario' => 'suite',
            'mode' => 'suite',
            'suite' => true,
            'state' => TestRunStore::STATE_QUEUED,
            'steps' => array_map(static fn (string $s): array => ['label' => $s, 'state' => 'pending', 'detail' => ''], $scenarios),
            'current_step' => null,
            'progress' => 0,
            'heartbeat_at' => now()->toIso8601String(),
            'started_at' => null,
            'finished_at' => null,
            'result' => null,
            'error' => null,
            'created_at' => now()->toIso8601String(),
        ];
        TestRunStore::write($suite);

        RunTestSuiteJob::dispatch($suiteId, $scenarios, (int) $request->user()->getAuthIdentifier());

        return response()->json(['data' => ['id' => $suiteId, 'state' => TestRunStore::STATE_QUEUED, 'scenarios' => $scenarios]], 202);
    }

    public function show(string $runId): JsonResponse
    {
        $run = TestRunStore::read($runId);
        if ($run === null) {
            throw new ValidationError(['run' => ['Запуск не найден.']]);
        }

        return response()->json(['data' => $run]);
    }

    public function cancel(string $runId): JsonResponse
    {
        $run = TestRunStore::read($runId);
        if ($run === null) {
            throw new ValidationError(['run' => ['Запуск не найден.']]);
        }
        if (in_array($run['state'], [TestRunStore::STATE_DONE, TestRunStore::STATE_FAILED, TestRunStore::STATE_CANCELLED], true)) {
            throw new ValidationError(['run' => ['Запуск уже завершён.']]);
        }
        $run['state'] = TestRunStore::STATE_CANCELLED;
        $run['finished_at'] = now()->toIso8601String();
        $run['error'] = 'cancelled';
        TestRunStore::write($run);

        return response()->json(['data' => $run]);
    }

    public function cleanup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'run_id' => ['required', 'string'],
        ]);
        $run = TestRunStore::read((string) $validated['run_id']);
        if ($run === null) {
            throw new ValidationError(['run' => ['Запуск не найден.']]);
        }
        if (in_array($run['state'], [TestRunStore::STATE_QUEUED, TestRunStore::STATE_RUNNING], true)) {
            throw new ValidationError(['run' => ['Нельзя удалить активный запуск: сначала отмените его.']]);
        }
        if (($run['mode'] ?? '') !== TestScenarioRegistry::MODE_SANDBOX && ($run['mode'] ?? '') !== 'suite') {
            throw new ValidationError(['run' => ['Очистка доступна только для sandbox-запусков.']]);
        }
        if (! $this->runner->sandboxEnvironment()['enabled']) {
            throw new ValidationError(['sandbox' => ['Sandbox не настроен.']]);
        }
        if (TestRunStore::delete((string) $validated['run_id'])) {
            return response()->json(['data' => ['deleted' => true]]);
        }

        return response()->json(['data' => ['deleted' => false]]);
    }
}
