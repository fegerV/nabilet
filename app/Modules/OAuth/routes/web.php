<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Nabilet\Modules\OAuth\Http\Controllers\OAuthAuthorizeController;
use Nabilet\Modules\OAuth\Http\Controllers\OAuthMetadataController;

/*
 * Браузерные OAuth-endpoints. Подключены centrally из routes/web.php,
 * внутри web-группы: CSRF включён, доступна сессия для subject consent.
 */
Route::get('.well-known/oauth-protected-resource', [OAuthMetadataController::class, 'protectedResource'])
    ->name('mcp.oauth.protected-resource');
Route::get('.well-known/oauth-protected-resource/mcp', [OAuthMetadataController::class, 'protectedResource'])
    ->name('mcp.oauth.protected-resource.nested');
Route::get('.well-known/oauth-authorization-server', [OAuthMetadataController::class, 'authorizationServer'])
    ->name('mcp.oauth.authorization-server');

Route::middleware('throttle:oauth-authorize')->group(function (): void {
    Route::get('oauth/authorize', [OAuthAuthorizeController::class, 'show'])->name('oauth.authorize');
    Route::post('oauth/authorize/login', [OAuthAuthorizeController::class, 'login'])->name('oauth.authorize.login');
    Route::post('oauth/authorize', [OAuthAuthorizeController::class, 'decide'])->name('oauth.authorize.decide');
});
