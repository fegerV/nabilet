# Редизайн карточек мероприятий витрины NABILET

- **Дата:** 30.12.2026
- **Стенд:** https://daragent.ru
- **Коммит кода:** `79041cc26066c88a812e178447dcbdf7186a5e10`
- **Версия продукта:** 1.17.18 (канал `staging`)
- **CI:** [run 52771905247](https://github.com/fegerV/nabilet/actions/runs/52771905247) — **success**
- **Staging-сборка:** build `52771918631` — **success**, подпись проверена, установлена и подтверждена на стенде
- **Staging QA (smoke):** [run 52801031454](https://github.com/fegerV/nabilet/actions/runs/52801031454) — **success**

## Что изменено

Карточка мероприятия переработана под три диапазона ширины и получила единый
эффективный статус продаж. Публичная витрина, конструктор и API используют один
источник статуса; на карточке больше нет одновременно «В продаже» и «Скоро в
продаже», а дата и цена перенесены с афиши в информационную часть.

| Требование | Решение |
|---|---|
| До 600 px — одна горизонтальная карточка | Горизонтальная карточка по умолчанию: афиша 2:3 слева, информация и кнопка справа |
| 601–1023 px — две в ряд | Две колонки, вертикальная карточка с крупной афишей |
| ≥1024 px — 3–4 в ряд по настройкам | Колонки из конструктора: 3 по умолчанию, 4 — настройкой; существующая опция 2 сохранена для обратной совместимости |
| Мобильная карточка | Афиша 2:3 слева; справа название (до 3 строк), дата, время, площадка, цена, статус и кнопка; избранное и возраст — в информационной части, не на афише |
| Интерактивные элементы ≥44 px | Кнопка действия и избранное — минимум 44×44 px |
| Отступы 12–16 px, радиус 12–16 px | Внутренние отступы 12–14 px; радиус карточки `clamp(12px, var(--radius), 16px)` |
| Карточка для компьютера | Крупная афиша сверху, информация снизу, равная высота в ряду, цена и кнопка в едином нижнем блоке |
| Наведение без скачков | Только тень, цвет и подъём на 3 px + лёгкий масштаб изображения; размеры и соседние карточки не меняются |
| Статусы | Один серверный `sales_status`; одна подпись и одна кнопка на карточке |
| Визуальный стиль | Дата, цена, статус и избранное убраны с изображения; убраны градиенты, полупрозрачные плашки и декор; цвета — из токенов темы; светлая и тёмная темы |
| Без изображения | Нейтральная заглушка; она же показывается, пока ленивая афиша грузится, и при ошибке загрузки URL |
| Настройки конструктора | `mobileLayout`: горизонтальные (по умолчанию), вертикальные, компактная сетка 2×N |
| Предпросмотр | Вкладка «Предпросмотр» показывает два живых экрана: мобильный и десктопный; изменения черновика видны сразу, без сохранения |

## Единый статус продаж

Новый доменный резолвер `EventSalesStatusResolver` сводит в одно решение:

- статус мероприятия (`cancelled` → отмена, `completed`/`archived` → завершено);
- ближайший будущий активный сеанс (прошедшие и отменённые не выбираются, пока есть другой);
- статус сеанса (`on_sale`, `scheduled`, `sold_out`, `closed`, `cancelled`, `completed`);
- окно продаж (`sales_start_at` / `sales_end_at`, через существующий `SalesWindow`);
- остаток билетов и минимальную цену (включая fallback по инвентарю).

`EventResource` отдаёт `sales_status`/`salesStatus` и `sales_session_id`/`salesSessionId`.
`sales_open` каждого сеанса считается тем же резолвером, поэтому выбранный сеанс не
может иметь `sales_open = true` при статусе, отличном от `on_sale`. Фронтенд
использует серверное значение; локальный расчёт оставлен только как совместимый
фолбэк для старой выдачи API без `sales_status`.

| `sales_status` | Подпись | Кнопка | Покупка |
|---|---|---|---|
| `on_sale` | В продаже | Купить билет | да |
| `coming_soon` | Скоро в продаже | Подробнее | нет |
| `sold_out` | Все билеты проданы | Подробнее | нет |
| `sales_closed` | Продажи закрыты | Подробнее | нет |
| `cancelled` | Мероприятие отменено (для отменённого события) / Сеанс отменён (для отменённого сеанса) | Подробнее | нет |
| `ended` | Мероприятие завершено | Подробнее | нет |

На карточке нет ни `NStatusBadge` события, ни второй sales-плашки: статус
выводится один раз, кнопка — один раз. `NBadge` категории также заменён
текстовым eyebrow, чтобы не плодить плашки поверх контента.

## Скриншоты

### До и после на реальном staging

| До, 390 px | После, 390 px |
|---|---|
| ![До, 390](before/catalog-390.png) | ![После, 390](after/catalog-390.png) |

| До, 1440 px | После, 1440 px |
|---|---|
| ![До, 1440](before/catalog-1440.png) | ![После, 1440](after/catalog-1440.png) |

До: на телефоне две колонки, кнопки обрезаны, одновременно видны «В продаже» и
«СКОРО В ПРОДАЖЕ». После: одна горизонтальная карточка в ряд, один статус,
кнопка целиком в карточке.

### Все статусы, длинное название и отсутствующая обложка (фикстуры)

- [Мобильная витрина, 390 px](after/fixtures-mobile-390.png)
- [Мобильная витрина, 320 px](after/fixtures-mobile-320.png)
- [Светлая тема, 390 px](after/fixtures-light-390.png)
- [Компактная сетка 2×N, 390 px](after/fixtures-compact-390.png)
- [Планшет, 768 px](after/fixtures-tablet-768.png)
- [Десктоп, 1440 px](after/fixtures-desktop-1440.png)
- [Десктоп, 4 колонки](after/fixtures-columns4-1440.png)

### Конструктор витрины

![Конструктор: мобильный и десктопный предпросмотр](after/builder-preview-local.png)

## Проверки

### Локально

| Проверка | Результат |
|---|---|
| `npm run typecheck` (`vue-tsc --noEmit`) | pass |
| `npm test` (Vitest) | **657 tests / 64 files** — pass |
| `npm run build` (production + PWA) | pass, 578 modules |
| Playwright, `storefront-cards.spec.ts` | **25 tests** — pass; ширины 320, 360, 375, 390, 430, 601, 600/601 boundary, 768, 1023, 1024, 1440, 1920; все статусы, длинное название, отсутствующая и битая обложка, светлая тема, hover, компактная/вертикальная раскладка |
| Playwright, `storefront-builder-preview.spec.ts` | pass; два предпросмотра, переключение черновика на компактную сетку без сохранения |
| Playwright против **установленного staging** (`https://daragent.ru`) | **25/25** — pass (повторный полный прогон; первый прогон дал одну транзиентную ошибку статуса, после чего тест и вся группа прошли) |
| `php artisan test` (Events/Storefront-выборка) | **48 tests / 223 assertions** — pass; из них новый `EventEffectiveSalesStatusTest` — 8 tests / 106 assertions |
| `php tests/run.php EventSalesStatusResolver` | **25 tests / 79 assertions** — pass |
| `php tests/run.php` (весь dependency-free набор) | 1166 methods, 3073 assertions — pass |
| `php tools/lint.php` | pass, 2744 файла; неявно nullable — 0 |
| `php tools/verify-purity.php` | 179 файлов, 0 нарушений |
| PHPStan (изменённые файлы и полный прогон) | 0 ошибок |
| `verify-openapi` (обе копии), `verify-spec-parity`, `verify-autoload`, `verify-module-structure`, `verify-route-ownership`, `verify-contract-schema` | pass; derived-поля статуса задокументированы в OpenAPI и приняты как осознанный drift (13 accepted, 0 drift) |

**Замечание о полном локальном PHPUnit.** На Windows-машине полный прогон
`vendor/bin/phpunit` дал 18 errors и 9 failures — все в `MediaApiTest`,
`EncryptedRestoreTest`, `TicketTemplateSnapshotTest` и тестах `Updater` из-за
`mkdir(): Permission denied` / `rmdir(): Directory not empty` в `storage/` и
`storage/framework/testing`, то есть из-за прав локальной ФС, а не изменений
карточек. Ни один тест Events/Storefront не упал. В CI оба PHP-набора (MySQL 8.4
и 5.7), статический анализ и hosting acceptance зелёные.

### CI

- Run [52771905247](https://github.com/fegerV/nabilet/actions/runs/52771905247) для коммита `79041cc2` — **success**: verifiers, static analysis (PHPStan), оба PHP-набора (MySQL 8.4 и 5.7), container files, QR readability, frontend (types/tests/build), оба прогона hosting acceptance (purchase, refund, upgrade, organizer, OAuth).
- Предыдущий прогон `52766480145` для коммита `41022fe0` прошёл полностью; он выявил и закрепил исправление доступной ссылки «Открыть событие …», используемой purchase/organizer сценариями.

### Staging

- Workflow `staging-pull-publish.yml`: run [52771918631](https://github.com/fegerV/nabilet/actions/runs/52771918631), attempt 2 — `Build signed development build` **success**, `Publish signed build to the staging channel` **success**, `Wait until staging reports the exact build` **success**. Встроенный в этот запуск QA-smoke дважды получил сетевой `status=0` от `STAGING_URL`; отдельный запуск `staging-qa.yml` (smoke, run `52801031454`) на том же установленном коммите — **success**. Это сетевая нестабильность окружения, а не ошибка сборки: `Wait` и отдельный QA используют тот же стенд и проходят.
- Первый запуск ожидания истёк по таймауту до установки; сборка установилась позже. После установки повторный запуск `Wait` прошёл за 14 секунд.
- **Установленная версия подтверждена** `GET https://daragent.ru/api/v1/health`:
  `version=1.17.18`, `channel=staging`, `commit=79041cc26066c88a812e178447dcbdf7186a5e10`, `build_number=52771918631`, `status=ok`.
- **Подпись артефакта проверена независимо:** манифест и архив скачаны из release `staging`
  (build `52771918631`), `php tools/verify-release-artifact.php --check-signature` →
  `ARTIFACT OK — ... sha256 669be8e418f7, signature valid`.
- **Публичная проверка:** `/event/xcho-demo` отвечает 200, содержит 2 блока
  `application/ld+json`; `sitemap.xml` — 200. Playwright-регрессии на установленной
  версии — 25/25.
- События, цены и состояния продаж на стенде не изменялись: те же 4 мероприятия
  (`id` 1, 2, 4, 5), те же цены и возраста; изменилось только представление.

## Совместимость

- **Избранное:** кнопка-сердце сохранила `aria-label`, `aria-pressed` и вызов
  `/me/events/{public_id}/favorite`; покрыто прежними и новыми тестами.
- **Поиск, фильтры, категории, жанры, календарь:** логика не менялась; карточка
  по-прежнему показывает категорию и площадку, фильтры — в `PosterGridWidget`.
- **Ссылки:** вся карточка по-прежнему открывается доступной ссылкой
  «Открыть событие …»; CTA ведёт на тот же `/event/{slug|id}`. Это проверено
  отдельным e2e-тестом и сценариями purchase/organizer в CI.
- **SEO и Schema.org:** серверные метаданные и JSON-LD не затрагивались;
  `/event/xcho-demo` отвечает 200 и содержит 2 блока `application/ld+json`.
- **Цена и доступность:** `price_from_minor`, `available_seats`, `sales_open`
  сохранены; добавлены только вычисляемые `sales_status*`.
- **Корзина и оформление заказа:** не изменялись; hosting acceptance проходит
  покупку, возврат, апгрейд и OAuth.
- **`FeaturedWidget`:** переведён на ту же `EventCard`, чтобы статусы и цены не
  расходились между виджетами.

## Изменённые файлы

### Бэкенд и контракт

- `app/Modules/Events/Domain/EventSalesFacts.php` (новый)
- `app/Modules/Events/Domain/SessionSalesFacts.php` (новый)
- `app/Modules/Events/Domain/EventSalesStatus.php` (новый)
- `app/Modules/Events/Domain/EventSalesStatusResolution.php` (новый)
- `app/Modules/Events/Domain/EventSalesStatusResolver.php` (новый)
- `app/Modules/Events/Domain/EventStatus.php`
- `app/Modules/Events/Http/Resources/EventResource.php`
- `app/Modules/Events/Services/EventSalesService.php`
- `app/Modules/Storefront/Services/StorefrontService.php`
- `docs/openapi.yaml`
- `nabilet_core_spec/openapi.yaml`
- `tools/verify-contract-schema.php`

### Фронтенд

- `resources/js/components/storefront/EventCard.vue`
- `resources/js/components/storefront/widgets/PosterGridWidget.vue`
- `resources/js/components/storefront/widgets/FeaturedWidget.vue`
- `resources/js/components/admin/SectionInspector.vue`
- `resources/js/components/admin/StorefrontPreviewPane.vue` (новый)
- `resources/js/pages/admin/AdminStorefrontPage.vue`
- `resources/js/lib/eventSales.ts` (новый)
- `resources/js/lib/storefrontPreview.ts` (новый)
- `resources/js/lib/storefront.ts`
- `resources/js/lib/types.ts`
- `package.json`

### Тесты

- `tests/Feature/Events/EventEffectiveSalesStatusTest.php` (новый)
- `tests/Feature/Storefront/StorefrontConfigTest.php`
- `tests/Unit/EventSalesStatusResolverTest.php` (новый)
- `tests/Unit/Storefront/eventSales.test.ts` (новый)
- `tests/Unit/Storefront/EventCard.test.ts` (новый)
- `tests/Unit/Storefront/storefrontEditor.test.ts`
- `tests/e2e/storefront-cards.spec.ts` (новый)
- `tests/e2e/storefront-builder-preview.spec.ts` (новый)

## Примечания

- Локальный `php tools/verify-status-literals.php` (не входит в CI) по-прежнему
  сообщает о трёх старых литералах в `AgentActionService` и `QARunner`; к
  изменённым файлам они не относятся.
- Встроенный QA-smoke в `staging-pull-publish` был нестабилен по сети (`status=0`
  на всех проверках); отдельный `staging-qa` smoke на том же коммите прошёл.
  Код и стенд при этом здоровы: health, Playwright и подпись артефакта проверены.
- Для локального браузерного прогона использовался Vite с проксированием API на
  локальный Laravel: штатный PHP-сервер на этой машине отдаёт `.js/.css` с
  неверным MIME. На staging и в CI используется штатная сборка.
