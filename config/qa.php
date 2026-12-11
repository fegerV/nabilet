<?php

declare(strict_types=1);

return [

    /*
     * Функциональные тесты с изменением данных работают ТОЛЬКО в изолированном
     * окружении: NABILET_QA_SANDBOX=true + отдельная БД qa_sandbox
     * (соединение «qa_sandbox» в config/database.php).
     *
     * Без этого сценарии sandbox возвращают код SANDBOX_NOT_CONFIGURED и не
     * касаются данных установки.
     */
    'sandbox_enabled' => env('NABILET_QA_SANDBOX', false),

    /*
     * Ограничение частоты запусков тестов: максимум за последний час.
     */
    'max_runs_per_hour' => (int) env('NABILET_QA_MAX_RUNS_PER_HOUR', 20),

];
