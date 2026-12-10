# Подключение ChatGPT (и совместимых MCP-клиентов)

Дата: 2026-12-10 · Версия: 1.17.6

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
| OAuth 2.1 (CIMD) | ChatGPT и клиенты, поддерживающие OAuth | вкладка «OAuth» → включить CIMD/DCR; зарегистрировать клиента; получить client_id/client_secret |
| Bearer PAT | клиенты с произвольными заголовками | вкладка «Права доступа» → «Выпустить токен» → выбрать abilities |
| REST API (GPT Actions) | существующие интеграции | `/api/v1/agent/openapi.json` + PAT |

## 4. OAuth 2.1

Маршруты OAuth (под доменом):

```
GET  /.well-known/oauth-authorization-server   (AS metadata)
GET  /.well-known/oauth-protected-resource      (resource metadata)
GET  /.well-known/openid-configuration          (если включено)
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

### Callback URL

Для клиента ChatGPT укажите redirect URI:
```
https://<домен>/oauth/callback
```
Точный адрес виден в админке «ИИ-агент → OAuth → Callback URI» — используйте
именно его (без завершающего слэша).

### Диагностика подключения

- вкладка «Диагностика» в админке: этап сбоя (клиент не зарегистрирован,
  нет CIMD-метаданных, ошибка redirect URI, потерян client_id, ошибка PHP-
  сессии, ошибка обмена кода, недостаточно прав, ошибка внешнего HTTP);
- агент: `get_oauth_diagnostics` — без секретов, токенов и кодов.

Секреты, коды авторизации и токены никогда не пишутся в журналы и не
возвращаются API.

## 5. Способности (abilities) и scopes

| Ability | Scope OAuth | Что даёт |
|---|---|---|
| `agent:read` | `agent:read` | чтение данных своей организации |
| `agent:system:read` | `agent:system:read` | системная диагностика (только системный администратор) |
| `agent:content:read` | `agent:content:read` | контент, залы, схемы, SEO |
| `agent:events:write` | `agent:events:write` | черновики мероприятий |
| `agent:schemas:publish` | `agent:schemas:publish` | публикация схем залов (после одобрения) |
| `agent:refunds:write` | `agent:refunds:write` | подготовка возвратов (подтверждение REFUND) |
| `agent:actions:confirm` | `agent:actions:confirm` | исполнение подтверждённых действий |
| `agent:content:write` | `agent:content:write` | подготовка изменений контента |
| `agent:tests:read` | `agent:tests:read` | чтение тестовых сценариев и результатов |
| `agent:tests:run` | `agent:tests:run` | запуск/отмена тестов (только системный администратор) |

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
        "scopes": ["agent:read", "agent:system:read"]
      }
    }
  }
}
```

## 7. Что НЕ выдаётся агенту

Полные дампы БД, `.env`, пароли, токены, QR-секреты, персональные данные
покупателей, содержимое `env.txt` архивов. Все диагностические инструменты
обезличены.

## 8. Честная оговорка

Локальный прогон OAuth-тестов НЕ равносилен подключению реального ChatGPT:
финальная приёмка — открыть админку, скопировать параметры, выполнить OAuth-
цикл в реальном клиенте и вызвать инструмент MCP.
