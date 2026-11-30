<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OAuth 2.1 для MCP: клиенты, одноразовые коды, токены, согласия и аудит.
 *
 * В БД НИКОГДА не попадает открытый код/токен/refresh — только sha256,
 * поэтому утечка дампа не даёт возможности подделать авторизацию. Ключ
 * клиента (для зарегистрированных confidential-клиентов) тоже хранится хэшем.
 *
 * Таблицы приложения (нет в Core spec) — добавляются в allowlist
 * tools/verify-migrations.php. Миграция идемпотентна: на шаред-хостинге
 * прерванную установку часто перезапускают.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('oauth_clients')) {
            Schema::create('oauth_clients', function (Blueprint $table): void {
                $table->id();
                $table->char('public_id', 26);
                $table->text('client_id');
                // Поиск и уникальность по хэшу: client_id может быть длинным
                // HTTPS URL (CIMD), индексировать который как VARCHAR небезопасно
                // на старых MySQL с лимитом длины ключа.
                $table->char('client_id_hash', 64);
                $table->char('client_secret_hash', 64)->nullable();
                $table->string('name', 255);
                $table->string('type', 16)->default('dynamic'); // dynamic|cimd|registered
                $table->json('redirect_uris');
                $table->json('grant_types')->nullable();
                $table->json('response_types')->nullable();
                $table->string('token_endpoint_auth_method', 32)->default('none');
                $table->text('jwks_uri')->nullable();
                $table->unsignedBigInteger('owner_user_id')->nullable();
                $table->json('metadata')->nullable();
                $table->dateTime('last_used_at', 6)->nullable();
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);

                $table->unique('public_id', 'uq_oauth_clients_public_id');
                $table->unique('client_id_hash', 'uq_oauth_clients_client_id_hash');
                $table->index('owner_user_id', 'idx_oauth_clients_owner');
                $table->index('type', 'idx_oauth_clients_type');
            });
        }

        if (! Schema::hasTable('oauth_authorization_codes')) {
            Schema::create('oauth_authorization_codes', function (Blueprint $table): void {
                $table->id();
                $table->char('code_hash', 64);
                $table->char('client_id_hash', 64);
                $table->text('client_id');
                $table->unsignedBigInteger('user_id');
                $table->json('scopes');
                $table->char('code_challenge', 128);
                $table->char('code_challenge_method', 8)->default('S256');
                $table->text('redirect_uri');
                $table->string('resource', 512);
                $table->text('state')->nullable();
                $table->dateTime('expires_at', 6);
                $table->dateTime('used_at', 6)->nullable();
                $table->dateTime('created_at', 6);

                $table->unique('code_hash', 'uq_oauth_codes_hash');
                $table->index('client_id_hash', 'idx_oauth_codes_client');
                $table->index(['user_id', 'expires_at'], 'idx_oauth_codes_user_expiry');
            });
        }

        if (! Schema::hasTable('oauth_access_tokens')) {
            Schema::create('oauth_access_tokens', function (Blueprint $table): void {
                $table->id();
                $table->char('token_hash', 64);
                $table->char('refresh_token_hash', 64)->nullable();
                $table->char('client_id_hash', 64);
                $table->unsignedBigInteger('user_id');
                $table->json('scopes');
                $table->string('audience', 512);
                $table->dateTime('expires_at', 6);
                $table->dateTime('refresh_expires_at', 6)->nullable();
                $table->dateTime('revoked_at', 6)->nullable();
                $table->dateTime('last_used_at', 6)->nullable();
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);

                $table->unique('token_hash', 'uq_oauth_tokens_hash');
                $table->unique('refresh_token_hash', 'uq_oauth_tokens_refresh_hash');
                $table->index('client_id_hash', 'idx_oauth_tokens_client');
                $table->index(['user_id', 'revoked_at'], 'idx_oauth_tokens_user_active');
                $table->index('expires_at', 'idx_oauth_tokens_expiry');
            });
        }

        if (! Schema::hasTable('oauth_consents')) {
            Schema::create('oauth_consents', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->char('client_id_hash', 64);
                $table->text('client_id');
                $table->json('scopes');
                $table->string('resource', 512);
                $table->dateTime('expires_at', 6);
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);

                $table->unique(['user_id', 'client_id_hash'], 'uq_oauth_consents_user_client');
                $table->index('expires_at', 'idx_oauth_consents_expiry');
            });
        }

        if (! Schema::hasTable('oauth_audit')) {
            Schema::create('oauth_audit', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->char('client_id_hash', 64)->nullable();
                $table->string('event', 48);
                $table->json('details')->nullable();
                $table->string('ip', 64)->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->dateTime('created_at', 6);

                $table->index(['event', 'created_at'], 'idx_oauth_audit_event_time');
                $table->index('user_id', 'idx_oauth_audit_user');
            });
        }
    }

    public function down(): void
    {
        // Журнал авторизаций и выданные токены намеренно не удаляются:
        // отзыв доступа должен оставаться проверяемым после отката релиза.
    }
};
