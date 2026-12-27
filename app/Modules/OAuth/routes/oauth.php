<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Nabilet\Modules\OAuth\Http\Controllers\OAuthQaFixtureController;
use Nabilet\Modules\OAuth\Http\Controllers\OAuthRegisterController;
use Nabilet\Modules\OAuth\Http\Controllers\OAuthRevokeController;
use Nabilet\Modules\OAuth\Http\Controllers\OAuthTokenController;

/*
 * Машинные OAuth-endpoints. Подключены из routes/ai.php в группе БЕЗ
 * web middleware: OAuth-клиент не может получить Laravel CSRF-токен.
 * Защита — PKCE, точная сверка redirect_uri, resource/audience и rate limits.
 */
Route::middleware('throttle:oauth-token')->post('oauth/token', [OAuthTokenController::class, 'issue'])
    ->name('oauth.token');
Route::middleware('throttle:oauth-register')->post('oauth/register', [OAuthRegisterController::class, 'register'])
    ->name('oauth.register');
Route::middleware('throttle:oauth-revoke')->post('oauth/revoke', [OAuthRevokeController::class, 'revoke'])
    ->name('oauth.revoke');

// Эфемерные QA-фикстуры CIMD/JWKS (только вне production, создаются
// администратором через /api/v1/admin/oauth/qa-fixture).
Route::get('oauth/qa-fixtures/{id}/client.json', [OAuthQaFixtureController::class, 'clientDocument'])
    ->where('id', '[a-f0-9]{32}')->name('oauth.qa-fixture.client');
Route::get('oauth/qa-fixtures/{id}/jwks.json', [OAuthQaFixtureController::class, 'jwks'])
    ->where('id', '[a-f0-9]{32}')->name('oauth.qa-fixture.jwks');
