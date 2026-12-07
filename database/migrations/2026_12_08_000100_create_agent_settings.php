<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Админские переключатели ИИ-агента: диагностический MCP-режим (/mcp-test)
 * и связанные настройки. Хранятся в БД, чтобы на шаред-хостинге их можно
 * было менять без правки .env; значения перекрывают дефолты config/agent.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agent_settings')) {
            return;
        }

        Schema::create('agent_settings', function (Blueprint $table): void {
            $table->string('key', 64);
            $table->string('value', 64);
            $table->dateTime('updated_at', 6)->nullable();

            $table->primary('key', 'pk_agent_settings_key');
        });
    }

    public function down(): void
    {
        // Настройки не удаляются: откат не должен сбрасывать выбор режима.
    }
};
