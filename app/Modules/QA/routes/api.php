<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Nabilet\Modules\QA\Http\Controllers\Admin\QAController;

// Центр тестирования доступен только системному администратору: тесты с
// изменением данных опасны, а сценарии диагностики раскрывают состояние сервера.
Route::prefix('admin/qa')
    ->middleware(['auth:api', 'admin', \Nabilet\Core\Http\Middleware\EnsurePlatformAdmin::class])
    ->group(function (): void {
        Route::get('/environment', [QAController::class, 'environment']);
        Route::get('/report', [QAController::class, 'report']);
        Route::get('/scenarios', [QAController::class, 'scenarios']);
        Route::get('/runs', [QAController::class, 'runs']);
        Route::post('/runs', [QAController::class, 'run']);
        Route::post('/runs/suite', [QAController::class, 'runSuite']);
        Route::get('/runs/{run}', [QAController::class, 'show'])->where('run', '[a-f0-9]{16}');
        Route::post('/runs/{run}/cancel', [QAController::class, 'cancel'])->where('run', '[a-f0-9]{16}');
        Route::post('/cleanup', [QAController::class, 'cleanup']);
    });
