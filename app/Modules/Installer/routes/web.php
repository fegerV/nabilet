<?php

declare(strict_types=1);

// NOTE: this file is `require`d from routes/web.php (see the installer block
// there), i.e. it is an included route definition, NOT a PSR-4 autoloadable unit.
// A namespace declaration in an included file would make the fully-qualified
// controller name resolve to Nabilet\Modules\Installer\Http\Controllers\... only
// by accident of the declared namespace matching PSR-4; the canonical convention
// for module route files in this project is the global namespace with
// fully-qualified imports. Declaring a namespace here also breaks any tool that
// treats the file as class-less code under PSR-4 rules.
//
// It is loaded from routes/web.php (NOT routes/api.php) on purpose: routes there
// carry no api/v1 prefix, so the wizard stays reachable at the clean URL /install
// instead of /api/v1/install. POST routes are protected by BOTH the one-time
// key from storage/install.key and the standard CSRF token (no exceptions in
// bootstrap/app.php); storage/install.lock removes these routes entirely.

use Illuminate\Support\Facades\Route;
use Nabilet\Modules\Installer\Http\Controllers\InstallerController;

/*
 * Installer Routes
 *
 * Маршруты установщика доступны только если система еще не установлена.
 * После установки доступ блокируется через storage/install.lock
 */

// Web routes для установщика (HTML форма + JSON для fetch из мастера)
Route::middleware(['web'])->group(function () {
    Route::get('/install', [InstallerController::class, 'show'])->name('installer.show');

    // POST-эндпоинты ограничены по частоте: до появления `install.lock` они
    // открыты без аутентификации и CSRF, и без throttle возможна гонка
    // «кто первым установит систему на свои креды» — бот против владельца
    // (аудит установщика W-2).
    Route::post('/install', [InstallerController::class, 'install'])
        ->middleware('throttle:5,1')
        ->name('installer.install');

    // Ранняя проверка одноразового ключа: вызывается на первом шаге мастера,
    // чтобы не заставлять пользователя заполнять БД и админа перед отказом.
    Route::post('/install/verify-key', [InstallerController::class, 'verifyKey'])
        ->middleware('throttle:20,1')
        ->name('installer.verify-key');

    Route::post('/install/test-database', [InstallerController::class, 'testDatabase'])
        ->middleware('throttle:20,1')
        ->name('installer.test-database');

    // Хвост журнала инсталлера для визарда: диагностика без SSH. Живёт
    // только до install.lock (см. InstallerController::recentLog).
    Route::get('/install/log', [InstallerController::class, 'recentLog'])
        ->middleware('throttle:30,1')
        ->name('installer.recent-log');
});
