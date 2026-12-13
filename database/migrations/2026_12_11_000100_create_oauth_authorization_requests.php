<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Серверное хранилище OAuth-транзакций согласия.
 *
 * Раньше pending-запрос лежал в PHP-сессии и удалялся в decide() до выпуска
 * кода: повторный GET/POST с тем же nonce (двойной клик, обновление страницы,
 * ретрай клиента) приводил к `authorize.session_lost / pending_request_missing`.
 *
 * Таблица переносит состояние транзакции на сервер: статусы
 * pending → authenticated → approved → code_issued → exchanged → expired/denied,
 * TTL, и атомарный переход approved → code_issued (ровно один код на nonce).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('oauth_authorization_requests')) {
            Schema::create('oauth_authorization_requests', function (Blueprint $table): void {
                $table->id();
                $table->char('nonce_hash', 64)->unique('uq_oauth_requests_nonce');
                $table->char('client_id_hash', 64);
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('status', 16)->default('pending');
                $table->text('redirect_uri');
                $table->char('code_challenge', 128);
                $table->char('code_challenge_method', 8)->default('S256');
                $table->string('resource', 512);
                $table->json('scopes');
                $table->text('state')->nullable();
                $table->string('session_id', 128)->nullable();
                $table->dateTime('authenticated_at', 6)->nullable();
                $table->dateTime('approved_at', 6)->nullable();
                $table->dateTime('code_issued_at', 6)->nullable();
                $table->dateTime('exchanged_at', 6)->nullable();
                $table->dateTime('expires_at', 6);
                $table->dateTime('created_at', 6);
                $table->dateTime('updated_at', 6);

                $table->index('status', 'idx_oauth_requests_status');
                $table->index('expires_at', 'idx_oauth_requests_expiry');
            });
        }

        // Связь кода с транзакцией согласия (для отметки exchanged и трассировки).
        if (Schema::hasTable('oauth_authorization_codes')
            && ! Schema::hasColumn('oauth_authorization_codes', 'request_nonce_hash')) {
            Schema::table('oauth_authorization_codes', function (Blueprint $table): void {
                $table->char('request_nonce_hash', 64)->nullable()->after('state');
                $table->index('request_nonce_hash', 'idx_oauth_codes_request_nonce');
            });
        }
    }

    public function down(): void
    {
        // Транзакции — временные данные авторизации; при откате релиза их
        // можно удалить без потери токенов и согласий.
        Schema::dropIfExists('oauth_authorization_requests');
    }
};
