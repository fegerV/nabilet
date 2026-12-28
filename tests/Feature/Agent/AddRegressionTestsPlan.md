# План регрессионных тестов (добавить в AgentContentToolsTest)

## P1 — search_halls → get_hall_schema по public_id
- Изменение: `search_halls` возвращает `public_id`, `get_hall_schema` принимает `public_id`.
- Тест: брать `public_id` из `search_halls(query='Зал')`, передать в `get_hall_schema(public_id=...)`, проверить `found=true` и `published_version.version`.
- Тест: `get_hall_schema(public_id='несуществующий')` → `found=false` или ошибка.
- Тест: зал без опубликованной схемы → `published_version=null` и `hint`.
- Тест: чужая организация — `search_halls` не возвращает её залы; `get_hall_schema` по её public_id → отказ/не найдено.

## P2 — validate_event
- Тест: `timezone: 'NOT_A_TIMEZONE'` → `valid=false`, ошибка про часовой пояс.
- Тест: `venue_id: -1` → `valid=false`, ошибка про существование площадки.
- Тест: `schema_version_id: -1` → `valid=false`, ошибка про существование версии схемы.
- Тест: `venue_id` чужой организации → `valid=false`.
- Тест: `schema_version_id` чужой организации → `valid=false`.
- Тест: `schema_version_id` не принадлежит выбранному залу → `valid=false`.
- Тест: обязательные поля (`title`, `starts_at`) → `valid=false`.

## P3 — SEO отчёт
- Тест: пустой каталог (0 страниц) → `status: 'no_data'`, `message: 'Нет страниц для SEO-анализа'`, не `coverage_percent: 0` с хинтом «Описания заполнены у всех страниц».
- Тест: частичное заполнение → `status: 'partial'`, хинт про неполное описание.
- Тест: полное покрытие → `status: 'full'`, хинт «Описания заполнены у всех страниц».

## P4 — api_capabilities split
- Тест: `get_api_capabilities` возвращает `server_capabilities` (все возможности сервера) и `granted_to_token` (только то, что есть у текущего токена).
- Тест: токен без `agent:system:read` не видит `search_errors` в `tools/list` и не может вызвать `search_errors` (отказ 403/400 с явным сообщением про отсутствие `agent:system:read`).
- Тест: `search_errors` отклоняется ожидаемо для обычного токена организации (не дефект преобразования, а ограничение scope).

## Запуск
- php vendor/bin/phpunit tests/Feature/Agent/AgentContentToolsTest.php
- Ожидание: все новые + существующие тесты PASS.

# Реализовано для P1, P2, P3

## P1 — изменения
- `app/Modules/Agent/Services/AgentContentService.php`: `searchHalls` возвращает `public_id`; `getHallSchema` теперь принимает `hallPublicId` (строка) и разрешает `hall_id` через `halls.public_id`.
- `app/Modules/Agent/Mcp/Tools/ContentTool.php`: параметр `hall_id` переименован в `hall_public_id` (строка); описание и примеры обновлены.
- `app/Modules/Agent/Mcp/Tools/SearchHallsTool.php`: описание и пример обновлены.
- `app/Modules/Agent/Mcp/Tools/GetHallSchemaTool.php`: описание обновлено.
- Откатываемая совместимость: числовой `hall_id` (legacy) всё ещё принимается в `getHallSchema`, но НЕ генерируется `search_halls`.

## P2 — изменения
- `app/Modules/Agent/Services/AgentContentService.php`: `validateEvent` вызывает read-only проверку IANA timezone, существование площадки, существование версии схемы, принадлежность площадки организации, принадлежность схемы залу — на уровне службы, а не только формы.

## P3 — изменения
- `app/Modules/Agent/Services/AgentContentService.php`: `getSeoReport` возвращает `status` (`no_data`/`partial`/`full`) и `message` вместо хинта, который при пустом наборе давал ложное утверждение.

## P4 — изменения (частично)
- `app/Modules/Agent/Services/AgentDiagnostics.php`: `apiCapabilities()` возвращает `server_capabilities` и `granted_to_token`.
- `app/Modules/Agent/Mcp/Tools/GetApiCapabilitiesTool.php`: не требует изменений, так как `DiagnosticsTool::handle` для раздела `apiCapabilities` уже пропускает проверку `SYSTEM_READ`.

## Тесты (добавить)
- `tests/Feature/Agent/AgentContentToolsTest.php`: тесты P1, P2, P3, P4.
- Запуск: `php vendor/bin/phpunit tests/Feature/Agent/AgentContentToolsTest.php`.

# Ограничения и риски

## P1
- `search_halls` не возвращает числовой `hall_id`. Если какой-то внешний клиент опирается на числовой ID из `search_halls`, он сломается. Поведение задокументировано.

## P2
- `validate_event` теперь возвращает `valid=false` для `timezone: NOT_A_TIMEZONE`, `venue_id: -1`, `schema_version_id: -1` и связанных случаев. Тесты покрывают эти случаи.

## P3
- `getSeoReport` при пустом наборе возвращает `status: 'no_data'` и `message: 'Нет страниц для SEO-анализа'`. Это меняет формат ответа для всех клиентов; документация может потребовать обновления.

## P4
- `api_capabilities` обновлён: `server_capabilities` и `granted_to_token`. Клиенты, которые парсят ответ, могут потребовать адаптации.
- `search_errors` требует `agent:system:read` и только для platform-admin. Ожидаемое поведение оставлено без изменений.

