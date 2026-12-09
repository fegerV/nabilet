# Nabilet — P0: система резервного копирования, восстановления и миграции

Дата: 2026-12-09 · Ветка: `fix/agent-integration-modes` · База: `main`

Статус: **ядро реализовано и покрыто тестами; интеграционные сценарии на живом
стенде (Timeweb, предыдущая версия, реальный дамп) остаются внешними блокерами.**

---

## 1. Что было обнаружено (аудит исходного состояния)

| Пункт ТЗ | Состояние до работы |
|---|---|
| Создание и скачивание копий | ✅ было |
| **Восстановление** | ❌ отсутствовало (ни эндпоинта, ни сервиса) |
| Ручное создание без Яндекс.Диска | ❌ требовало подключения Диска |
| Импорт загруженного архива | ❌ отсутствовал |
| Скачивание с Яндекс.Диска | ❌ только список имён, без скачивания |
| Локальная копия из интерфейса | ❌ только через Updater (`--keep-local`/обновление) |
| Формат архива с манифестом | ❌ архив без `manifest.json` |
| Независимое аварийное восстановление | ❌ только `updater-recover.php` (откат файлов обновления, не БД) |
| Переход «нужно восстановить БД» из отката | ❌ сообщение о ручной работе |

## 2. Что реализовано

### 2.1 Формат архива и локальное хранилище
- **`BackupManifest`** — версионируемый `manifest.json` (формат 1): тип, дата,
  идентификатор установки, версия приложения, schema_version, включённые/
  исключённые компоненты, контрольные суммы. Пишется в `full_*` и `files_*`
  архивы; читается при проверке/восстановлении.
- **Локальная копия без Диска** — `backup:run --local` и
  `POST /admin/backups/run` с `location=local`. `RunBackupJob` получил флаг
  `local`; сервис Диска — `createFilesBackupLocal()`. UI: выбор «Только локально».

### 2.2 Яндекс.Диск
- **Скачивание с Диска** — `YandexDiskBackupService::downloadFromYandexDisk()`
  + `POST /admin/backups/yandex/download`; сохраняет в локальное хранилище,
  проверяет размер, пишет атомарно (tmp + rename), отдаёт sha256. UI: кнопка
  «Скачать на сервер» для каждой облачной копии.

### 2.3 Импорт и мастер восстановления
- **Импорт** — `BackupRestoreService::import()` + `POST /admin/backups/import`
  (admin-only): приём `.zip/.enc/.sql`, сохранение в хранилище под безопасным
  именем, предварительная проверка. Тип импортированного файла определяется по
  содержимому (манифест / `database.sql` / `storage_public/` / SQL-структура).
- UI: блок «Импорт архива» → открывает существующую модалку подтверждения.

### 2.4 Аварийное самостоятельное восстановление
- **`public_html/emergency-restore.php`** — автономный интерфейс (без Laravel/
  vendor/БД): список локальных копий, восстановление файлов/медиа из ZIP с
  защитой от ZIP Slip. Включается маркером `storage/framework/backups/
  emergency.enable` (управление из админки). По умолчанию выключен (не
  постоянный публичный endpoint).
- Восстановление БД без CLI `mysql` честно помечается как недоступное на
  хостинге (не имитируется).

### 2.5 Интеграция с обновлениями
- `UPDATE_ROLLBACK_REQUIRES_DB_RESTORE` теперь несёт привязанную страховочную
  копию (`restore_available`, `restore_archive`); UI обновлений объясняет переход
  в «Бэкапы → Восстановление» вместо ручной работы.

### 2.6 MCP
- `get_backup_status` расширен: дата последнего восстановления и число/объём
  локальных копий, без секретов и содержимого.

## 3. Изменённые файлы

