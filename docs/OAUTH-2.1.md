# OAuth 2.1 для MCP-сервера NABILET (1.17.4)

Сервер MCP может подключаться к ChatGPT и Codex через OAuth 2.1 без ручного
Bearer-токена. Старый способ (`Authorization: Bearer <PAT>` с `agent:read`)
**продолжает работать** — это обратная совместимость, а не миграция с отключением.

## Важно про адреса

Все публичные URL вычисляются из `APP_URL` установки (`config/oauth.php` →
`OAuthIssuer`). Ни один адрес не привязан к `daragent.ru` или другому домену.
Если на сайте неверный `APP_URL`, OAuth не сработает — сначала исправьте его
и выполните `php artisan config:clear`.

## Компоненты

| Роль | Где |
|---|---|
| Resource Server | `POST /mcp` (существующий MCP-сервер) |
| Authorization Server | та же установка: `/oauth/*` и `.well-known/*` |
| Client | ChatGPT, Codex или другой MCP-клиент с PKCE S256 |

## Discovery

| Endpoint | Назначение |
|---|---|
| `GET /.well-known/oauth-protected-resource` | RFC 9728: `resource`, `authorization_servers`, `scopes_supported` |
| `GET /.well-known/oauth-protected-resource/mcp` | тот же документ для path-specific discovery |
| `GET /.well-known/oauth-authorization-server` | RFC 8414: endpoint'ы, `issuer`, PKCE, `iss`-поддержка |

Пример ответа protected resource:

```json
{
  "resource": "https://ваш-домен/mcp",
  "authorization_servers": ["https://ваш-домен"],
  "scopes_supported": ["mcp:read", "mcp:system:read", "mcp:content:read", "..."]
}
```

Пример metadata authorization server:

```json
{
  "issuer": "https://ваш-домен",
  "authorization_endpoint": "https://ваш-домен/oauth/authorize",
  "token_endpoint": "https://ваш-домен/oauth/token",
  "registration_endpoint": "https://ваш-домен/oauth/register",
  "revocation_endpoint": "https://ваш-домен/oauth/revoke",
  "authorization_response_iss_parameter_supported": true,
  "client_id_metadata_document_supported": true,
  "code_challenge_methods_supported": ["S256"],
  "token_endpoint_auth_methods_supported": ["none"]
}
```

`iss` возвращается в каждом authorization-ответе, включая ошибки, и в точности
равен `issuer` (RFC 9207). Клиент обязан сравнивать его строково, без
нормализации.

## Endpoint'ы

| Метод | Путь | Роль |
|---|---|---|
| GET | `/oauth/authorize` | вход + экран согласия; принимает `client_id`, `redirect_uri`, `response_type=code`, `code_challenge`, `code_challenge_method=S256`, `resource`, `scope`, `state` |
| POST | `/oauth/authorize/login` | проверка логина/пароля существующей системы входа |
| POST | `/oauth/authorize` | подтверждение или отказ (`decision=approve\|deny`) |
| POST | `/oauth/token` | `grant_type=authorization_code` (+ `code_verifier`) или `refresh_token` |
| POST | `/oauth/register` | Dynamic Client Registration (RFC 7591) |
| POST | `/oauth/revoke` | отзыв токена (RFC 7009) |

`resource` обязателен и в authorize, и в token: токен привязывается к
аудитории `APP_URL/mcp`, и `/mcp` отвергает токен для другого ресурса.

## Регистрация клиента

1. **CIMD (предпочтительно).** `client_id` — HTTPS URL на JSON-документ с
   `client_id`, `client_name`, `redirect_uris`. Сервер скачивает документ один
   раз, проверяет совпадение `client_id` и redirect URI, кеширует результат в
   `oauth_clients`. SSRF-защита: только публичные HTTPS-хосты, таймаут и лимит
   размера.
2. **DCR.** `POST /oauth/register` с `redirect_uris`, `client_name`,
   `token_endpoint_auth_method=none`. Возвращает `client_id`, который работает
   только с этим authorization server (этой установкой).
3. **Предрегистрация.** Клиент создаётся в админке «ИИ-агент → OAuth → Клиенты».

Секреты не нужны: публичные клиенты используют PKCE S256.

## Scopes и привилегии

| Scope | Соответствующая способность | Кто может получить |
|---|---|---|
| `mcp:read` | `agent:read` | администратор организации |
| `mcp:content:read` | `agent:content:read` | администратор организации |
| `mcp:content:write` | `agent:content:write` | администратор организации |
| `mcp:events:write` | `agent:events:write` | администратор организации |
| `mcp:schemas:publish` | `agent:schemas:publish` | администратор организации |
| `mcp:refunds:write` | `agent:refunds:write` | администратор организации |
| `mcp:actions:confirm` | `agent:actions:confirm` | администратор организации |
| `mcp:system:read` | `agent:system:read` | **только** `NABILET_PLATFORM_ADMINS` |
| `offline_access` | технический, refresh token | все |

Новые права через OAuth не появляются: запрошенные scope сверх потолка
пользователя тихо отбрасываются при выдаче токена. Write-действия остаются
двухфазными — агент только готовит снимок в `agent_actions`, человек одобряет
его в админке.

