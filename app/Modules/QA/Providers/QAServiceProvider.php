<?php

declare(strict_types=1);

namespace Nabilet\Modules\QA\Providers;

use Illuminate\Support\ServiceProvider;
use Nabilet\Modules\QA\Services\TestRunner;

final class QAServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TestRunner::class);
    }

    public function boot(): void
    {
        // Маршруты модуля подключены централизованно в routes/api.php (внутри
        // группы /api/v1) — загрузка отсюда зарегистрировала бы их дважды.
    }
}