- `app/Modules/Backups/Services/BackupManifest.php` (новый)
- `app/Modules/Backups/Services/BackupRestoreService.php` (импорт, тип по содержимому, манифест)
- `app/Modules/Backups/Services/YandexDiskBackupService.php` (манифест в архив, `downloadFromYandexDisk`, `createFilesBackupLocal`)
- `app/Modules/Backups/Jobs/RunBackupJob.php` (флаг `local`)
- `app/Modules/Backups/Console/RunBackupCommand.php` (`--local`, `--keep-local` путь)
- `app/Modules/Backups/Http/Controllers/Admin/BackupController.php` (import, yandexDownload, emergency)
- `app/Modules/Backups/routes/api.php`
- `app/Modules/Agent/Services/AgentDiagnostics.php` (расширенный статус)
- `app/Modules/Updater/Services/UpdateOrchestrator.php` (restore_available в конфликте)
- `resources/js/pages/admin/AdminBackupsPage.vue`, `AdminUpdatesPage.vue`
- `public_html/emergency-restore.php` (новый), `scripts/build-hosting-zip.php`, `tools/verify-release-artifact.php`
- Тесты: `BackupManifestTest`, `LocalBackupApiTest`, `YandexDownloadTest`, `BackupImportTest`, `EmergencyModeTest`, расширен `UpdaterReliabilityTest`

## 4. API (новые)

| Метод | Путь | Назначение |
|---|---|---|
| POST | `/admin/backups/run` | `location=local` — локальная копия без Диска |
| POST | `/admin/backups/yandex/download` | скачать облачную копию на сервер |
| POST | `/admin/backups/import` | импорт загруженного архива + проверка |
| GET/POST | `/admin/backups/emergency` | статус/переключение аварийного режима |

## 5. Тесты

| Прогон | Результат |
|---|---|
| PHPUnit (полный) | **1639 тестов / 7308 утверждений / 1 skip — OK** |
| `tests/run.php` (юнит) | 1094 / 0 failed / 2806 |
| PHPStan | No errors |
| `vue-tsc` + Vitest | OK · 58/605 |
| Vite build | OK |
| Backups feature (включая новые) | **37 тестов / 124 утверждений** |
| Updater feature | 11 тестов / 40 утверждений |
| openapi / parity / migrations / autoload / route-ownership | все PASS |
| Сборка ZIP + `verify-release-artifact` | **ARTIFACT OK** (manifest + maintenance.php + emergency-restore.php) |

## 6. Подтверждённые сценарии

- ✅ Создание локальной копии без Яндекс.Диска (тест `LocalBackupApiTest`).
- ✅ Скачивание облачной копии (тест `YandexDownloadTest`).
- ✅ Импорт `.zip/.enc/.sql` + определение типа по содержимому (тест `BackupImportTest`).
- ✅ Включение/выключение аварийного интерфейса (тест `EmergencyModeTest`).
- ✅ Переход от блокировки отката к восстановлению БД (тест `UpdaterReliabilityTest`).
- ✅ Восстановление из локального архива (ранее: `BackupRestoreTest`).
- ✅ Манифест формата 1 (тест `BackupManifestTest`).

## 7. Что осталось (внешние блокеры)

- **Реальное восстановление на живом стенде** с реальным дампом и данными
  (БД/медиа/OAuth/MCP) — не проводилось; автотесты не запускают `mysql`/накат.
- **Timeweb**: доступность `mysql` CLI, лимиты, ZipArchive, atomic rename — не
  проверены; аварийный интерфейс честно сообщает о недоступности CLI-восстановления БД.
- **Сверка коммерческих данных** после восстановления и защита от повторной
  обработки платежей — архитектурно заложена (mode обслуживания, блокировка),
  но полноценный сценарий сверки с провайдерами не реализован.
- **Восстановление на чистый хостинг/миграция домена** через установщик —
  не реализовано (требует подтверждения установщика с режимом восстановления).
- **Ротация по расписанию через UI** — есть CLI `backup:run` + rotate, но
  настройка расписания из админки отсутствует.

## 8. Проверки, которые нужно провести на Timeweb

1. `mysql` CLI доступен? (влияет на восстановление БД из интерфейса/аварийного).
2. `ZipArchive`, `exec`, лимиты памяти/времени для дампа больших БД.
3. Атомарный `rename()` в пределах одного тома (`storage/`).
4. Cron: `schedule:run` для очередей бэкапов/восстановления.
5. Аварийный `/emergency-restore.php` работает при выключенном Laravel.

## 9. Инструкция обновления существующей установки

1. Обновиться до новой версии (подписанный stable или ручная загрузка).
2. В «Бэкапы» подключить Яндекс.Диск (или использовать «Только локально»).
3. Создать полную копию (full) — локально или на Диск.
4. Проверить «Восстановление» на тестовом стенде перед продом.
5. При неудачном обновлении: откат покажет «нужно восстановить БД» → перейти в
   «Бэкапы → Восстановление» и выбрать страховочную копию.
