<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Безопасный журнал входящих MCP-запросов (диагностика внешних блокировок).
 *
 * Храним только нечувствительные данные: метод, маршрут, статус, время
 * обработки, результат и источник. НИКОГДА не храним токены, секреты и
 * полные тела запросов.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mcp_request_logs')) {
            return;
        }

        Schema::create('mcp_request_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('route', 32)->nullable();
            $table->string('method', 8);
            $table->unsignedSmallInteger('status');
            $table->unsignedInteger('duration_ms');
            $table->string('result', 32)->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->string('user_agent_hash', 64)->nullable();
            $table->dateTime('created_at', 6);

            $table->index(['route', 'created_at'], 'idx_mcp_request_logs_route_created');
        });
    }

    public function down(): void
    {
        // Исторический журнал намеренно не удаляется.
    }
};
