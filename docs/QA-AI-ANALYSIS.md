# Подключение ChatGPT / Codex к анализу QA-отчётов через GitHub

Этот документ описывает, как подключить ИИ-ассистента (ChatGPT с GitHub MCP
или Codex CLI) к разбору результатов staging-QA **без передачи секретов и
доступа к продакшну**. Источник истины — артефакты GitHub Actions, Issues и
машиночитаемые отчёты в репозитории `fegerV/nabilet`.

## 1. Что публикуется и где

| Источник | Формат | Содержимое | Retention |
|---|---|---|---|
| Артефакт `qa-report-<sha>`runs | `nabilet-qa-report-v1` (`qa-report.json`) | `id`, `commit`, `build_number`, `url`, `expected`, `actual`, `status`, `duration_ms`, `error`, `screenshots`, `traces`, `run_url` | 30 дней |
| Артефакт `qa-<mode>-<sha>` | `qa-*.json`, `qa-*.jsonl`, `qa-visual/`, `qa-test-results/`, `qa-html-report/` | сырые отчёты, скриншоты, трассировки, журнал синтетических организаций | 14 дней |
| Артефакт `qa-report-<sha>` | `qa-issues.json`, `qa-synthetic-cleanup.json` | созданные/пропущенные Issues, верификация очистки синтетики | 30 дней |
| GitHub Issues (метки `qa`, `staging`) | маркер `<!-- nabilet-qa-fingerprint:<sha256> -->` | воспроизводимые дефекты с логом, ссылками на артефакты и командой точного повтора | бессрочно (дедупликация по всем open+closed) |
| `staging-continuous-report-<build>` | `staging-report.json` | commit, `channel=staging`, `build_number`, sha256 архива, результаты API-smoke | 14 дней |

Секреты `STAGING_*` и `NABILET_UPDATE_PRIVATE_KEY_PEM` **никогда** не попадают
в отчёты, скриншоты, трассировки или Issues: в workflow они передаются только
через `env:`, а frontend-ошибки проходят серверное обезличивание
(`FrontendErrorSanitizer`). Гейт `php tools/verify-qa-artifacts.php` проверяет
это в CI.

## 2. Минимальные права для ИИ

Создайте отдельный **read-only** токен / OAuth App для анализа:

- `Contents: Read` — читать `docs/`, `qa-report.json` из репозитория и конфиги;
- `Issues: Read` (Write только если ИИ сам создаёт Issues; обычно не нужно —
  Issue создаёт `scripts/qa/create-github-issues.mjs`);
- `Actions: Read` — читать списки запусков и скачивать артефакты.

**Не выдавайте** ИИ доступ к GitHub Environment `staging`, секретам
`STAGING_*`, ключу подписи и SSH-ключу. ИИ читает только уже опубликованные
артефакты и Issues.

## 3. ChatGPT (GitHub MCP / Custom GPT)

1. В ChatGPT: **Settings → Connectors → GitHub → Connect**, авторизуйтесь
   read-only токеном из §2 (или подключите официальный GitHub MCP server).
2. Дайте доступ только к репозиторию `fegerV/nabilet`.
3. В инструкции (Custom instructions / проект) зафиксируйте контракт отчёта:

   > Формат QA-отчёта: `nabilet-qa-report-v1`. Поле `tests[]` содержит
   > `id`, `commit`, `url`, `expected`, `actual`, `status`, `error`,
   > `screenshots`, `traces`, `run_url`. Дефект воспроизводим, если
   > `status in {failed, timedOut, unexpected}`. Перед предложением фикса
   > проверь отпечаток `<!-- nabilet-qa-fingerprint:... -->` в Issues, чтобы
   > не дублировать известную ошибку. В ответе указывай `id`, `commit`,
   > `build_number`, ссылку на артефакт и команду точного повтора теста.

4. Пример запроса:

   > «Проанализируй последний `qa-report.json` запуска `Staging continuous`:
   > сгруппируй падения по `id`, отдели регрессии от известных по Issues,
   > для каждого нового дефекта предложи гипотезу и шаги воспроизведения,
   > указав ссылки на screenshot/trace».

### GitHub MCP tools, которые использует ассистент

- `list_workflow_runs` (`workflow_id=staging-continuous.yml`) → последний успешный/упавший run;
- `list_workflow_artifacts` / `download_workflow_artifact` → `qa-report-<sha>`, `qa-<mode>-<sha>`;
- `list_issues` / `get_issue` → проверка отпечатка дефекта;
- `get_file_contents` → `docs/QA-AI-ANALYSIS.md`, `playwright.staging.config.ts`, `tests/e2e/staging/*`.

## 4. Codex CLI

```bash
# Токен только с read-правами (Contents/Actions/Issues: Read)
export GH_TOKEN="<read-only-token>"

# Список последних прогонов непрерывного контура
gh run list --repo fegerV/nabilet --workflow staging-continuous.yml --limit 5

# Скачать машиночитаемый QA-отчёт последнего прогона
RUN_ID="$(gh run list --repo fegerV/nabilet --workflow staging-continuous.yml \
  --limit 1 --json databaseId --jq '.[0].databaseId')"
gh run download "$RUN_ID" --repo fegerV/nabilet --name "qa-report-*"

# Передать отчёт Codex на разбор
codex exec "Проанализируй qa-report.json: перечисли новые дефекты, \
сравни с открытыми Issues по fingerprint, предложи фиксы"
```

Codex также может читать Issue напрямую:

```bash
gh issue list --repo fegerV/nabilet --label qa --state all --json number,title,body
```

## 5. Точный повтор одного упавшего теста

В `qa-report.json` и теле Issue поле `id` совпадает с префиксом в квадратных
скобках названия теста. Для повторного запуска:

1. Откройте **Actions → Staging QA → Run workflow**;
2. В `rerun_test` укажите `id` из отчёта (например
   `staging-functional.storefront`) или подстроку названия;
3. Запустите — выполнится только этот тест с `--grep`, без всего набора.

Локальный эквивалент:

```bash
QA_BASE_URL=https://<staging> \
  npx playwright test --config=playwright.staging.config.ts \
  --grep "staging-functional.storefront"
```

## 6. Правила для ИИ-ассистента

- Не предлагать `db:wipe`, `migrate:fresh`, `DROP DATABASE`, удаление
  существующей БД staging или изменение production.
- Не запрашивать и не вставлять в Issue/`qa-report.json` токены, пароли,
  email/телефоны реальных пользователей.
- Не считать «успешно протестировано» сценарий, отсутствующий в `tests[]`
  отчёта: отчёт — единственный источник фактически выполненных проверок.
- Стабильный релиз создаётся только после зелёных гейтов CI и подтверждения
  работоспособности на реальном хостинге, а не по факту analysis отчёта.
