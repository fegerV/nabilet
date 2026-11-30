<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Админские переключатели OAuth (CIMD/DCR) без правки .env на хостинге.
 * Значения перекрывают дефолты config/oauth.php и хранятся в БД.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('oauth_settings')) {
            return;
        }

        Schema::create('oauth_settings', function (Blueprint $table): void {
            $table->string('key', 64);
            $table->string('value', 16);
            $table->dateTime('updated_at', 6)->nullable();

            $table->primary('key', 'pk_oauth_settings_key');
        });
    }

    public function down(): void
    {
        // Настройки региона не удаляются: откат не должен сбрасывать выбор
        // механизма регистрации клиентов.
    }
};
