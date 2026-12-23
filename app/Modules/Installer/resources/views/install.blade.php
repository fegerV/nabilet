@php($installBase = rtrim(request()->getBaseUrl(), '/'))
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#4f46e5">
    <base href="{{ $installBase }}/">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Установка Nabilet — мастер настройки</title>

    <!-- Установщик самодостаточен: скрипт Tailwind лежит в корне docroot
         (public/installer-tailwind.js -> /installer-tailwind.js в архиве),
         чтобы мастер не зависел от внешних CDN, недоступных из некоторых сетей.
         Шрифт: Inter, если установлен локально, иначе системный стек (fallback). -->
    <script src="{{ $installBase }}/installer-tailwind.js"></script>
    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    fontFamily: { sans: ['Inter', 'system-ui', 'Segoe UI', 'sans-serif'] },
                    colors: {
                        brand: {
                            50: '#eef2ff', 100: '#e0e7ff', 200: '#c7d2fe',
                            500: '#6366f1', 600: '#4f46e5', 700: '#4338ca', 800: '#3730a3'
                        }
                    },
                    boxShadow: {
                        card: '0 10px 40px -12px rgba(79,70,229,0.25)',
                        soft: '0 1px 3px rgba(15,23,42,0.08), 0 8px 24px -10px rgba(15,23,42,0.12)'
                    }
                }
            }
        }
    </script>
    <!-- Применяем тему ДО отрисовки, чтобы не было вспышки светлой темы -->
    <script>
        (function () {
            try {
                var t = localStorage.getItem('installer-theme');
                if (!t) t = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
                if (t === 'dark') document.documentElement.classList.add('dark');
            } catch (e) {}
        })();
    </script>
    <style>
        html { scroll-behavior: smooth; }
        body { font-family: 'Inter', system-ui, sans-serif; }

        /* Плавное появление шагов */
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .animate-pane { animation: fadeIn .38s cubic-bezier(.16,1,.3,1); }

        /* Декор левой панели */
        .blob {
            position: absolute; border-radius: 9999px; filter: blur(60px); opacity: .45;
            background: radial-gradient(circle at 30% 30%, #a5b4fc, transparent 70%);
        }

        /* Индикаторы степпера */
        .step-dot { transition: all .35s cubic-bezier(.16,1,.3,1); }
        .step-dot.is-active {
            background: rgba(255,255,255,.18);
            border-color: #fff; color: #fff;
            box-shadow: 0 0 0 6px rgba(255,255,255,.12);
        }
        .step-dot.is-completed { background: #fff; border-color: #fff; color: #4f46e5; }
        .step-dot.is-inactive { border-color: rgba(255,255,255,.35); color: rgba(255,255,255,.55); }
        .step-title.is-active { color: #fff; }
        .step-title.is-inactive { color: rgba(255,255,255,.55); }
        .step-line.is-completed { background: #fff; }

        /* Поля ввода */
        .field {
            width: 100%; border-radius: .75rem; border: 1px solid #e2e8f0;
            background: #fff; padding: .7rem .9rem; font-size: .925rem; color: #0f172a;
            transition: border-color .2s, box-shadow .2s; outline: none;
        }
        .field::placeholder { color: #94a3b8; }
        .field:focus {
            border-color: #6366f1;
            box-shadow: 0 0 0 4px rgba(99,102,241,.15);
        }
        .field.is-invalid {
            border-color: #fb7185;
            box-shadow: 0 0 0 4px rgba(244,63,94,.12);
        }

        /* Кнопки */
        .btn {
            display: inline-flex; align-items: center; justify-content: center; gap: .5rem;
            border-radius: .75rem; font-weight: 600; font-size: .95rem;
            padding: .7rem 1.4rem; transition: transform .12s, box-shadow .2s, background .2s;
            cursor: pointer; border: 1px solid transparent;
        }
        .btn:active { transform: translateY(1px); }
        .btn-primary {
            background: linear-gradient(135deg, #6366f1, #8b5cf6);
            color: #fff; box-shadow: 0 8px 20px -8px rgba(99,102,241,.6);
        }
        .btn-primary:hover { box-shadow: 0 12px 26px -8px rgba(99,102,241,.7); }
        .btn-primary:disabled { opacity: .55; cursor: not-allowed; box-shadow: none; }
        .btn-ghost { background: #f1f5f9; color: #475569; border-color: #e2e8f0; }
        .btn-ghost:hover { background: #e9eef5; }

        /* Сила пароля */
        .pw-bar { height: 6px; border-radius: 9999px; background: #e2e8f0; overflow: hidden; }
        .pw-bar > span { display: block; height: 100%; width: 0; transition: width .3s, background .3s; }

        /* Успех */
        @keyframes pop { 0% { transform: scale(.4); opacity: 0; } 60% { transform: scale(1.08); } 100% { transform: scale(1); opacity: 1; } }
        .success-pop { animation: pop .5s cubic-bezier(.16,1,.3,1); }
        .confetti { position: absolute; width: 9px; height: 14px; top: -20px; opacity: 0; border-radius: 2px; }
        @keyframes fall {
            0% { opacity: 1; transform: translateY(0) rotate(0); }
            100% { opacity: 0; transform: translateY(160px) rotate(360deg); }
        }

        /* Плавное появление проверок */
        @keyframes slideIn { from { opacity: 0; transform: translateX(-8px); } to { opacity: 1; transform: none; } }
        .req-item { animation: slideIn .3s ease both; }

        /* Кастомный скролл */
        .nice-scroll::-webkit-scrollbar { width: 8px; }
        .nice-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 9999px; }

        /* ===== Тёмная тема: нативные оверрайды кастомных классов ===== */
        .dark body { color-scheme: dark; }
        .dark .field { background: #0b1220; border-color: #334155; color: #e2e8f0; }
        .dark .field::placeholder { color: #64748b; }
        .dark .field:focus { border-color: #818cf8; box-shadow: 0 0 0 4px rgba(129,140,248,.22); }
        .dark .field.is-invalid { border-color: #fb7185; box-shadow: 0 0 0 4px rgba(244,63,94,.18); }
        .dark .btn-ghost { background: #1e293b; color: #e2e8f0; border-color: #334155; }
        .dark .btn-ghost:hover { background: #273449; }
        .dark .pw-bar { background: #334155; }
        .dark .nice-scroll::-webkit-scrollbar-thumb { background: #475569; }
    </style>
</head>

<body class="min-h-screen bg-slate-50 text-slate-800 antialiased selection:bg-brand-200 dark:bg-slate-950 dark:text-slate-100">

    <!-- Переключатель темы -->
    <button id="theme-toggle" type="button" onclick="toggleTheme()" aria-label="Переключить тему"
            class="fixed right-4 top-4 z-50 grid h-10 w-10 place-items-center rounded-full border border-black/5 bg-white/70 text-slate-600 shadow-sm backdrop-blur transition hover:bg-white dark:border-white/10 dark:bg-slate-800/70 dark:text-slate-300">
        <svg class="moon h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8Z"/></svg>
        <svg class="sun hidden h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="4"/><path stroke-linecap="round" d="M12 2v2m0 16v2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4M2 12h2m16 0h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
    </button>

    <div class="min-h-screen lg:grid lg:grid-cols-[minmax(300px,400px)_1fr]">

        <!-- ============ ЛЕВАЯ БРЕНД-ПАНЕЛЬ ============ -->
        <aside class="relative hidden overflow-hidden bg-gradient-to-br from-brand-700 via-brand-600 to-violet-600 dark:from-indigo-900 dark:via-indigo-800 dark:to-violet-800 lg:flex lg:flex-col lg:justify-between p-10 text-white">
            <div class="blob w-72 h-72 -top-10 -left-10"></div>
            <div class="blob w-80 h-80 bottom-0 right-0" style="background:radial-gradient(circle at 70% 70%, #c4b5fd, transparent 70%);"></div>

            <div class="relative">
                <div class="flex items-center gap-3">
                    <div class="grid h-11 w-11 place-items-center rounded-2xl bg-white/15 ring-1 ring-white/25 backdrop-blur">
                        <svg viewBox="0 0 24 24" fill="none" class="h-6 w-6 text-white" stroke="currentColor" stroke-width="1.8">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 8a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4V8Z"/>
                            <path stroke-linecap="round" stroke-linejoin="round" d="M14 6v12" stroke-dasharray="2 2"/>
                        </svg>
                    </div>
                    <div>
                        <p class="text-lg font-extrabold tracking-tight">Nabilet</p>
                        <p class="text-xs text-white/60 -mt-0.5">Билеты и мероприятия</p>
                    </div>
                </div>

                <h1 class="mt-12 text-3xl font-extrabold leading-tight">Добро пожаловать в мастер установки</h1>
                <p class="mt-3 text-sm leading-relaxed text-white/70">
                    Несколько шагов — и ваша система продажи билетов будет готова к работе.
                    Все настройки можно изменить позже в панели администратора.
                </p>
            </div>

            <!-- Вертикальный степпер -->
            <ol class="relative mt-10 space-y-1">
                <li class="flex gap-4" data-step="1">
                    <div class="flex flex-col items-center">
                        <div class="step-dot is-active grid h-9 w-9 place-items-center rounded-full border-2 text-sm font-bold">1</div>
                        <div class="step-line is-inactive h-7 w-0.5 bg-white/25 my-1.5"></div>
                    </div>
                    <div class="pb-7">
                        <p class="step-title is-active text-sm font-semibold">Требования</p>
                        <p class="text-xs text-white/55">Проверка сервера</p>
                    </div>
                </li>
                <li class="flex gap-4" data-step="2">
                    <div class="flex flex-col items-center">
                        <div class="step-dot is-inactive grid h-9 w-9 place-items-center rounded-full border-2 text-sm font-bold">2</div>
                        <div class="step-line is-inactive h-7 w-0.5 bg-white/25 my-1.5"></div>
                    </div>
                    <div class="pb-7">
                        <p class="step-title is-inactive text-sm font-semibold">База данных</p>
                        <p class="text-xs text-white/55">Подключение и название</p>
                    </div>
                </li>
                <li class="flex gap-4" data-step="3">
                    <div class="flex flex-col items-center">
                        <div class="step-dot is-inactive grid h-9 w-9 place-items-center rounded-full border-2 text-sm font-bold">3</div>
                        <div class="step-line is-inactive h-7 w-0.5 bg-white/25 my-1.5"></div>
                    </div>
                    <div class="pb-7">
                        <p class="step-title is-inactive text-sm font-semibold">Администратор</p>
                        <p class="text-xs text-white/55">Учётная запись входа</p>
                    </div>
                </li>
                <li class="flex gap-4" data-step="4">
                    <div class="flex flex-col items-center">
                        <div class="step-dot is-inactive grid h-9 w-9 place-items-center rounded-full border-2 text-sm font-bold">4</div>
                    </div>
                    <div>
                        <p class="step-title is-inactive text-sm font-semibold">Готово</p>
                        <p class="text-xs text-white/55">Завершение установки</p>
                    </div>
                </li>
            </ol>

            <p class="relative text-xs text-white/50">© {{ date('Y') }} Nabilet. Установка one-time.</p>
        </aside>

        <!-- ============ ПРАВАЯ ПАНЕЛЬ ФОРМЫ ============ -->
        <main class="flex min-h-screen items-center justify-center p-5 sm:p-10">
            <div class="w-full max-w-xl">

                <!-- Мобильный заголовок + прогресс -->
                <div class="mb-6 lg:hidden">
                    <div class="flex items-center gap-2.5">
                        <div class="grid h-9 w-9 place-items-center rounded-xl bg-brand-600 text-white dark:bg-brand-500">
                            <svg viewBox="0 0 24 24" fill="none" class="h-5 w-5" stroke="currentColor" stroke-width="1.8">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 8a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4V8Z"/>
                            </svg>
                        </div>
                        <p class="font-extrabold text-slate-900 dark:text-white">Nabilet</p>
                    </div>
                    <div class="mt-4 h-1.5 w-full overflow-hidden rounded-full bg-slate-200 dark:bg-slate-800">
                        <div id="mobile-progress" class="h-full rounded-full bg-gradient-to-r from-brand-500 to-violet-500 transition-all duration-500" style="width:25%"></div>
                    </div>
                    <p class="mt-1.5 text-xs font-medium text-slate-500 dark:text-slate-400">Шаг <span id="mobile-step">1</span> из 4</p>
                </div>

                <!-- Шапка (десктоп) -->
                <div class="mb-6 hidden lg:block">
                    <h2 class="text-2xl font-extrabold text-slate-900 dark:text-white">Установка системы</h2>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Заполните данные — всё остальное мастер сделает сам.</p>
                </div>

                <!-- ===================== STEP 1: ТРЕБОВАНИЯ ===================== -->
                <section id="step1" class="step-pane animate-pane">
                    <div class="rounded-2xl bg-white p-6 shadow-soft dark:border dark:border-slate-800 dark:bg-slate-900 sm:p-7">
                        <div class="flex items-center justify-between">
                            <h3 class="text-lg font-bold text-slate-900 dark:text-white">Проверка требований сервера</h3>
                            <span id="req-summary" class="hidden rounded-full px-3 py-1 text-xs font-semibold"></span>
                        </div>
                        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Мастер проверит окружение автоматически.</p>

                        <div id="requirements-list" class="mt-5 space-y-2.5 nice-scroll" style="max-height:340px;overflow:auto">
                            <div class="flex items-center gap-3 rounded-xl border border-slate-100 bg-slate-50 px-4 py-3 text-sm text-slate-400 dark:border-slate-800 dark:bg-slate-800/60 dark:text-slate-500">
                                <svg class="h-4 w-4 animate-spin text-brand-500" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z"/></svg>
                                Загрузка проверок…
                            </div>
                        </div>

                        <div id="requirements-error" class="mt-4 hidden rounded-xl border border-rose-200 bg-rose-50 p-4 dark:border-rose-500/30 dark:bg-rose-500/10">
                            <p class="text-sm font-semibold text-rose-700 dark:text-rose-300">Обнаружены проблемы:</p>
                            <ul id="requirements-error-list" class="mt-1.5 list-disc pl-5 text-sm text-rose-600 dark:text-rose-300/90"></ul>
                        </div>

                        <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 dark:border-amber-500/30 dark:bg-amber-500/10">
                            <p class="text-sm font-semibold text-amber-800 dark:text-amber-200">Ключ установки (обязательно)</p>
                            <p class="mt-1 text-xs text-amber-700 dark:text-amber-300">{{ $installKey['hint'] }}</p>
                            <input id="install-key" autocomplete="off" spellcheck="false"
                                   placeholder="Содержимое {{ $installKey['file'] }}"
                                   oninput="syncInstallKey(this.value)"
                                   onblur="if (this.value.trim()) checkInstallKey()"
                                   class="field mt-3 font-mono text-xs">
                            <p id="install-key-error" class="mt-2 hidden text-xs text-rose-600"></p>
                            @if (!empty($partialInstall))
                                <p class="mt-3 text-xs text-amber-800 dark:text-amber-200">
                                    Предыдущая установка прервалась на шаге
                                    <code>{{ e($partialInstall['step'] ?? 'unknown') }}</code>.
                                    Можно повторить с теми же данными.
                                </p>
                            @endif
                        </div>
                    </div>

                    <div class="mt-6 flex justify-end">
                        <button id="next-step1-btn" onclick="goToStep(2)" class="btn btn-primary hidden">
                            Продолжить
                            <svg viewBox="0 0 24 24" fill="none" class="h-4 w-4" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14M13 6l6 6-6 6"/></svg>
                        </button>
                    </div>
                </section>

                <!-- ===================== STEP 2: БАЗА ДАННЫХ ===================== -->
                <section id="step2" class="step-pane hidden">
                    <div class="rounded-2xl bg-white p-6 shadow-soft dark:border dark:border-slate-800 dark:bg-slate-900 sm:p-7">
                        <h3 class="text-lg font-bold text-slate-900 dark:text-white">Подключение к базе данных</h3>
                        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Данные из панели управления хостингом.</p>

                        <!-- Режим мастера. «Восстановление» не требует пустой
                             установки: схема и данные приходят из архива. -->
                        <div class="mt-4 grid grid-cols-1 gap-2.5 sm:grid-cols-3" role="radiogroup" aria-label="Режим установки">
                            <label class="mode-card cursor-pointer rounded-xl border-2 border-indigo-500 bg-indigo-50/60 p-3 dark:border-indigo-400 dark:bg-indigo-500/10">
                                <input type="radio" name="install_mode" value="fresh" checked onchange="setInstallMode('fresh')" class="sr-only">
                                <span class="block text-sm font-semibold text-slate-800 dark:text-slate-100">Новая установка</span>
                                <span class="mt-1 block text-xs text-slate-500 dark:text-slate-400">Чистая база, администратор и каталоги создаются мастером.</span>
                            </label>
                            <label class="mode-card cursor-pointer rounded-xl border-2 border-slate-200 p-3 dark:border-slate-700">
                                <input type="radio" name="install_mode" value="restore" onchange="setInstallMode('restore')" class="sr-only">
                                <span class="block text-sm font-semibold text-slate-800 dark:text-slate-100">Восстановление</span>
                                <span class="mt-1 block text-xs text-slate-500 dark:text-slate-400">Из архива копии: база и файлы приходят из него.</span>
                            </label>
                            <label class="mode-card cursor-pointer rounded-xl border-2 border-slate-200 p-3 dark:border-slate-700">
                                <input type="radio" name="install_mode" value="migrate" onchange="setInstallMode('migrate')" class="sr-only">
                                <span class="block text-sm font-semibold text-slate-800 dark:text-slate-100">Перенос</span>
                                <span class="mt-1 block text-xs text-slate-500 dark:text-slate-400">Существующая база на новом домене или хостинге.</span>
                            </label>
                        </div>
                        <p id="mode-hint" class="mt-2 text-xs text-slate-500 dark:text-slate-400">
                            Мастер создаст базу с нуля. Если у вас уже есть копия или рабочая база — выберите «Восстановление» или «Перенос».
                        </p>

                        <div id="restore-block" class="mt-4 hidden rounded-xl border border-indigo-200 bg-indigo-50/50 p-4 dark:border-indigo-500/30 dark:bg-indigo-500/10">
                            <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Архив резервной копии <span class="text-rose-500">*</span></label>
                            <input name="backup_archive" type="file" accept=".zip,.enc,.sql" class="field file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-600 file:px-3 file:py-1.5 file:text-white">
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Полный архив (.zip), зашифрованная копия (.enc) или дамп базы (.sql).</p>

                            <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div>
                                    <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Ключ шифрования копий</label>
                                    <input name="backup_key" type="password" autocomplete="new-password" class="field" placeholder="Если архив зашифрован">
                                    <p class="mt-1 text-xs text-slate-400">NABILET_BACKUP_ENCRYPTION_KEY прежней установки.</p>
                                </div>
                                <div>
                                    <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Прежний APP_KEY</label>
                                    <input name="app_key" type="password" autocomplete="new-password" class="field" placeholder="base64:… (необязательно)">
                                    <p class="mt-1 text-xs text-slate-400">Нужен, чтобы токены интеграций и cookies остались читаемыми.</p>
                                </div>
                            </div>
                        </div>

                        <div id="migrate-block" class="mt-4 hidden rounded-xl border border-amber-200 bg-amber-50/60 p-4 text-xs text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                            <p class="font-semibold">Перенос без переписывания данных</p>
                            <p class="mt-1">Строки в базе не заменяются. Укажите прежний APP_KEY, чтобы токены интеграций остались рабочими. После переноса проверьте URL вебхуков, OAuth redirect_uri, почту и cron на новом домене.</p>
                            <div class="mt-3">
                                <label class="mb-1.5 block font-medium">Прежний APP_KEY</label>
                                <input name="app_key" type="password" autocomplete="new-password" class="field" placeholder="base64:…">
                            </div>
                        </div>

                        <form id="db-form" class="mt-5 space-y-4" novalidate>
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div class="sm:col-span-2">
                                    <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Хост БД <span class="text-rose-500">*</span></label>
                                    <input name="db_host" required class="field" placeholder="localhost">
                                    <p class="mt-1 text-xs text-slate-400 dark:text-slate-500">Обычно localhost; если не подключается — возьмите значение из панели хостинга.</p>
                                </div>
                                <div>
                                    <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Порт <span class="text-rose-500">*</span></label>
                                    <input name="db_port" required value="3306" type="number" class="field">
                                </div>
                            </div>

                            <div>
                                <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Имя базы данных <span class="text-rose-500">*</span></label>
                                <input name="db_database" required class="field" placeholder="nabilet_db">
                            </div>

                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Пользователь <span class="text-rose-500">*</span></label>
                                    <input name="db_username" required class="field" placeholder="nabilet_user">
                                </div>
                                <div>
                                    <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Пароль <span class="text-rose-500">*</span></label>
                                    <div class="relative">
                                        <input name="db_password" required type="password" class="field pr-10" placeholder="••••••••">
                                        <button type="button" onclick="toggleVis(this)" class="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-300" tabindex="-1">
                                            <svg class="h-5 w-5 eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                            <svg class="h-5 w-5 eye-off hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M3 3l18 18M10.6 10.6a3 3 0 0 0 4.2 4.2M9.9 5.1A9.6 9.6 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3 3.8M6 6.3A17 17 0 0 0 2 12s3.5 7 10 7a9.6 9.6 0 0 0 3.4-.6"/></svg>
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <div class="rounded-xl border border-slate-100 bg-slate-50/60 p-4 dark:border-slate-700/60 dark:bg-slate-800/40">
                                <h4 class="text-sm font-semibold text-slate-700 dark:text-slate-200">Параметры приложения</h4>
                                <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <div>
                                        <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Название сайта <span class="text-rose-500">*</span></label>
                                        <input name="app_name" required value="Nabilet Ticketing" class="field">
                                    </div>
                                    <div>
                                        <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">URL сайта <span class="text-rose-500">*</span></label>
                                        <input name="app_url" required type="url" class="field" placeholder="https://mysite.ru">
                                    </div>
                                    <div>
                                        <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Часовой пояс <span class="text-rose-500">*</span></label>
                                        <select name="timezone" required class="field">
                                            @foreach (DateTimeZone::listIdentifiers() as $tz)
                                                <option value="{{ $tz }}" @selected($tz === 'Europe/Moscow')>{{ $tz }}</option>
                                            @endforeach
                                        </select>
                                        <span class="mt-1 block text-xs text-slate-500">Используется для дат мероприятий и сеансов.</span>
                                    </div>
                                    <div>
                                        <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Язык <span class="text-rose-500">*</span></label>
                                        <select name="locale" required class="field">
                                            <option value="ru" selected>Русский</option>
                                            <option value="en">English</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Регион</label>
                                        <input name="region" class="field" placeholder="например, Сургут">
                                    </div>
                                    <div>
                                        <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Валюта <span class="text-rose-500">*</span></label>
                                        <input name="currency" required maxlength="3" pattern="[A-Z]{3}" value="RUB" class="field">
                                    </div>
                                </div>

                                <label class="mt-4 flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 bg-white p-3.5 dark:border-slate-700 dark:bg-slate-800/40">
                                    <input name="seed_surgut" type="checkbox" value="1" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                                    <span class="text-sm text-slate-700 dark:text-slate-200">
                                        <span class="font-medium">Загрузить каталог площадок Сургута</span>
                                        <span class="mt-0.5 block text-xs text-slate-500 dark:text-slate-400">39 площадок и схемы «Нефтяника» / «Вавилона». Для другого города или заказчика оставьте выключенным — площадки можно добавить в админке.</span>
                                    </span>
                                </label>
                            </div>

                            <!-- ЮKassa (опционально) -->
                            <details class="group rounded-xl border border-slate-200 dark:border-slate-700">
                                <summary class="flex cursor-pointer list-none items-center justify-between px-4 py-3 text-sm font-medium text-slate-700 dark:text-slate-200">
                                    <span>ЮKassa (опционально)</span>
                                    <svg class="h-4 w-4 text-slate-400 transition group-open:rotate-180 dark:text-slate-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/></svg>
                                </summary>
                                <div class="grid grid-cols-1 gap-4 border-t border-slate-100 px-4 py-4 sm:grid-cols-2 dark:border-slate-700">
                                    <div>
                                        <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Shop ID</label>
                                        <input name="yookassa_shop_id" class="field" placeholder="123456">
                                    </div>
                                    <div>
                                        <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Секретный ключ</label>
                                        <input name="yookassa_api_key" class="field" placeholder="live_xxx">
                                    </div>
                                </div>
                            </details>

                            <!-- Обновления (опционально): только публичный ключ -->
                            <details class="group rounded-xl border border-slate-200 dark:border-slate-700">
                                <summary class="flex cursor-pointer list-none items-center justify-between px-4 py-3 text-sm font-medium text-slate-700 dark:text-slate-200">
                                    <span>Автоматические обновления (опционально)</span>
                                    <svg class="h-4 w-4 text-slate-400 transition group-open:rotate-180 dark:text-slate-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/></svg>
                                </summary>
                                <div class="space-y-3 border-t border-slate-100 px-4 py-4 dark:border-slate-700">
                                    <p class="text-xs text-slate-500 dark:text-slate-400">
                                        Приватный ключ НЕ вводится здесь и НЕ хранится на сайте — он остаётся в CI.
                                    </p>
                                    <input name="updates_feed_url" class="field" placeholder="https://updates.example.com/manifest.json">
                                    <textarea name="updates_public_key" rows="3" class="field" placeholder="-----BEGIN PUBLIC KEY----- …"></textarea>
                                </div>
                            </details>

                            <!-- Почта (SMTP, опционально) -->
                            <details class="group rounded-xl border border-slate-200 dark:border-slate-700">
                                <summary class="flex cursor-pointer list-none items-center justify-between px-4 py-3 text-sm font-medium text-slate-700 dark:text-slate-200">
                                    <span>Почта / SMTP (опционально)</span>
                                    <svg class="h-4 w-4 text-slate-400 transition group-open:rotate-180 dark:text-slate-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6"/></svg>
                                </summary>
                                <div class="space-y-4 border-t border-slate-100 px-4 py-4 dark:border-slate-700">
                                    <p class="text-xs text-slate-500 dark:text-slate-400">
                                        Если не заполнить — письма (билеты, сброс пароля) будут записываться в журнал вместо отправки.
                                        SMTP можно включить позже.
                                    </p>
                                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                        <div class="sm:col-span-2">
                                            <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">SMTP-хост</label>
                                            <input name="mail_host" class="field" placeholder="smtp.yandex.ru">
                                        </div>
                                        <div>
                                            <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Порт</label>
                                            <input name="mail_port" type="number" value="587" class="field">
                                        </div>
                                    </div>
                                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        <div>
                                            <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Логин</label>
                                            <input name="mail_username" class="field" placeholder="noreply@mysite.ru">
                                        </div>
                                        <div>
                                            <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Пароль</label>
                                            <div class="relative">
                                                <input name="mail_password" type="password" class="field pr-10" placeholder="••••••••">
                                                <button type="button" onclick="toggleVis(this)" class="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-300" tabindex="-1">
                                                    <svg class="h-5 w-5 eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                                    <svg class="h-5 w-5 eye-off hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M3 3l18 18M10.6 10.6a3 3 0 0 0 4.2 4.2M9.9 5.1A9.6 9.6 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3 3.8M6 6.3A17 17 0 0 0 2 12s3.5 7 10 7a9.6 9.6 0 0 0 3.4-.6"/></svg>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                        <div>
                                            <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Шифрование</label>
                                            <select name="mail_encryption" class="field">
                                                <option value="tls" selected>TLS</option>
                                                <option value="ssl">SSL</option>
                                                <option value="">Нет</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Адрес отправителя</label>
                                            <input name="mail_from_address" type="email" class="field" placeholder="noreply@mysite.ru">
                                        </div>
                                        <div>
                                            <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Имя отправителя</label>
                                            <input name="mail_from_name" class="field" placeholder="Nabilet">
                                        </div>
                                    </div>
                                </div>
                            </details>

                            <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 dark:border-amber-500/30 dark:bg-amber-500/10">
                                <label for="install-key-step2" class="text-sm font-semibold text-amber-800 dark:text-amber-200">Ключ установки (обязательно)</label>
                                <p class="mt-1 text-xs text-amber-700 dark:text-amber-300">{{ $installKey['hint'] }}</p>
                                <input id="install-key-step2" autocomplete="off" spellcheck="false"
                                       oninput="syncInstallKey(this.value)"
                                       onblur="if (this.value.trim()) checkInstallKey()"
                                       placeholder="Содержимое {{ $installKey['file'] }}"
                                       class="field mt-3 font-mono text-xs">
                            </div>
                            <div id="db-error" class="hidden rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-300"></div>
                            <div id="db-warning" role="status" class="hidden rounded-xl border border-sun-400/40 bg-sun-400/10 p-3 text-sm text-sun-800 dark:text-sun-300"></div>
                        </form>
                    </div>

                    <div class="mt-6 flex items-center justify-between">
                        <button onclick="goToStep(1)" class="btn btn-ghost">← Назад</button>
                        <div class="flex gap-2.5">
                            <button type="button" onclick="testDatabase(this)" class="btn btn-ghost">Проверить подключение</button>
                            <button type="button" onclick="goToStep(3)" class="btn btn-primary">Далее →</button>
                        </div>
                    </div>
                </section>

                <!-- ===================== STEP 3: АДМИН ===================== -->
                <section id="step3" class="step-pane hidden">
                    <div class="rounded-2xl bg-white p-6 shadow-soft dark:border dark:border-slate-800 dark:bg-slate-900 sm:p-7">
                        <h3 id="admin-step-heading" class="text-lg font-bold text-slate-900 dark:text-white">Создание администратора</h3>
                        <p id="admin-step-sub" class="mt-1 text-sm text-slate-500 dark:text-slate-400">Этой учётной записи будут доступны все разделы.</p>

                        <form id="admin-form" class="mt-5 space-y-4" novalidate>
                            <div>
                                <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Email администратора <span class="text-rose-500">*</span></label>
                                <input name="admin_email" required type="email" class="field" placeholder="admin@example.com">
                                <p class="err-mail mt-1 hidden text-xs text-rose-600 dark:text-rose-400"></p>
                            </div>

                            <div id="admin-password-fields" class="space-y-4">
                            <div>
                                <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Пароль <span class="text-rose-500">*</span></label>
                                <div class="relative">
                                    <input name="admin_password" required minlength="8" type="password" class="field pr-10" placeholder="Минимум 8 символов">
                                    <button type="button" onclick="toggleVis(this)" class="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-300" tabindex="-1">
                                        <svg class="h-5 w-5 eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                                        <svg class="h-5 w-5 eye-off hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M3 3l18 18M10.6 10.6a3 3 0 0 0 4.2 4.2M9.9 5.1A9.6 9.6 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3 3.8M6 6.3A17 17 0 0 0 2 12s3.5 7 10 7a9.6 9.6 0 0 0 3.4-.6"/></svg>
                                    </button>
                                </div>
                                <div class="mt-2 flex items-center gap-3">
                                    <div class="pw-bar flex-1"><span id="pw-fill"></span></div>
                                    <span id="pw-label" class="text-xs font-medium text-slate-400 dark:text-slate-500">—</span>
                                </div>
                            </div>

                            <div>
                                <label class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-200">Подтверждение пароля <span class="text-rose-500">*</span></label>
                                <input name="admin_password_confirmation" required minlength="8" type="password" class="field" placeholder="Повторите пароль">
                                <p class="err-confirm mt-1 hidden text-xs text-rose-600 dark:text-rose-400"></p>
                            </div>
                            </div>

                            <div id="admin-error" class="hidden rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-300"></div>
                        </form>
                    </div>

                    <div class="mt-6 flex items-center justify-between">
                        <button onclick="goToStep(2)" class="btn btn-ghost">← Назад</button>
                        <button type="button" onclick="submitInstallation()" id="install-btn" class="btn btn-primary">
                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12l5 5L20 7"/></svg>
                            Установить систему
                        </button>
                    </div>
                </section>

                <!-- ===================== STEP 4: ПРОГРЕСС ===================== -->
                <section id="step4" class="step-pane hidden">
                    <div class="relative overflow-hidden rounded-2xl bg-white p-6 shadow-soft dark:border dark:border-slate-800 dark:bg-slate-900 sm:p-8">
                        <div id="confetti-layer" class="pointer-events-none absolute inset-0 overflow-hidden"></div>

                        <div id="progress-block">
                            <h3 class="text-lg font-bold text-slate-900 dark:text-white">Установка системы</h3>
                            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Не закрывайте страницу до завершения.</p>

                            <div class="mt-6 space-y-3">
                                <div class="flex items-center gap-3" id="row-migrate">
                                    <span class="status-ico grid h-7 w-7 place-items-center rounded-full bg-slate-100 text-slate-400 dark:bg-slate-800 dark:text-slate-500">
                                        <svg class="h-4 w-4 animate-spin text-brand-500" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z"/></svg>
                                    </span>
                                    <span class="text-sm font-medium text-slate-600 dark:text-slate-300">Выполнение миграций базы данных…</span>
                                </div>
                                <div class="flex items-center gap-3" id="row-admin">
                                    <span class="status-ico grid h-7 w-7 place-items-center rounded-full bg-slate-100 text-slate-400 dark:bg-slate-800 dark:text-slate-500">
                                        <svg class="h-4 w-4 animate-spin text-brand-500" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z"/></svg>
                                    </span>
                                    <span class="text-sm font-medium text-slate-600 dark:text-slate-300">Создание администратора…</span>
                                </div>
                                <div class="flex items-center gap-3" id="row-storage">
                                    <span class="status-ico grid h-7 w-7 place-items-center rounded-full bg-slate-100 text-slate-400 dark:bg-slate-800 dark:text-slate-500">
                                        <svg class="h-4 w-4 animate-spin text-brand-500" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z"/></svg>
                                    </span>
                                    <span class="text-sm font-medium text-slate-600 dark:text-slate-300">Настройка хранилища файлов…</span>
                                </div>
                                <div class="flex items-center gap-3" id="row-finalize">
                                    <span class="status-ico grid h-7 w-7 place-items-center rounded-full bg-slate-100 text-slate-400 dark:bg-slate-800 dark:text-slate-500">
                                        <svg class="h-4 w-4 animate-spin text-brand-500" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z"/></svg>
                                    </span>
                                    <span class="text-sm font-medium text-slate-600 dark:text-slate-300">Завершение установки…</span>
                                </div>
                            </div>
                        </div>

                        <div id="success-block" class="hidden py-4 text-center">
                            <div class="success-pop mx-auto grid h-20 w-20 place-items-center rounded-full bg-emerald-100 dark:bg-emerald-500/15">
                                <svg class="h-11 w-11 text-emerald-600 dark:text-emerald-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                            </div>
                            <h3 class="success-title mt-5 text-2xl font-extrabold text-slate-900 dark:text-white">Установка завершена!</h3>
                            <p class="mt-1.5 text-sm text-slate-500 dark:text-slate-400">Проверьте диагностику и настройте cron перед реальной эксплуатацией.</p>
                            <div id="install-diagnostics" class="mt-5 hidden space-y-2 text-left"></div>
                            <div class="mt-5 rounded-xl border border-slate-200 bg-white p-4 text-left text-xs text-slate-600 dark:border-slate-700 dark:bg-slate-800/40 dark:text-slate-300">
                                <p class="font-semibold text-slate-800 dark:text-slate-100">Дальше</p>
                                <p class="mt-2 font-semibold">Cron (один раз в минуту)</p>
                                <code class="mt-1 block break-all rounded bg-slate-100 p-2 dark:bg-slate-900">{{ $nextSteps['cron'] }}</code>
                                <p class="mt-3 font-semibold">ИИ-агент (MCP)</p>
                                <p class="mt-1">{{ $nextSteps['mcp'] }}</p>
                                <p class="mt-3 font-semibold">Обновления</p>
                                <p class="mt-1">{{ $nextSteps['updates'] }}</p>
                            </div>
                            <a href="{{ $installBase }}/admin" class="btn btn-primary mt-6 inline-flex">Перейти в админку →</a>
                        </div>

                        <div id="installation-error" class="hidden rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-300">
                            <p id="installation-error-text" class="font-semibold"></p>
                            <div class="mt-2 flex gap-4">
                                <button onclick="location.reload()" class="font-semibold text-rose-700 underline dark:text-rose-300">Попробовать снова</button>
                                <button onclick="loadInstallerLog()" class="font-semibold text-rose-700 underline dark:text-rose-300">Обновить журнал</button>
                            </div>
                            <div id="installation-log" class="mt-3 hidden rounded-lg border border-rose-200 bg-white p-3 dark:border-rose-500/30 dark:bg-slate-900/60">
                                <p class="text-xs font-semibold uppercase tracking-wide text-rose-500">Записи журнала установщика</p>
                                <div id="installation-log-body" class="mt-2 max-h-72 overflow-y-auto space-y-2 font-mono text-xs"></div>
                            </div>
                        </div>
                    </div>
                </section>

            </div>
        </main>
    </div>

    <script>
        const $  = (s, r = document) => r.querySelector(s);
        const $$ = (s, r = document) => [...r.querySelectorAll(s)];

        const state = { step: 1, passed: false, dbTested: false, mode: 'fresh' };

        /* ---------- Режим мастера ---------- */
        const MODE_HINTS = {
            fresh: 'Мастер создаст базу с нуля. Если у вас уже есть копия или рабочая база — выберите «Восстановление» или «Перенос».',
            restore: 'Данные приходят из архива: администратор и справочники уже внутри, пустая установка не требуется.',
            migrate: 'База уже существует: мастер применит только новые миграции и не создаст второго администратора.'
        };

        function setInstallMode(mode) {
            state.mode = mode;
            $$('.mode-card').forEach(card => {
                const input = card.querySelector('input');
                const active = input && input.value === mode;
                card.classList.toggle('border-indigo-500', active);
                card.classList.toggle('bg-indigo-50/60', active);
                card.classList.toggle('dark:border-indigo-400', active);
                card.classList.toggle('dark:bg-indigo-500/10', active);
                card.classList.toggle('border-slate-200', !active);
                card.classList.toggle('dark:border-slate-700', !active);
                if (input) input.checked = active;
            });
            $('#restore-block').classList.toggle('hidden', mode !== 'restore');
            $('#migrate-block').classList.toggle('hidden', mode !== 'migrate');
            const hint = $('#mode-hint');
            if (hint) hint.textContent = MODE_HINTS[mode] || MODE_HINTS.fresh;

            // Пароль администратора нужен только для новой установки.
            const pwFields = $('#admin-password-fields');
            if (pwFields) pwFields.classList.toggle('hidden', mode !== 'fresh');
            const heading = $('#admin-step-heading');
            const sub = $('#admin-step-sub');
            if (heading) heading.textContent = mode === 'fresh' ? 'Создание администратора' : 'Платформенный администратор';
            if (sub) sub.textContent = mode === 'fresh'
                ? 'Этой учётной записи будут доступны все разделы.'
                : 'Укажите email владельца для NABILET_PLATFORM_ADMINS; учётные записи уже есть в базе.';
        }

        function selectedAppKey() {
            const box = state.mode === 'restore' ? $('#restore-block') : $('#migrate-block');
            return (box?.querySelector('input[name="app_key"]')?.value || '').trim();
        }

        function selectedBackupKey() {
            return (($('#restore-block')?.querySelector('input[name="backup_key"]')?.value) || '').trim();
        }

        // Ключ дублируется на шаге 1 и шаге 2: на втором шаге панель с полем
        // шага 1 уже скрыта, и без дубля ошибка «введите ключ» была невидима —
        // кнопка проверки БД просто ничего не делала.
        function syncInstallKey(value) {
            const a = $('#install-key');
            const b = $('#install-key-step2');
            if (a && a.value !== value) a.value = value;
            if (b && b.value !== value) b.value = value;
            if (value.trim()) {
                $('#install-key-error')?.classList.add('hidden');
                $('#db-error')?.classList.add('hidden');
            }
        }

        function installKeyValue() {
            return ((($('#install-key-step2')?.value || '').trim())
                || (($('#install-key')?.value || '').trim()));
        }

        function apiHeaders(extra) {
            return Object.assign({
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                'X-Install-Key': installKeyValue()
            }, extra || {});
        }

        function showInstallKeyError(msg) {
            const box = $('#install-key-error');
            if (box) {
                box.textContent = msg;
                box.classList.remove('hidden');
            }
            $('#install-key')?.classList.add('is-invalid');
            $('#install-key-step2')?.classList.add('is-invalid');
            // На шаге 2 блок ошибки шага 1 скрыт — показываем здесь.
            if (state.step !== 1) {
                const dbErr = $('#db-error');
                dbErr.textContent = msg;
                dbErr.classList.remove('hidden');
            }
        }

        function requireInstallKey() {
            if (!installKeyValue()) {
                showInstallKeyError('Введите ключ из storage/install.key — без него проверка БД и установка не работают.');
                return false;
            }
            $('#install-key-error')?.classList.add('hidden');
            $('#install-key')?.classList.remove('is-invalid');
            $('#install-key-step2')?.classList.remove('is-invalid');
            return true;
        }

        // Ключ проверяем СРАЗУ на первом шаге, а не после заполнения
        // всех полей БД и администратора, как было раньше.
        async function checkInstallKey() {
            const key = installKeyValue();
            if (!key) {
                requireInstallKey();
                return false;
            }
            try {
                const res = await fetch('{{ $installBase }}/install/verify-key', {
                    method: 'POST',
                    headers: apiHeaders({ 'Content-Type': 'application/json' }),
                    body: JSON.stringify({ install_key: key })
                });
                const data = await res.json().catch(() => ({}));
                if (res.ok && data.success) {
                    $('#install-key-error')?.classList.add('hidden');
                    $('#db-error')?.classList.add('hidden');
                    $('#install-key')?.classList.remove('is-invalid');
                    $('#install-key-step2')?.classList.remove('is-invalid');
                    return true;
                }
                showInstallKeyError(data.error?.message || 'Неверный ключ установки. Проверьте содержимое storage/install.key.');
                return false;
            } catch (e) {
                showInstallKeyError('Не удалось проверить ключ. Обновите страницу и попробуйте снова.');
                return false;
            }
        }

        /* ---------- Тема ---------- */
        function applyTheme(theme) {
            const root = document.documentElement;
            const moon = $('#theme-toggle .moon');
            const sun = $('#theme-toggle .sun');
            if (theme === 'dark') {
                root.classList.add('dark');
                if (moon) moon.classList.add('hidden');
                if (sun) sun.classList.remove('hidden');
            } else {
                root.classList.remove('dark');
                if (moon) moon.classList.remove('hidden');
                if (sun) sun.classList.add('hidden');
            }
        }
        function currentTheme() {
            return document.documentElement.classList.contains('dark') ? 'dark' : 'light';
        }
        function toggleTheme() {
            const next = currentTheme() === 'dark' ? 'light' : 'dark';
            try { localStorage.setItem('installer-theme', next); } catch (e) {}
            applyTheme(next);
        }

        /* ---------- Навигация по шагам ---------- */
        async function goToStep(step) {
            // Проверяем ключ на первом шаге — ошибка показывается сразу,
            // пользователь не заполняет БД и админа впустую.
            if (step > 1 && !await checkInstallKey()) {
                if (step === 2) $('#install-key')?.focus();
                return;
            }
            if (step > 2 && !validateDb()) return;

            state.step = step;
            $$('.step-pane').forEach(p => p.classList.add('hidden'));
            const pane = $('#step' + step);
            pane.classList.remove('hidden');
            pane.classList.remove('animate-pane'); void pane.offsetWidth; pane.classList.add('animate-pane');

            updateStepper(step);
            if (step === 1) checkRequirements();
        }

        function updateStepper(step) {
            $$('ol li[data-step]').forEach(li => {
                const n = +li.dataset.step;
                const dot = $('.step-dot', li);
                const title = $('.step-title', li);
                const line = $('.step-line', li);
                dot.classList.remove('is-active', 'is-completed', 'is-inactive');
                title.classList.remove('is-active', 'is-inactive');
                if (n < step) {
                    dot.classList.add('is-completed'); dot.innerHTML = checkSvg();
                    title.classList.remove('is-inactive');
                    if (line) line.classList.add('is-completed');
                } else if (n === step) {
                    dot.classList.add('is-active'); dot.textContent = n;
                    title.classList.add('is-active');
                    if (line) line.classList.remove('is-completed');
                } else {
                    dot.classList.add('is-inactive'); dot.textContent = n;
                    title.classList.add('is-inactive');
                    if (line) line.classList.remove('is-completed');
                }
            });
            const pct = (step / 4) * 100;
            $('#mobile-progress').style.width = pct + '%';
            $('#mobile-step').textContent = step;
        }

        function checkSvg() {
            return '<svg viewBox="0 0 24 24" fill="none" class="h-5 w-5" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>';
        }

        /* ---------- Шаг 1: проверка требований ---------- */
        async function checkRequirements() {
            const list = $('#requirements-list');
            const btn = $('#next-step1-btn');
            btn.classList.add('hidden');
            try {
                const res = await fetch('{{ $installBase }}/install', { headers: { 'Accept': 'application/json' } });
                const data = await res.json();
                let html = '';
                let i = 0;
                Object.values(data.requirements).forEach(c => {
                    const ok = c.passed;
                    const icon = ok
                        ? '<span class="grid h-6 w-6 place-items-center rounded-full bg-emerald-100 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400">' + checkSvg() + '</span>'
                        : '<span class="grid h-6 w-6 place-items-center rounded-full bg-rose-100 text-rose-600 dark:bg-rose-500/15 dark:text-rose-400"><svg viewBox="0 0 24 24" fill="none" class="h-4 w-4" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M6 6l12 12M18 6L6 18"/></svg></span>';
                    const statusCls = ok ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400';
                    html += '<div class="req-item flex items-center justify-between rounded-xl border border-slate-100 bg-white px-4 py-3 dark:border-slate-700/60 dark:bg-slate-800/60" style="animation-delay:' + (i++ * 40) + 'ms">'
                        + '<div class="flex items-center gap-3"><span class="req-ico">' + icon + '</span>'
                        + '<span class="text-sm font-medium text-slate-700 dark:text-slate-200">' + escapeHtml(c.name) + '</span></div>'
                        + '<span class="text-xs font-semibold ' + statusCls + '">' + escapeHtml(c.current) + '</span></div>';
                });
                list.innerHTML = html;

                state.passed = data.passed;
                const sum = $('#req-summary');
                sum.classList.remove('hidden', 'bg-emerald-100', 'text-emerald-700', 'bg-amber-100', 'text-amber-700', 'dark:bg-emerald-500/15', 'dark:text-emerald-400', 'dark:bg-amber-500/15', 'dark:text-amber-300');
                if (data.passed) {
                    sum.classList.add('bg-emerald-100', 'text-emerald-700', 'dark:bg-emerald-500/15', 'dark:text-emerald-400');
                    sum.textContent = 'Всё готово';
                    btn.classList.remove('hidden');
                } else {
                    sum.classList.add('bg-amber-100', 'text-amber-700', 'dark:bg-amber-500/15', 'dark:text-amber-300');
                    sum.textContent = 'Есть замечания';
                    const errBox = $('#requirements-error');
                    const errList = $('#requirements-error-list');
                    errBox.classList.remove('hidden');
                    errList.innerHTML = Object.values(data.requirements)
                        .filter(c => !c.passed)
                        .map(c => '<li>' + escapeHtml(c.name) + ': ' + escapeHtml(c.current) + '</li>').join('');
                }
            } catch (e) {
                list.innerHTML = '<div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-600 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-300">Не удалось выполнить проверку. Обновите страницу.</div>';
            }
        }

        /* ---------- Шаг 2: БД ---------- */
        function validateDb() {
            const f = $('#db-form');
            const required = ['db_host', 'db_database', 'db_username', 'db_password', 'app_name', 'app_url', 'timezone', 'locale', 'currency'];
            let ok = true;
            required.forEach(name => {
                const el = f.elements[name];
                if (!el.value.trim()) { el.classList.add('is-invalid'); ok = false; }
                else el.classList.remove('is-invalid');
            });
            const url = f.elements['app_url'];
            if (url.value && !/^https?:\/\/.+/i.test(url.value)) { url.classList.add('is-invalid'); ok = false; }
            if (!ok) {
                const e = $('#db-error');
                e.textContent = 'Заполните обязательные поля (отмечены красным).';
                e.classList.remove('hidden');
            } else {
                $('#db-error').classList.add('hidden');
            }
            return ok;
        }

        /* ---------- Шаг 2: реальная проверка подключения к БД ---------- */
        async function testDatabase(btn) {
            if (!validateDb() || !requireInstallKey()) return;
            const f = $('#db-form');
            const err = $('#db-error');
            const warnBox = $('#db-warning');
            warnBox.classList.add('hidden');
            const orig = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z"/></svg> Проверка…';

            try {
                // Проверка идёт на сервере (PDO), а не имитируется в браузере:
                // раньше здесь был setTimeout, который рисовал «успех» даже при
                // заведомо неверных кредах (аудит установщика W-3).
                const res = await fetch('{{ $installBase }}/install/test-database', {
                    method: 'POST',
                    headers: apiHeaders({ 'Content-Type': 'application/json' }),
                    body: JSON.stringify({
                        install_key: installKeyValue(),
                        db_host: f.elements['db_host'].value,
                        db_port: parseInt(f.elements['db_port'].value, 10),
                        db_database: f.elements['db_database'].value,
                        db_username: f.elements['db_username'].value,
                        db_password: f.elements['db_password'].value,
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    throw new Error(data.error?.message || 'Не удалось подключиться к базе данных.');
                }
                state.dbTested = true;
                btn.innerHTML = '✓ Подключение проверено';
                btn.classList.remove('btn-ghost'); btn.classList.add('btn-primary');
                err.classList.add('hidden');
                if (data.warning) {
                    warnBox.textContent = data.warning;
                    warnBox.classList.remove('hidden');
                } else {
                    warnBox.classList.add('hidden');
                }
            } catch (e) {
                btn.innerHTML = orig;
                err.textContent = e.message;
                err.classList.remove('hidden');
            } finally {
                btn.disabled = false;
            }
        }

        /* ---------- Шаг 3: админ + сила пароля ---------- */
        function bindStrength() {
            const pw = $('#admin-form').elements['admin_password'];
            pw.addEventListener('input', () => {
                const v = pw.value;
                let score = 0;
                if (v.length >= 8) score++;
                if (v.length >= 12) score++;
                if (/[A-Z]/.test(v) && /[a-z]/.test(v)) score++;
                if (/\d/.test(v)) score++;
                if (/[^A-Za-z0-9]/.test(v)) score++;
                const fill = $('#pw-fill');
                const label = $('#pw-label');
                const colors = ['#ef4444', '#f97316', '#f59e0b', '#84cc16', '#22c55e'];
                const labels = ['—', 'Слабый', 'Слабый', 'Средний', 'Хороший', 'Отличный'];
                const idx = Math.min(score, 5);
                fill.style.width = (idx / 5 * 100) + '%';
                fill.style.background = colors[idx];
                label.textContent = labels[idx];
                label.style.color = colors[idx];
            });
        }

        function submitInstallation() {
            if (!validateDb() || !requireInstallKey()) return;
            const f = $('#admin-form');
            const email = f.elements['admin_email'];
            const pw = f.elements['admin_password'];
            const cf = f.elements['admin_password_confirmation'];

            let ok = true;
            $('.err-mail').classList.add('hidden');
            $('.err-confirm').classList.add('hidden');
            [email, pw, cf].forEach(e => e.classList.remove('is-invalid'));

            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value)) {
                email.classList.add('is-invalid');
                $('.err-mail').textContent = 'Введите корректный email.';
                $('.err-mail').classList.remove('hidden'); ok = false;
            }

            if (state.mode === 'restore') {
                const file = $('#restore-block').querySelector('input[name="backup_archive"]');
                if (!file || !file.files || !file.files.length) {
                    const err = $('#db-error');
                    err.textContent = 'Выберите архив резервной копии для восстановления.';
                    err.classList.remove('hidden');
                    goToStep(2);
                    ok = false;
                }
            }

            if (state.mode === 'fresh') {
                if (pw.value.length < 8) {
                    pw.classList.add('is-invalid'); ok = false;
                }
                if (pw.value !== cf.value) {
                    cf.classList.add('is-invalid');
                    $('.err-confirm').textContent = 'Пароли не совпадают.';
                    $('.err-confirm').classList.remove('hidden'); ok = false;
                }
            }
            if (!ok) return;

            goToStep(4);
            runInstall();
        }

        /* ---------- Установка ---------- */
        async function runInstall() {
            const db = $('#db-form');
            const adm = $('#admin-form');
            const payload = {
                mode: state.mode,
                install_key: installKeyValue(),
                app_key: selectedAppKey(),
                backup_key: selectedBackupKey(),
                app_name: db.elements['app_name'].value,
                app_url: db.elements['app_url'].value,
                timezone: db.elements['timezone'].value,
                locale: db.elements['locale'].value,
                region: db.elements['region'].value,
                currency: db.elements['currency'].value,
                updates_feed_url: db.elements['updates_feed_url'].value,
                updates_public_key: db.elements['updates_public_key'].value,
                seed_surgut: db.elements['seed_surgut'].checked,
                db_host: db.elements['db_host'].value,
                db_port: parseInt(db.elements['db_port'].value, 10),
                db_database: db.elements['db_database'].value,
                db_username: db.elements['db_username'].value,
                db_password: db.elements['db_password'].value,
                mail_host: db.elements['mail_host'].value || '',
                mail_port: db.elements['mail_port'].value ? parseInt(db.elements['mail_port'].value, 10) : null,
                mail_username: db.elements['mail_username'].value || '',
                mail_password: db.elements['mail_password'].value || '',
                mail_encryption: db.elements['mail_encryption'].value || '',
                mail_from_address: db.elements['mail_from_address'].value || '',
                mail_from_name: db.elements['mail_from_name'].value || '',
                yookassa_shop_id: db.elements['yookassa_shop_id'].value || '',
                yookassa_api_key: db.elements['yookassa_api_key'].value || '',
                admin_email: adm.elements['admin_email'].value,
                admin_password: state.mode === 'fresh' ? adm.elements['admin_password'].value : '',
            };

            const btn = $('#install-btn');
            btn.disabled = true;

            try {
                let response;
                if (state.mode === 'restore') {
                    // Файл нельзя отправить JSON-ом: multipart, boundary ставит браузер.
                    const fd = new FormData();
                    Object.entries(payload).forEach(([key, value]) => {
                        fd.append(key, value === null || value === undefined ? '' : String(value));
                    });
                    const file = $('#restore-block').querySelector('input[name="backup_archive"]').files[0];
                    fd.append('backup_archive', file);
                    response = await fetch('{{ $installBase }}/install', {
                        method: 'POST',
                        headers: apiHeaders(),
                        body: fd
                    });
                } else {
                    response = await fetch('{{ $installBase }}/install', {
                        method: 'POST',
                        headers: apiHeaders({ 'Content-Type': 'application/json' }),
                        body: JSON.stringify(payload)
                    });
                }
                const res = response;
                const result = await res.json();
                if (!res.ok) throw new Error(result.error?.message || 'Ошибка установки');

                markDone('row-migrate');
                setTimeout(() => markDone('row-admin'), 500);
                setTimeout(() => markDone('row-storage'), 1000);
                const diag = result.diagnostics;
                if (diag) {
                    const box = $('#install-diagnostics');
                    const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
                    let html = '';
                    (diag.critical || []).forEach(m => { html += '<div class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-rose-700">Критично: ' + esc(m) + '</div>'; });
                    (diag.warnings || []).forEach(m => { html += '<div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-700">Внимание: ' + esc(m) + '</div>'; });

                    if (result.migration) {
                        const mig = result.migration;
                        html += '<div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-800 text-left">'
                            + '<p class="font-semibold">' + esc(mig.possible_data_loss || '') + '</p>'
                            + (mig.archive_created_at ? '<p class="mt-1">Дата архива: ' + esc(mig.archive_created_at) + '</p>' : '')
                            + '<p class="mt-2 font-semibold">Перенастройте снаружи:</p><ul class="mt-1 list-disc pl-5">'
                            + (mig.integrations_to_reregister || []).map(x => '<li>' + esc(x) + '</li>').join('')
                            + '</ul><p class="mt-2">' + esc(mig.domain_note || '') + '</p></div>';
                    }

                    if (!html) html = '<div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-emerald-700">Все проверки пройдены.</div>';
                    box.innerHTML = html;
                    box.classList.remove('hidden');
                }
                if (result.mode && result.mode !== 'fresh') {
                    const heading = $('.success-title');
                    if (heading) heading.textContent = result.mode === 'restore' ? 'Восстановление завершено!' : 'Перенос завершён!';
                }
                setTimeout(() => {
                    markDone('row-finalize');
                    $('#progress-block').classList.add('hidden');
                    $('#success-block').classList.remove('hidden');
                    launchConfetti();
                }, 1500);
            } catch (err) {
                $('#progress-block').classList.add('hidden');
                $('#installation-error').classList.remove('hidden');
                $('#installation-error-text').textContent = err.message;
                btn.disabled = false;
                loadInstallerLog();
            }
        }

        /* ---------- Журнал установщика в визарде ---------- */
        async function loadInstallerLog() {
            const box = $('#installation-log');
            const body = $('#installation-log-body');
            box.classList.remove('hidden');
            body.textContent = 'Загружаю журнал…';

            try {
                const res = await fetch('{{ $installBase }}/install/log', { headers: apiHeaders() });
                const data = await res.json();

                if (!res.ok) {
                    body.textContent = 'Журнал недоступен (HTTP ' + res.status + '): ' + (data.error?.message || 'нет ответа');
                    return;
                }

                const entries = data.entries || [];
                if (!entries.length) {
                    body.textContent = 'Записей инсталлера в журнале пока нет.';
                    return;
                }

                body.innerHTML = entries.map(e =>
                    '<div class="rounded-lg border border-slate-100 p-2 dark:border-slate-700/60">'
                    + '<div class="font-semibold">' + escapeHtml(e.time) + ' [' + escapeHtml(e.level) + '] ' + escapeHtml(e.message) + '</div>'
                    + (e.exception ? '<div class="mt-1 break-words text-rose-600 dark:text-rose-300">' + escapeHtml(e.exception) + '</div>' : '')
                    + (e.trace && e.trace.length ? '<pre class="mt-1 whitespace-pre-wrap text-[11px] opacity-70">' + escapeHtml(e.trace.join('\n')) + '</pre>' : '')
                    + '</div>'
                ).join('');
            } catch (e) {
                body.textContent = 'Не удалось загрузить журнал: ' + e.message;
            }
        }

        function markDone(rowId) {
            const row = $('#' + rowId);
            const ico = $('.status-ico', row);
            ico.className = 'status-ico grid h-7 w-7 place-items-center rounded-full bg-emerald-100 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400';
            ico.innerHTML = checkSvg();
            $('span:last-child', row).className = 'text-sm font-medium text-slate-900 dark:text-white';
        }

        function launchConfetti() {
            const layer = $('#confetti-layer');
            const colors = ['#6366f1', '#8b5cf6', '#22c55e', '#f59e0b', '#ec4899'];
            for (let i = 0; i < 28; i++) {
                const c = document.createElement('div');
                c.className = 'confetti';
                c.style.left = (Math.random() * 100) + '%';
                c.style.background = colors[i % colors.length];
                c.style.animation = 'fall ' + (1.2 + Math.random()) + 's ease-in ' + (Math.random() * 0.4) + 's forwards';
                layer.appendChild(c);
            }
        }

        /* ---------- Утилиты ---------- */
        function toggleVis(btn) {
            const input = btn.closest('.relative').querySelector('input');
            const open = btn.querySelector('.eye-open');
            const off = btn.querySelector('.eye-off');
            if (input.type === 'password') { input.type = 'text'; open.classList.add('hidden'); off.classList.remove('hidden'); }
            else { input.type = 'password'; open.classList.remove('hidden'); off.classList.add('hidden'); }
        }

        function escapeHtml(s) {
            return String(s).replace(/[&<>"']/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
        }

        document.addEventListener('DOMContentLoaded', () => {
            applyTheme(currentTheme()); // синхронизируем иконку с уже применённым классом
            updateStepper(1);
            bindStrength();
            checkRequirements();
        });
    </script>
</body>
</html>