## Время жизни и отзыв

- authorization code — 60 с, одноразовый (погашается в транзакции с `lockForUpdate`);
- access token — 900 с (настраивается `NABILET_OAUTH_ACCESS_TTL`, 60..3600);
- refresh token — 14 дней (`NABILET_OAUTH_REFRESH_TTL`), при обмене прежний
  аннулируется — replay не даёт новый доступ;
- отзыв через `/oauth/revoke`, через админку или при удалении клиента/согласия.

В БД лежат только SHA-256 хэши кодов и токенов. Журнал `oauth_audit` содержит
только whitelisted поля: хэш клиента, scopes, код ошибки, grant type, ресурс,
IP и User-Agent. Открытые токены, коды, `state` и `client_secret` в логи не
попадают.

## Админка

«ИИ-агент» → вкладка **OAuth 2.1**:

- **Обзор** — включение, все вычисленные адреса, TTL, scope'ы, проверки маршрутов;
- **Клиенты** — список, создание (client_id показывается один раз), удаление;
- **Авторизации** — активные/истёкшие/отозванные токены, отзыв;
- **Разрешения** — данные согласий, отзыв вместе со всеми токенами клиента;
- **Журнал** — решения OAuth без секретов;
- **Диагностика** — доступность discovery/authorize/token/register/revoke,
  PKCE, `iss`, счётчики и неудачные авторизации за 24 часа;
- **Инструкции** — готовый конфиг MCP-клиента и шаги для ChatGPT/Codex.

Настройки сервера, клиенты и диагностика доступны только системному
администратору (`NABILET_PLATFORM_ADMINS`).

## Обновление существующей установки

1. Обновите код до 1.17.4.
2. Выполните миграции: `php artisan migrate --force`. Создадутся пять таблиц
   `oauth_*`; существующие данные и билетная система не затрагиваются.
3. `php artisan config:clear` — чтобы подхватить новый `config/oauth.php`.
4. Проверьте `https://ваш-домен/.well-known/oauth-protected-resource` — должен
   вернуться JSON с вашим доменом.
5. Старые Bearer-токены продолжают работать, перевыпускать их не нужно.

На Timeweb не требуется никакой постоянно работающий сервис: все endpoint'ы —
обычные HTTP-маршруты Laravel, работающие через PHP-FPM/CGI.

## Переменные окружения

| Переменная | По умолчанию | Смысл |
|---|---|---|
| `NABILET_OAUTH_ENABLED` | `true` | выключение OAuth |
| `NABILET_OAUTH_CIMD_ENABLED` | `true` | реклама и приём CIMD; при `false` клиенты идут через DCR |
| `NABILET_OAUTH_DCR_ENABLED` | `true` | реклама и приём `/oauth/register` |
| `NABILET_OAUTH_CIMD_DNS_CHECK` | `true` | DNS-проверка хоста до загрузки документа |
| `NABILET_OAUTH_CIMD_ALLOW_UNRESOLVABLE` | `true` | разрешить загрузку, если `gethostbyname` недоступен (факт пишется в журнал) |

Переключатели CIMD/DCR можно менять в админке без правки `.env`: они хранятся
в таблице `oauth_settings` и перекрывают дефолты окружения. Там же есть
проба CIMD по URL — она показывает, валиден ли URL, включён ли механизм,
загрузился ли документ и какие redirect URI он объявляет. Секреты и токены
в ответе и в журнале не присутствуют.
| `NABILET_OAUTH_ACCESS_TTL` | `900` | время жизни access token, с |
| `NABILET_OAUTH_REFRESH_TTL` | `1209600` | время жизни refresh token, с |
| `NABILET_OAUTH_CODE_TTL` | `60` | время жизни authorization code, с |
| `NABILET_OAUTH_CONSENT_TTL` | `2592000` | срок согласия |
| `NABILET_OAUTH_CIMD_CACHE` | `3600` | кеш CIMD-документа, с |
| `NABILET_OAUTH_CIMD_TIMEOUT` | `5` | таймаут загрузки CIMD, с |

## Диагностика

- `401` без токена — норма: в `WWW-Authenticate` указан `resource_metadata`,
  клиент должен начать OAuth-поток.
- `403 insufficient_scope` — у токена нет нужных scope; клиент делает step-up
  авторизацию с объединением прежних и новых scope.
- `invalid_grant` на обмене — код/refresh уже использован или истёк.
- `invalid_client` — `client_id` не найден и не является валидным CIMD URL.
- `403 Forbidden` от Apache на `/.well-known/*` (а не JSON от Laravel) — в
  `public_html/.htaccess` стоял blanket-запрет `<FilesMatch "^\.">`, который
  ловил компонент `.well-known`. С 1.17.4 запрет сужен до конкретных
  чувствительных файлов, а discovery явно проксируется на `index.php`. Если на
  уже установленном сайте остался старый `.htaccess`, замените только этот
  файл — миграции и код перезаливать не нужно.
- Если ChatGPT не показывает окно привязки — проверьте, что в `tools/list`
  у инструментов есть `_meta.securitySchemes` и что discovery отдаёт JSON,
  а не SPA-оболочку.
