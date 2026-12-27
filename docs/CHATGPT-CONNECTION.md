# Подключение ChatGPT (и совместимых MCP-клиентов)

Дата: 2026-12-15 · Версия: 1.17.8

## 1. Что нужно от владельца

1. Установить NABILET (см. `README-INSTALL.txt`).
2. Настроить планировщик (cron) — иначе очередь и диагностика не работают.
3. Открыть админку → «ИИ-агент».

## 2. Адрес MCP (Streamable HTTP)

Раздел «ИИ-агент» → «Подключение» показывает фактический публичный адрес,
рассчитанный из `APP_URL`:

```
https://<домен>/mcp
```

Это основной транспорт. HTTP-запросы идут с `Accept: application/json, text/event-stream`.

## 3. Три способа подключения

| Способ | Для кого | Как настроить |
|---|---|---|
| OAuth 2.1 (CIMD) | ChatGPT и клиенты, поддерживающие OAuth | вкладка «Подключение» → скопировать `https://<домен>/mcp` в ChatGPT; OAuth 2.1 с CIMD (`none` или `private_key_jwt`) работает без персонального Bearer-токена |
| Bearer PAT | клиенты с произвольными заголовками | вкладка «Права доступа» → «Выпустить токен» → выбрать abilities |
| REST API (GPT Actions) | существующие интеграции | `/api/v1/agent/openapi.json` + PAT |

## 4. OAuth 2.1

Маршруты OAuth (под доменом):

```
GET  /.well-known/oauth-authorization-server   (AS metadata)
GET  /.well-known/oauth-protected-resource      (resource metadata)
POST /oauth/register                            (DCR, если включён)
GET  /oauth/authorize
POST /oauth/token
POST /oauth/revoke
GET  /mcp                                     (protected resource)
```

Что поддерживается:
- Authorization Code + PKCE S256 (обязательно);
- refresh-токены с ротацией; отзыв (revocation);
- resource indicator (`resource=https://<домен>/mcp`);
- запрет повторного использования authorization code;
- CIMD-политика сети (только публичные адреса, запрет NAT64/6to4/приватных);
- scope enforcement: каждый инструмент MCP привязан к своему scope (см. §5).

### Redirect URI

Redirect URI НЕ выдумывается на домене NABILET: для **публичных PKCE-клиентов**
(например, ChatGPT) redirect URI задаётся интерфейсом самого клиента и передаётся
при регистрации (DCR `redirect_uris` или предварительная регистрация). Возьмите
адрес из кабинета/интерфейса реального клиента и укажите его в запросе
авторизации и обмене кода. Если клиент не требует секрета
(`token_endpoint_auth_method=none`), `client_secret` не запрашивается и не
генерируется.

### Диагностика подключения

- вкладка «Диагностика» в админке: этап сбоя (клиент не зарегистрирован,
  нет CIMD-метаданных, ошибка redirect URI, потерян client_id, ошибка PHP-
  сессии, ошибка обмена кода, недостаточно прав, ошибка внешнего HTTP);
- агент: `get_oauth_diagnostics` — без секретов, токенов и кодов.

Секреты, коды авторизации и токены никогда не пишутся в журналы и не
возвращаются API.

## 5. Способности (abilities) и scopes

Токены OAuth получают **публичные OAuth scopes** `mcp:*`; внутри системы они
маппятся на agent-способности:

| Scope OAuth | Ability (внутр.) | Что даёт |
|---|---|---|
| `mcp:read` | `agent:read` | чтение данных своей организации |
| `mcp:system:read` | `agent:system:read` | системная диагностика (только системный администратор) |
| `mcp:content:read` | `agent:content:read` | контент, залы, схемы, SEO |
| `mcp:events:write` | `agent:events:write` | черновики мероприятий |
| `mcp:schemas:publish` | `agent:schemas:publish` | публикация схем залов (после одобрения) |
| `mcp:refunds:write` | `agent:refunds:write` | подготовка возвратов (подтверждение REFUND) |
| `mcp:actions:confirm` | `agent:actions:confirm` | исполнение подтверждённых действий |
| `mcp:content:write` | `agent:content:write` | подготовка изменений контента |
| `mcp:tests:read` | `agent:tests:read` | чтение тестовых сценариев и результатов (только системный администратор) |
| `mcp:tests:run` | `agent:tests:run` | запуск/отмена тестов (только системный администратор) |
| `offline_access` | — (технический) | выдача refresh-токена |

Write-инструменты меняют данные только после явного одобрения человека в
админке («ИИ-агент → Ожидают подтверждения»).

## 6. Пример конфига клиента

```json
{
  "mcpServers": {
    "nabilet": {
      "url": "https://<домен>/mcp",
      "transport": "streamable-http",
      "oauth": {
        "issuer": "https://<домен>",
        "authorization_endpoint": "https://<домен>/oauth/authorize",
        "token_endpoint": "https://<домен>/oauth/token",
        "scopes": ["mcp:read", "mcp:system:read"]
      }
    }
  }
}
```

Для публичных PKCE-клиентов `client_secret` не требуется: используйте
`token_endpoint_auth_method=none` и передавайте `code_verifier`.

## 7. Что НЕ выдаётся агенту

Полные дампы БД, `.env`, пароли, токены, QR-секреты, персональные данные
покупателей, содержимое `env.txt` архивов. Все диагностические инструменты
обезличены.

## 8. Честная оговорка

Локальный прогон OAuth-тестов НЕ равносилен подключению реального ChatGPT:
финальная приёмка — открыть админку, скопировать параметры, выполнить OAuth-
цикл в реальном клиенте и вызвать инструмент MCP.
