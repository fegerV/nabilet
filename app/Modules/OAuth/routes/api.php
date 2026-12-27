<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Nabilet\Core\Http\Middleware\EnsurePlatformAdmin;
use Nabilet\Modules\OAuth\Http\Controllers\Admin\OAuthAdminController;
use Nabilet\Modules\OAuth\Http\Controllers\OAuthQaFixtureController;

/*
 * Управление OAuth из админки — под обычной Bearer-сессией администратора.
 * Настройки сервера и клиенты — только системный администратор, чтобы
 * рядовой админ организации не мог создать клиент с системными scope.
 */
Route::prefix('admin/oauth')->middleware(['auth:api', 'admin'])->group(function (): void {
    Route::get('authorizations', [OAuthAdminController::class, 'authorizations']);
    Route::delete('authorizations/{token}', [OAuthAdminController::class, 'revokeAuthorization'])->whereNumber('token');
    Route::get('consents', [OAuthAdminController::class, 'consents']);
    Route::delete('consents/{consent}', [OAuthAdminController::class, 'revokeConsent'])->whereNumber('consent');
    Route::get('audit', [OAuthAdminController::class, 'audit']);
    Route::get('instructions', [OAuthAdminController::class, 'instructions']);

    Route::middleware(EnsurePlatformAdmin::class)->group(function (): void {
        Route::get('settings', [OAuthAdminController::class, 'settings']);
        Route::patch('settings', [OAuthAdminController::class, 'updateSettings']);
        Route::post('cimd/probe', [OAuthAdminController::class, 'probeCimd']);
        Route::get('clients', [OAuthAdminController::class, 'clients']);
        Route::post('clients', [OAuthAdminController::class, 'createClient']);
        Route::delete('clients/{client}', [OAuthAdminController::class, 'deleteClient'])->whereNumber('client');
        Route::get('diagnostics', [OAuthAdminController::class, 'diagnostics']);
        Route::post('qa-fixture', [OAuthQaFixtureController::class, 'create']);
        Route::delete('qa-fixture/{id}', [OAuthQaFixtureController::class, 'delete'])
            ->where('id', '[a-f0-9]{32}');
    });
});
