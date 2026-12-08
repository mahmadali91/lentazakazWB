# Конспект по Ozon API (для разработки сервиса)

Источник — официальные OpenAPI-спецификации Ozon, снимок **2026-10-18**:

- **Seller API** — `https://api-seller.ozon.ru`, 483 операции в 56 разделах
  ([docs.ozon.ru/api/seller](https://docs.ozon.ru/api/seller/), swagger `https://docs.ozon.ru/api/seller/swagger.json`);
- **Performance API** (реклама) — `https://api-performance.ozon.ru`, 48 операций в 6 разделах
  ([docs.ozon.ru/api/performance](https://docs.ozon.ru/api/performance/), swagger `https://docs.ozon.ru/api/performance/swagger.json`).

Снимки лежат локально: `references/ozon-seller-openapi.json` и `references/ozon-performance-openapi.json`.
Спека Seller API — 4,2 МБ, целиком её читать нельзя: ищите методы скриптом
`scripts/lookup_endpoint.py` (`tags`, `search <слово>`, `show <путь>`, `tag-info <раздел>`).
Тот же метод часто живёт в нескольких версиях — всегда смотрите `deprecated` и описание.

## Авторизация (Seller API)

Два заголовка, никакого OAuth-танца:

```http
POST /v1/seller/info HTTP/1.1
Host: api-seller.ozon.ru
Client-Id: 123456
Api-Key: 8f3c…
Content-Type: application/json

{}
```

- **Client-Id** — числовой ID кабинета продавца. **Api-Key** — ключ, созданный в кабинете:
  `seller.ozon.ru → Настройки → Seller API` (`https://seller.ozon.ru/app/settings/api-keys`).
- Ключ показывается **один раз** при создании; копию восстановить нельзя — только выпустить новый.
  В базе храним зашифрованным (`src/Core/Crypto.php`, AES-256-GCM), в интерфейсе — только подсказку.
- При создании выбирается **уровень доступа** (роль): «Только чтение», «Заказы», «Товары»,
  «Финансы» и т. п. Ключ только на чтение получит `403` на изменяющих методах.
- **Срок жизни ключа — 3 месяца.** Ozon не продлевает ключи: за неделю до истечения просим продавца
  выпустить новый. Дату окончания отдаёт `POST /v1/roles` → `expires_at`. Показываем её в «Магазинах»
  (`stores.key_expires_at`), а при 401 подсказываем выпустить новый ключ.
- Есть альтернативная авторизация **OAuth-токеном** (`Authorization: Bearer …`) — только для
  приложений Ozon, работающих от имени продавца. Сервису она не нужна.

Что означают ответы:

| HTTP | Что это | Что делаем |
|---|---|---|
| `401` | ключ или Client-Id неверны/отозваны | просим заменить ключ, синхронизацию останавливаем на час |
| `403` | у ключа нет нужной роли **или** метод требует подписки Premium | показываем, какую роль/подписку добавить |
| `404` | неверный путь (устаревшая версия) или объект не этого Client-Id | сверяемся со спекой |
| `429` | превышен лимит | ждём `Retry-After` секунд (не меньше 60) и повторяем |
| `5xx`, таймаут | сбой Ozon | повторяем чтение с задержкой, запись — только проверив результат |

**Почти всё — POST**, в том числе чтение (477 из 483 операций). Тело — JSON; если параметров нет,
всё равно шлём `{}` с `Content-Type: application/json`. GET — только скачивание файлов
(этикетки, PDF).

### Ошибки: google.rpc

```json
{"code": 5, "message": "POSTING_NOT_FOUND", "details": []}
```

`code` — это **gRPC-код, а не HTTP-статус**: `3` InvalidArgument, `5` NotFound, `7` PermissionDenied,
`8` ResourceExhausted (это лимит, как 429), `16` Unauthenticated. Сначала смотрим HTTP-статус,
потом `message`. `details[]` — массив `{typeUrl, value}`, человекочитаемого текста там обычно нет.

### Лимиты и их заголовки

По умолчанию — **50 запросов в секунду на Client-Id**. Если у метода свой лимит, он написан в
описании метода. В ответах приходят заголовки:

- `Ratelimit-Remaining` — сколько запросов осталось;
- `Retry-After` — через сколько секунд повторять (при `429`).

Наш клиент сохраняет сырые заголовки последнего ответа (`OzonClient::lastRateInfo()`) и пишет их в
журнал синхронизации; `OzonException` несёт `status`, `retryAfter` и `grpcCode`, а `isRateLimit()`
считает лимитом и `429`, и `code = 8`.

## Домены и версии

| Сервис | Домен | Авторизация |
|---|---|---|
| Seller API | `api-seller.ozon.ru` | `Client-Id` + `Api-Key` |
| Performance API (реклама) | `api-performance.ozon.ru` | OAuth2 `Bearer` (client_credentials) |

Песочницы нет — это живой кабинет. В `config/config.php` домены вынесены в `ozon.hosts`, чтобы
подменять их моком (`tools/mock-ozon.php`) при разработке.

Версии (`/v1`…`/v5`) сосуществуют, и старую могут отключить. Что важно на 2026-10-18:

- `/v3/posting/fbs/list` — **deprecated**, работаем с `/v4/posting/fbs/list`;
- `/v2/posting/fbo/list` — deprecated, работаем с `/v3/posting/fbo/list`;
- `/v3/finance/transaction/list` — устаревает **8 сентября 2026** (заменять на
  `/v1/finance/accrual/postings`, `/v1/finance/accrual/types`, `/v1/finance/accrual/by-day`);
- в товарных методах `total` отключат **23 ноября 2026** — переходим на `total_items`.

## Кабинет

### `POST /v1/seller/info` — информация о кабинете

Тело пустое. Ответ:

```json
{
  "company": {
    "name": "ООО «Ромашка»", "legal_name": "Общество с ограниченной ответственностью «Ромашка»",
    "inn": "7707083893", "ogrn": "1027700132195", "country": "Россия",
    "currency": "RUB", "ownership_form": "Частная собственность",
    "tax_system": "ОСНО"
  },
  "ratings": [{
    "name": "Финансовая устойчивость", "rating": "Высокий уровень",
    "status": "Активно", "value_type": "Количественный",
    "current_value": {"value": 85, "formatted": "AA+", "date_from": "…", "date_to": "…",
                      "status": {"danger": false, "warning": false, "premium": true}},
    "past_value": {"value": 78, "formatted": "A"}
  }],
  "subscription": {"is_premium": true, "type": "Профессиональный"}
}
```

- `company.currency` — **валюта кабинета**: в ней приходят все суммы из API. Пересчёт в рубли —
  курсом ЦБ (`src/Services/Fx.php`, таблица `fx_rates`).
- `tax_system` (`ОСНО`, `УСН`, …) нужна для НДС и налога в расчётах.
- `ratings[]` — рейтинги продавца (`current_value.status.premium` = идёт в зачёт Premium).
- `subscription.is_premium` — подписка Premium/Pro: от неё зависят лимиты аналитики и Premium-методы.

### `POST /v1/roles` — роли ключа и срок его действия

```json
{
  "expires_at": "2027-01-15T00:00:00Z",
  "roles": [
    {"name": "SellerAPI_ProductRead", "methods": ["ProductAPI_GetProductList"]},
    {"name": "SellerAPI_FinanceRead", "methods": ["…"]}
  ]
}
```

Это дешёвый способ понять, что умеет ключ (`methods` — operationId, не пути). Метод может быть
недоступен для ключа с ограниченной сетью — тогда роль есть, а запрос падает; поэтому реальные
права проверяем «пробными» запросами к разделам (`StoreService::info()` так и делает: отправления,
товары, цены, остатки, возвраты, финансы).

## Отправления

В Ozon единица заказа — **отправление (posting)**, внутри — несколько товаров. В ленте показываем
отправления, прибыль считаем по товарам.

### `POST /v4/posting/fbs/list` — список FBS/rFBS-отправлений

```json
{
  "filter": {
    "since": "2026-08-01T00:00:00Z",
    "to": "2026-09-01T00:00:00Z",
    "statuses": ["awaiting_packaging", "awaiting_deliver", "delivering", "delivered", "cancelled"],
    "last_changed_status_date": {"from": "2026-08-31T10:00:00Z", "to": "2026-09-01T00:00:00Z"}
  },
  "limit": 100,
  "cursor": "",
  "sort_dir": "ASC",
  "with": {"analytics_data": true, "financial_data": true}
}
```

- `since`/`to` — период **создания** отправления, RFC3339 с `Z`. Период **не больше года**,
  иначе `PERIOD_IS_TOO_LONG`.
- `last_changed_status_date` — период смены статуса (только у FBS). Это главный фильтр для
  инкремента: старые отправления меняют статус, и без него выкуп/отмену можно не увидеть.
  Окно берём с запасом (дата последнего изменения − 10 минут).
- `statuses[]`, `order_numbers[]`, `order_id`, `warehouse_ids[]`, `delivery_method_ids[]`,
  `provider_ids[]`, `integration_type_flow[]`, `is_blr_traceable` — дополнительные фильтры.
- `limit` — размер страницы; в примерах Ozon 100, у нас `PAGE = 100`. `cursor` — строковый
  указатель, приходит в ответе; `sort_dir` — `ASC`/`DESC`. Сортировка стабильная, поэтому
  инкремент всегда `ASC`.
- `with` — что добавить в ответ: `analytics_data`, `financial_data`, `barcodes`, `legal_info`.

Ответ:

```json
{"cursor": "…", "has_next": true, "postings": [ … ]}
```

Поля отправления (главные):

| Поле | Что это |
|---|---|
| `posting_number` | номер отправления (`12345-0001-1`) — наш первичный ключ |
| `order_number` | номер заказа (`12345-0001`) |
| `order_id` | внутренний ID заказа Ozon |
| `status` / `substatus` | статус и подстатус (см. таблицы ниже) |
| `created_at` | создано |
| `in_process_at` | начало обработки (сборки) |
| `shipment_date` | до какого момента собрать (рекомендованное время отгрузки; за просрочку — новый тариф) |
| `shipment_date_without_delay` | отгрузка без просрочки |
| `delivering_date` | передано в доставку |
| `delivery_schema` | схема: `FBO`, `FBS`, `Crossborder`, `SDS` |
| `products[]` | `sku`, `offer_id`, `name`, `quantity`, `price{amount,currency}`, `weight`, `imei[]` |
| `analytics_data` | `region`, `city`, `delivery_type`, `warehouse`, `warehouse_id`, `tpl_provider`, `tpl_provider_id`, `is_legal`, `is_premium`, `payment_type_group_name`, `delivery_date_begin/end` |
| `cancellation` | `cancel_reason`, `cancel_reason_id`, `cancellation_initiator`, `cancellation_type`, `cancelled_after_ship`, `affect_cancellation_rating` |
| `financial_data` | `products[]` с `commission{amount,currency,percent}`, `payout`, `price`, `customer_price`, `old_price` |
| `is_express`, `is_click_and_collect`, `tracking_number`, `parent_posting_number` | особенности доставки |

⚠️ `analytics_data.city` заполняется только для rFBS и продавцов из СНГ, `region` — только для rFBS.
В `analytics_data.warehouse` у FBS — склад продавца, у FBO — `warehouse_name` склада Ozon.

### `POST /v3/posting/fbs/get` — одно FBS-отправление

```json
{"posting_number": "12345-0001-1", "with": {"analytics_data": true, "financial_data": true, "product_exemplars": true}}
```

Ответ — `result{…}` с тем же набором полей, что список, плюс `available_actions[]` (что можно
сделать), `addressee`, `customer`, `courier`, `container`, `barcodes`, `requirements`,
`tariffication`, `related_postings` (если `with.related_postings`). Для добора одного заказа это
дешевле, чем перечитывать список.

### `POST /v3/posting/fbo/list` — список FBO-отправлений

```json
{
  "filter": {"since": "2026-08-01T00:00:00Z", "to": "2026-09-01T00:00:00Z",
             "statuses": ["delivered", "cancelled"], "posting_numbers": [], "order_numbers": []},
  "limit": 100, "cursor": "", "sort_dir": "ASC",
  "with": {"analytics_data": true, "financial_data": true}
}
```

Отличия от FBS:

- **нет** `last_changed_status_date` — фильтруем только по `since`/`to` (дата создания);
- статусов всего пять: `awaiting_packaging`, `awaiting_deliver`, `delivering`, `delivered`, `cancelled`;
- период тоже **не больше года** (`PERIOD_IS_TOO_LONG`);
- в `analytics_data` вместо `warehouse` — `warehouse_name`, а `city`/`region` почти всегда пустые;
- в `with` нет `barcodes` — только `analytics_data`, `financial_data`, `legal_info`;
- пагинация та же: `cursor` + `has_next`.

Поэтому FBO синхронизируем «окнами»: раз в сутки полный проход за 31 день, между проходами —
последняя неделя.

### `POST /v2/posting/fbo/get` — одно FBO-отправление

**Важно:** в снимке 2026-10-18 существует только **`/v2/posting/fbo/get`**. Пути
`/v3/posting/fbo/get` в спецификации **нет** (если код стучится туда — получит `404`).
Тело: `{"posting_number": "…", "with": {"analytics_data": true, "financial_data": true}}`,
ответ — `result{…}`.

### Статусы и подстатусы

FBS (и rFBS), `status`:

| Статус | Значение |
|---|---|
| `awaiting_registration` | ожидает регистрации |
| `acceptance_in_progress` | идёт приёмка |
| `awaiting_approve` | ожидает подтверждения |
| `awaiting_packaging` | ожидает упаковки |
| `awaiting_deliver` | ожидает отгрузки |
| `awaiting_verification` | создано |
| `delivering` | доставляется |
| `driver_pickup` | у водителя |
| `delivered` | доставлено (= выкуп) |
| `cancelled` | отменено |
| `cancelled_from_split_pending` | отменено из-за разделения отправления |
| `arbitration` / `client_arbitration` | арбитраж / клиентский арбитраж |
| `not_accepted` | не принято на сортировочном центре |

Подстатусы FBS: `posting_created`, `posting_acceptance_in_progress`, `posting_registered`,
`posting_transferring_to_delivery`, `posting_awaiting_passport_data`, `posting_in_carriage`,
`posting_not_in_carriage`, `posting_split_pending`, `posting_canceled`, `posting_in_arbitration`,
`posting_in_client_arbitration`, `posting_delivered`, `posting_received`,
`posting_conditionally_delivered`, `posting_in_courier_service`, `posting_in_pickup_point`,
`posting_on_way_to_city`, `posting_on_way_to_pickup_point`, `posting_returned_to_warehouse`,
`posting_transferred_to_courier_service`, `posting_driver_pick_up`, `posting_not_in_sort_center`,
`ship_failed`.

FBO: статусы `awaiting_packaging`, `awaiting_deliver`, `delivering`, `delivered`, `cancelled`;
подстатусы — `posting_split_pending`/`posting_created`, `posting_packing`,
`posting_transferring_to_delivery`, `posting_on_way_to_city`, `posting_returned_to_warehouse`,
`posting_transferred_to_courier_service`, `posting_in_courier_service`,
`posting_on_way_to_pickup_point`, `posting_in_pickup_point`, `posting_delivered`,
`posting_received`, `posting_canceled`.

**Выкуп** — `status = delivered` (у FBS — ещё `posting_delivered`/`posting_received`). **Отмена** —
`status = cancelled` + `cancellation.cancellation_type` (`seller`, `client`/`customer`, `ozon`,
`system`, `delivery`). Возврат после вручения в статусах отправления не виден — его берём из
`/v1/returns/list` и таблицы `returns`.

### Схемы работы

| Схема | Что это | Как приходит |
|---|---|---|
| **FBO** | товар лежит на складе Ozon | `/v3/posting/fbo/list`, `delivery_schema = FBO` |
| **FBS** | склад продавца, доставка Ozon | `/v4/posting/fbs/list` |
| **rFBS** | доставка силами продавца/сторонней службы | `/v4/posting/fbs/list`, отличается `analytics_data` и тарифами |
| **FBP** | партнёрский фулфилмент | в отправлениях `delivery_schema = FBP` (см. также бета-раздел FBP) |
| **CROSSBORDER** | продажа из-за рубежа | `delivery_schema = Crossborder` |
| **SDS** | единый SKU для FBO и FBS | `delivery_schema = SDS` |

## Возвраты

### `POST /v1/returns/list` — возвраты FBO и FBS

```json
{
  "filter": {"logistic_return_date": {"time_from": "2026-08-01T00:00:00Z", "time_to": "2026-09-01T00:00:00Z"}},
  "limit": 500,
  "last_id": 0
}
```

- **В запросе можно использовать только один** из трёх периодов: `logistic_return_date`,
  `storage_tariffication_start_date`, `visual_status_change_moment` — иначе `400`.
  Нам нужен `logistic_return_date` (дата возврата покупателем).
- Другие фильтры: `order_id`, `posting_numbers[]` (**не больше 50**), `product_name`, `offer_id`,
  `visual_status_name`, `warehouse_id`, `barcode`, `return_schema` (`FBS`/`FBO`),
  `compensation_status_id` (`1` отправлена, `2` получена, `3` отменена, `4` декомпенсация).
- `limit` — **максимум 500**; `last_id` — идентификатор последнего возврата, **не** `offset`.
  (Код сервиса раньше передавал `offset` — спецификация его не знает, поэтому пагинацию надо
  делать по `last_id`.)

Ответ `returns[]`:

| Поле | Что это |
|---|---|
| `id` | ID возврата |
| `type` | `Cancellation` (отмена до вручения), `FullReturn` (полный отказ при вручении), `PartialReturn` (частичный отказ), `ClientReturn` (клиентский возврат после вручения), `Unknown` |
| `schema` | `FBS` или `FBO` |
| `posting_number`, `order_number`, `order_id` | отправление/заказ |
| `product` | `sku`, `offer_id`, `name`, `price{price,currency_code}`, `quantity` |
| `visual` | `status{id, sys_name, display_name}`, `change_moment` — «визуальный» статус возврата |
| `logistic` | `return_date` (покупатель вернул), `final_moment` (прибыл на фулфилмент/выдан), `technical_return_moment`, `cancelled_with_compensation_moment`, `barcode` |
| `storage` | `sum{price,currency_code}`, `tariffication_first_date`, `tariffication_start_date`, `days`, `utilization_sum{price,currency_code}`, `utilization_forecast_date` |
| `place` / `target_place` | `{id, name, address}` — где сейчас и куда едет |
| `compensation_status` | `status{id, sys_name, display_name}`, `change_moment` |
| `additional_info` | `is_opened`, `is_super_econom` |
| `courier_delivery` | `failed_attempts`, `total_attempts` |

Статусы возврата (фильтр `visual_status_name`): `DisputeOpened`, `OnSellerApproval`,
`ArrivedAtReturnPlace`, `OnSellerClarification`, `OnSellerClarificationAfterPartialCompensation`,
`OfferedPartialCompensation`, `ReturnMoneyApproved`, `PartialCompensationReturned`,
`CancelledDisputeNotOpen`, `Rejected`, `CrmRejected`, `Cancelled`, `Approved`, `ApprovedByOzon`,
`ReceivedBySeller`, `MovingToSeller`, `ReturningToSellerByCourier`, `Utilizing`, `Utilized`,
`MoneyReturned`, `PartialCompensationInProcess`, `DisputeYouOpened`, `CompensationRejected`,
`DisputeOpening`, `CompensationOffered`, `WaitingCompensation`, `SendingError`,
`CompensationRejectedBySla`, `CompensationRejectedBySeller`, `MovingToOzon`, `ReturnedToOzon`,
`MoneyReturnedBySystem`, `WaitingShipment`.

Типы возвратов по смыслу: **отмена до вручения** (`Cancellation`), **полный/частичный отказ при
вручении** (`FullReturn`/`PartialReturn`), **клиентский возврат после вручения** (`ClientReturn`),
**технический** (`Unknown`). Хранение возврата тарифицируется отдельно (`storage`), утилизация —
тоже (`utilization_sum`).

## Товары

### `POST /v3/product/list` — все товары кабинета

```json
{"filter": {"visibility": "ALL"}, "last_id": "", "limit": 1000}
```

- `filter`: `visibility` (`ALL`, `VISIBLE`, `INVISIBLE`, `EMPTY_STOCK`, `ARCHIVED` и др.),
  либо `offer_id[]` / `product_id[]` / `skus[]` (не больше 1000, только одна группа идентификаторов).
- Пагинация — `last_id` из ответа (`result.last_id`), `limit` ≤ 1000.
- `result.items[]`: `sku`, `offer_id`, `product_id` (не всегда), `name`; `result.total` **устаревает
  23.11.2026** — читаем `result.total_items`.

### `POST /v3/product/info/list` — подробности по идентификаторам

```json
{"sku": ["123456789"]}
```

Тело — **один** массив: `sku[]`, `offer_id[]` или `product_id[]`; суммарно **не больше 1000**.
Ответ `items[]`: `id` (= `product_id`), `sku`, `offer_id`, `name`, `images[]`, `primary_image`,
`color_image`, `barcodes[]`, `description_category_id`, `type_id`, `vat`, `volume_weight`,
`created_at`, `updated_at`, `is_archived`, `is_kgt`, `commissions[]` (старый формат:
`sale_schema`, `percent`, `value`, `delivery_amount`, `return_amount`),
`stocks{has_stock, stocks[]{sku, present, reserved, source}}`,
`price_indexes{color_index, ozon_index_data{minimal_price,…}, external_index_data{…}}`,
`statuses{status, status_name, moderate_status, validation_status, …}`.

### `POST /v4/product/info/attributes` — характеристики, габариты, вес

```json
{"filter": {"visibility": "ALL", "offer_id": ["АРТ-1"], "product_id": []},
 "last_id": "", "limit": 100, "sort_by": "sku", "sort_dir": "asc"}
```

- `filter.product_id` — до 1000 значений; `offer_id`, `sku`, `visibility` — тоже можно.
- Ответ: `result[]` с `id`, `sku`, `offer_id`, `name`, `attributes[]{id, complex_id, values[]}`,
  `complex_attributes[]`, `depth`/`width`/`height`/`weight` + `dimension_unit`/`weight_unit`,
  `barcode`/`barcodes[]`, `images[]{default, file_name, index}`, `pdf_list[]`, `model_info`,
  `description_category_id`, `type_id`; `last_id`, `total` (строкой).

Габариты нужны для объёма (л) и веса (кг) — по ним Ozon считает логистику, а мы проверяем
расчёт прибыли. Приходят в `mm`/`cm`/`in` — приводим по `dimension_unit`.

### Как сервис объединяет товары (страница «Товары и прибыль», с версии 2.17.0)

- Каждый размер/цвет на Ozon — отдельный товар (свой `offer_id` и SKU). Одну карточку связывает
  `model_info.model_id` (есть и в `/v3/product/info/list`, и в `/v4/product/info/attributes`).
  **В модели могут быть разные цвета** (у Lunara все 7 цветов костюма — одна модель), а один артикул может
  нести сразу всю размерную сетку («42, 44, 46, 48»).
- Решение владельца (09.12.2026): товар = **один цвет модели**, размеры — внутри; каждый цвет отдельно, как в WB.
  Ключ группы `oz_products.grp`: `m:<model_id>:<цвет>`; если у модели цвета нет ни у одного товара — `m:<model_id>`;
  если у товара цвета нет, а у соседей есть — `o:<offer_id>`; без артикула — `s:<sku>`.
- «Уценённый товар»: Ozon заводит отдельный SKU с тем же `offer_id` (в кабинете не виден, в отчётах есть,
  без цены, картинки и модели). Такие SKU приклеиваются к основному товару по `offer_id`.
- Размер и цвет берём из характеристик `/v4/product/info/attributes`: 4295 «Российский размер»,
  10096 «Цвет товара» (ID взяты по справочнику категорий; если в категории другой атрибут —
  в строке размера показывается артикул продавца).
- Себестоимость как в WB: общая на группу (`oz_group_costs`) + своя у размера (`oz_products.own_cost`,
  одна на `offer_id`). Действующая `oz_products.cost_price = COALESCE(own_cost, себестоимость группы)` —
  финансы читают её по SKU как раньше.
- Прибыль по SKU в финансах = к оплате − себестоимость − налог − НДС.

## Цены и тарифы

### `POST /v5/product/info/prices` — цены, комиссии и индексы цен

```json
{"filter": {"visibility": "ALL", "offer_id": [], "product_id": []},
 "cursor": "", "limit": 1000}
```

Ответ `items[]`:

| Поле | Что это |
|---|---|
| `sku`, `offer_id`, `product_id`, `volume_weight` | идентификаторы и объёмный вес |
| `price.price` | **предельная цена** без акций (выше Ozon цену покупателю не поднимет) |
| `price.old_price` | зачёркнутая цена (должна быть больше `price`) |
| `price.min_price` | нижний порог цены (для автоакций и стратегий), покупателям не виден |
| `price.marketing_seller_price` | предельная цена с учётом акций продавца |
| `price.net_price` | «себестоимость товара», которую продавец указал в кабинете (не ваша закупка!) |
| `price.retail_price` | цена поставщика по договору (пусто, если договора нет) |
| `price.vat` | ставка НДС товара |
| `price.currency_code` | валюта цен кабинета (`RUB`, `BYN`, `KZT`, `EUR`, `USD`, `CNY`) |
| `price.declared_price{amount,currency}` | объявленная стоимость (для страхования) |
| `acquiring` | **максимальная комиссия за эквайринг, %** |
| `commissions` | тарифы Ozon по этому SKU (см. ниже) |
| `price_indexes` | индекс цен (см. ниже) |
| `marketing_actions` | `actions[]{title,value,date_from,date_to}`, `ozon_actions_exist` |

`commissions` — **все поля** (суммы в валюте кабинета, проценты — числом):

- `sales_percent_fbo`, `sales_percent_fbs`, `sales_percent_rfbs`, `sales_percent_fbp` — процент
  комиссии за продажу по каждой схеме;
- `fbs_first_mile_min_amount`, `fbs_first_mile_max_amount` — обработка отправления FBS;
- `fbo_direct_flow_trans_min_amount`, `fbo_direct_flow_trans_max_amount` — магистраль FBO;
- `fbs_direct_flow_trans_min_amount`, `fbs_direct_flow_trans_max_amount` — магистраль FBS;
- `fbo_deliv_to_customer_amount` / `fbs_deliv_to_customer_amount` — последняя миля;
- `fbo_return_flow_amount` / `fbs_return_flow_amount` — возврат и отмена.

`price_indexes`:

- `color_index` — `SUPER` (супервыгодный), `GREEN` (выгодный), `YELLOW` (умеренный), `RED`
  (невыгодный), `WITHOUT_INDEX`;
- `ozon_index_data{min_price, min_price_currency, price_index_value}` — минимум у конкурентов на Ozon;
- `external_index_data{…}` — минимум на других площадках;
- `self_marketplaces_index_data{…}` — ваша цена на других площадках.

⚠️ В `/v3/product/info/list` те же индексы называются иначе (`minimal_price` вместо `min_price`,
`COLOR_INDEX_*` вместо `*`), а `total` — строкой. Не перепутайте.

### Как из этого считается юнит-экономика

`src/Services/UnitEcon.php` берёт тарифы из `v5/prices` (они уже учитывают категорию, схему и
габариты) и считает на **единицу товара**:

```
Прибыль = цена продавца
        − комиссия Ozon      (sales_percent_<схема> % от цены продавца)
        − эквайринг          (acquiring %)
        − логистика          (FBS: first_mile + direct_flow + last_mile;
                              FBO: direct_flow + last_mile; rFBS: 0 — везёт продавец)
        − налог и НДС        (ставки магазина: stores.tax_rate / vat_rate)
        − себестоимость      (вручную или CSV)
        − прочие расходы     (на единицу)
```

- Если тарифов по SKU ещё нет (например, товар новый) — берутся ставки из настроек
  (`UnitEcon::DEFAULTS`: комиссия 20 %, эквайринг 1,5 %, логистика 100 ₽, налог 6 %, НДС 0 %).
- Проценты Ozon применяются к **цене продавца**, а не к цене покупателя; скидка Ozon (СПП) и
  «зелёные цены» уменьшают `sale_amount` в начислениях, но не процент.
- Логистика — это **сумма** тарифов (обработка + магистраль + последняя миля), потому что Ozon
  списывает их отдельными начислениями; в предварительном расчёте складываем, в фактическом —
  берём из `accrual/by-day` (`delivery.total_accrued` и `services[]`).
- «Цена под маржу» (таблица «цены под маржу»): решаем уравнение относительно цены —
  `цена = (себестоимость + логистика + прочие) / (1 − комиссия% − эквайринг% − налог% − НДС% − целевая_маржа%)`.
- Для сравнения схем подставляем `sales_percent_fbo` / `sales_percent_fbs` / `sales_percent_rfbs`
  и разные логистические наборы.

## Остатки

### `POST /v4/product/info/stocks` — остатки по схемам

```json
{"filter": {"visibility": "ALL", "offer_id": [], "product_id": []},
 "cursor": "", "limit": 1000}
```

Ответ `items[]`: `sku`, `offer_id`, `product_id`, `stocks[]`:

- `type` — `fbo`, `fbs`, `rfbs`, `fbp`;
- `present` — сколько сейчас на складе;
- `reserved` — зарезервировано покупателями;
- `shipment_type` — `SHIPMENT_TYPE_GENERAL` / `BOX` / `PALLET`;
- `sku`.

Плюс `cursor`, `total` (устаревает 23.11.2026) и `total_items`. Свободный остаток =
`present − reserved`. Здесь остатки по схемам; отдельная аналитика остатков FBO —
`POST /v1/analytics/stocks`.

## Финансы

Все денежные поля в финансовых методах — **строки** (`"amount": "-1234.56"`), расходы —
**отрицательные** числа. Парсим аккуратно (`is_numeric` + замена запятой на точку), иначе
`-1 234,56` превратится в `-1`.

### `POST /v1/finance/accrual/types` — справочник начислений

Ответ: `accrual_types[]{id, name, description}` (например, `id: 63, name: "Последняя миля"`).
Кэшируем в `fin_accrual_types`; по `name` правила из `config/ozon_accruals.php` раскладывают
начисления по статьям (комиссия, логистика, последняя миля, эквайринг, реклама, услуги FBO,
утилизация, компенсации, звёзды, баллы, прочее).

### `POST /v1/finance/accrual/by-day` — начисления за день (бета)

```json
{"date": "2026-08-31", "last_id": ""}
```

- `date` — **от 2022-01-01**, только прошедшие дни (сегодняшний ещё не закрыт).
- Если передали `last_id`, `date` должен быть тем же, что в предыдущем запросе, иначе `400`.
- `last_id` живёт **15 минут** — длинные проходы надо успевать или начинать день заново.
- Постранично: `last_id` из ответа, пока не станет пустым.

Ответ `accruals[]` (одно начисление = одна услуга/реализация):

| Поле | Что это |
|---|---|
| `accrual_id` | ID начисления |
| `date` | дата начисления (`YYYY-MM-DD`) |
| `accrued_category` | `UNSPECIFIED`, `POSTING` (по отправлению), `ITEM` (по товару), `NON_ITEM` (по продавцу без товара), `CONTAINER_FEES` (по контейнеру) |
| `unit_number` | номер отправления или идентификатор услуги (например, номер рекламного договора) |
| `posting` | `posting_number`, `delivery_schema`, `delivery_speed`, `products[]` |
| `posting.products[].sku` | SKU |
| `posting.products[].commission` | `sale_amount`, `sale_price`, `seller_price`, `commission`, `sale_commission`, `bonus`, `coinvestment`, `commission_ratio` |
| `posting.products[].delivery` | `total_accrued{amount,currency}`, `services[]{accrued{amount,currency}, type_id}` |
| `item_fees.fees[]` | `{sku, fees[]{accrued{amount,currency}, type_id}}` — начисления по товару |
| `non_item_fee` | `{accrued{amount,currency}, type_id}` — без привязки к товару |
| `container_fees.fees[]` | `{accrued{amount,currency}, type_id}` |
| `total_amount{amount,currency}` | итог начисления |
| `last_id` (в ответе) | курсор следующей страницы |

`commission` — **итоговая** комиссия с учётом скидок и наценки; `sale_commission` — комиссия по
прайс-листу; `bonus` — баллы за скидки; `coinvestment` — выплаты по программе партнёров;
`sale_price` — цена покупателя; `seller_price` — цена за единицу; `sale_amount` — реализовано на
сумму (может быть отрицательным при возврате). `commission_ratio` — доля комиссии по категории
(**строкой**).

**С 1 декабря 2026 Ozon отменил баллы за скидки и поменял смысл полей начисления «Реализация»**
(проверено на магазине Lunara):

| Поле | До 01.12.2026 | С 01.12.2026 |
|---|---|---|
| `sale_amount` | цена продавца | часть, оплаченная покупателем |
| `bonus` | баллы за скидки (уже внутри `sale_amount`) | доплата Ozon продавцу |
| `commission` | вознаграждение Ozon | небольшой сбор (≈ −8 ₽); вознаграждение уже вычтено из `sale_amount + bonus` |

Пример (цена 4 200): `2526,47 + 603,12` и `1556,67 + 1572,92` — оба раза 3 129,59 к получению до сбора.
`OzonFinance` приводит обе схемы к одной: выручка = `seller_price × qty` (с декабря), комиссия =
`sale_amount + bonus + commission − выручка`, к оплате = `sale_amount + bonus + commission + услуги`.
`coinvestment` (программы партнёров) уже входит в `sale_amount` — к выплате отдельно не добавляется
(сверено с выгрузкой начислений Ozon Lunara за 11–30.10.2026 до копейки: «Сумма итого» 1 072 525,87).
Налоговая база (как «Налоговая база» в таблице): до декабря `sale_amount − bonus − coinvestment`
(= «Продажи: Выручка» в выгрузке Ozon), с декабря `sale_amount − coinvestment`.
Возврат — строка «Реализация» с отрицательной суммой: количество в ней вычитается из продаж.
У возврата в новой схеме `seller_price` приходит **со знаком минус** — выручку считаем по модулю цены
(иначе продажа+возврат в декабре оставляли «лишнюю» выручку = вознаграждению Ozon).
Утилизация: одна строка начисления «Утилизация товара» (`Disposal`) = одна единица; её себестоимость
добавляется к расходам (как в таблице владельца). Ozon дописывает начисления задним числом
(например, «Доставка отправления до СЦ партнёрами»), поэтому синхронизация перечитывает последние 7 дней.
Сверка 2.16.2 с выгрузками «Отчет по начислениям» Lunara: сентябрь −10 181,94; октябрь 1 220 229,02;
ноябрь 1 743 757,20 — совпадает до копейки; 01–07.12 — 390 374,52 (у нас было на 34,05 меньше услуг, догрузится).

В базе это раскладывается на строки `fin_accruals` (`kind`: `sale`, `delivery`, `fee`, `non_item`,
`container`) с ключом `accr_key = md5(accrual_id|kind|sku|type_id|date)` — повторный проход
идемпотентен.

### `POST /v2/finance/realization` — отчёт о реализации за месяц

```json
{"year": 2026, "month": 8}
```

Ответ `result{header, rows[]}`:

- `header` — титульный лист: `number`, `doc_date`, `start_date`/`stop_date`, `currency_sys_name`,
  `contract_number`/`contract_date`, `payer_*`, `receiver_*` (ИНН/КПП/название).
- `rows[]` — строки по отправлениям:
  - `rowNumber`, `item{sku, offer_id, name, barcode}`;
  - `seller_price_per_instance` — цена продавца с учётом скидки;
  - `commission_ratio` — доля комиссии;
  - `delivery_commission{amount, quantity, commission, total, bonus, stars, standard_fee, bank_coinvestment, pick_up_point_coinvestment}`;
  - `return_commission{… те же поля …}`.

Ограничения: отчёт **не раньше августа 2023**, появляется **не позднее 5-го числа** следующего
месяца, **отмены и невыкупы в него не входят**, для договора с ТОО «ОЗОН Маркетплейс Казахстан»
метод недоступен. Строки отчёта — «как в кабинете» (Финансы → Документы → Отчёты о реализации).

### `POST /v1/finance/realization/posting` — позаказный отчёт

`{"year": 2026, "month": 8}` → `header{…}`, `rows[]{row_number, item{sku,…},
seller_price_per_instance, commission_ratio, delivery_commission{…}, return_commission{…},
order{posting_number, created_date}, legal_entity_document{number, sale_date}}`.
**Доступен только за август 2023 и раньше** — для текущих периодов используем
`/v2/finance/realization`.

### `POST /v3/finance/transaction/list` — транзакции (резерв)

```json
{
  "filter": {"date": {"from": "2026-08-01T00:00:00Z", "to": "2026-09-01T00:00:00Z"},
             "transaction_type": "all", "operation_type": [], "posting_number": ""},
  "page": 1, "page_size": 1000
}
```

- Максимальный период одного запроса — **1 месяц**; `page_size` — до 1000.
- `operation_type[]` — коды вроде `ClientReturnAgentOperation` (возврат/отмена/невыкуп),
  `MarketplaceMarketingActionCostOperation` (продвижение), `OperationAgentDeliveredToCustomer`
  (продажа) и десятки других.
- Ответ `result{operations[], page_count, row_count}`; операция: `operation_id`, `operation_date`,
  `operation_type` (код), `operation_type_name` (человеческое название), `type` (`orders`,
  `returns`, `services`, `compensation`, `transferDelivery`, `other`), `amount`,
  `accruals_for_sale`, `sale_commission`, `delivery_charge`, `return_delivery_charge`,
  `items[]{sku, name}`, `services[]{name, price}`, `posting{posting_number, order_date,
  delivery_schema, warehouse_id}`.
- **Метод устаревает 8 сентября 2026** и, по описанию Ozon, данные могут не совпадать с кабинетом —
  только резерв, если бета-начисления недоступны.

### `POST /v1/finance/cash-flow-statement/list` — доходы и расходы

```json
{"date": {"from": "2026-08-01", "to": "2026-08-15"}, "page": 1, "page_size": 100, "with_details": true}
```

Только половины месяца: **с 01 по 15** и **с 16 по 31**, произвольные дни не принимаются.
Ответ `result`:

- `cash_flows[]{period{id, begin, end}, orders_amount, returns_amount, commission_amount,
  services_amount, item_delivery_and_return_amount, currency_code}`;
- `details{begin_balance_amount, delivery{total, amount, delivery_services{total, items}},
  return{total, amount, return_services{total, items}}, rfbs{total, transfer_delivery,
  transfer_delivery_return}, invoice_transfer, loan, payments{payment, currency_code}, period}`;
- `page_count`.

`details.invoice_transfer` — сумма к выплате за период; хороший контрольный итог для сверки с
кабинетом (Баланс → Доходы и расходы).

### Взаиморасчёты, выкуп, компенсации

| Метод | Тело | Что отдаёт |
|---|---|---|
| `POST /v1/finance/mutual-settlement` | `{date: "2026-08", language: "RU"}` | `result.code` → `/v1/report/info` (ссылка на отчёт, живёт 3 дня) |
| `POST /v1/finance/products/buyout` | `{date_from, date_to}` (≤ 31 дня) | `products[]` — выкупленные Ozon товары |
| `POST /v1/finance/compensation` | `{date: "2026-08", language: "RU"}` | `result.code` → `/v1/report/info` |
| `POST /v1/finance/decompensation` | `{date: "2026-08", language: "RU"}` | `result.code` → `/v1/report/info` |

Все они соответствуют разделам кабинета «Финансы → Документы» и возвращают **код отчёта**, а не
данные: файл забирается через `/v1/report/info`.

### `POST /v1/report/list` и `POST /v1/report/info` — готовые отчёты (XLSX)

`/v1/report/list`: `{"page": 1, "page_size": 100, "report_type": "ALL"}`.
`report_type`: `ALL`, `SELLER_PRODUCTS`, `SELLER_STOCK`, `SELLER_RETURNS`, `SELLER_POSTINGS`,
`SELLER_DISCOUNTED`, `MUTUAL_SETTLEMENT`, `DOCUMENT_B2B_SALES`, `COMPENSATION_REPORT`,
`DECOMPENSATION_REPORT`, `MARKED_PRODUCTS_SALES`, `SELLER_PLACEMENT_BY_PRODUCTS`,
`SELLER_PLACEMENT_BY_SUPPLIES` и др.

Ответ `result{reports[]{code, status, error, expires_at, file, report_type, params, created_at,
additional_data[]{key,value}}, total}`, `page_size` ≤ 1000.

`/v1/report/info`: `{"code": "REPORT_seller_products_…"}` → `result{code, status, error, file,
expires_at, report_type, params, created_at}`.

- `status`: `waiting`, `processing`, `success`, `failed` — опрашиваем, пока не `success`.
- `file` — прямая ссылка на **XLSX**; для `SELLER_RETURNS` ссылка живёт **5 минут** после запроса,
  остальные — до `expires_at`.
- Отчёт «о реализации» за прошлые периоды, «о стоимости размещения», «о компенсациях» удобно
  забирать именно так: `file` скачиваем и разбираем XLSX.

## Premium и бета

**Premium-методы** (подписка Premium Plus/Pro обязательна, иначе `403`):

- `POST /v1/analytics/data` — «Продажи моих товаров» (см. ниже);
- `POST /v1/analytics/product-queries`, `/v1/analytics/product-queries/details` — запросы по товарам;
- `POST /v1/finance/realization/by-day` — реализация по дням (удобно для сверки, но только Premium);
- `POST /v1/product/prices/details` — подробные цены;
- `POST /v1/search-queries/text`, `/v1/search-queries/top` — поисковые запросы;
- чаты с покупателями (`/v1/chat/send/message`, `/v1/chat/start`, `/v2/chat/read`).

`/v1/analytics/data` — самый полезный и самый ограниченный:

- **1 запрос в минуту**, без Premium Plus/Pro — **50 запросов в сутки** и данные только за
  **последние 3 месяца**;
- `dimension[]` (`sku`, `day`, `week`, `month`, `category1`, `brand`…), `metrics[]` (**до 14**,
  иначе `InvalidArgument`), `date_from`/`date_to`, `filters[]`, `sort[]`, `limit` ≤ 1000, `offset`;
- ответ `result{data[], totals[]}`, `timestamp`.

**Бета-методы** (могут меняться без предупреждения): FBP-поставки, акции продавца, грузоместа,
`/v1/finance/accrual/by-day` и `/v1/finance/accrual/types` (описаны как бета на dev.ozon.ru).
В бете живут и «Отчёты по начислениям» — именно они дают финансы по SKU и по дням.

## Performance API (реклама)

Отдельный хост, отдельные ключи, отдельная авторизация — не путать с Seller API.

### Токен: OAuth2 client_credentials

Ключи: `seller.ozon.ru → Настройки → API-ключи → вкладка Performance API`: создаётся сервисный
аккаунт, у него `client_id` (вида `XYZ@advertising.performance.ozon.ru`) и `client_secret`.

```http
POST https://api-performance.ozon.ru/api/client/token
Content-Type: application/json

{"client_id": "XYZ@advertising.performance.ozon.ru", "client_secret": "…", "grant_type": "client_credentials"}
```

```json
{"access_token": "eyJhbGciOi…", "expires_in": 1800, "token_type": "Bearer"}
```

Токен живёт `expires_in` секунд (обычно **1800**, т. е. 30 минут). Дальше —
`Authorization: Bearer <access_token>` на каждый запрос. В сервисе токен кэшируется в
`stores.perf_token` / `perf_token_exp` и обновляется за минуту до истечения (`src/Services/Ads.php`).

### `GET /api/client/campaign` — кампании

Ответ `list[]`: `id`, `title`, `paymentType` (`CPC` — за клики, `CPM` — за показы, `CPO` — за
заказы), `state` (`CAMPAIGN_STATE_RUNNING`/`PLANNED`/`STOPPED`…), `advObjectType` (`SKU`,
`BANNER`, `SEARCH_PROMO`, `VIDEO_BANNER`), `fromDate`/`toDate`, `budget`/`dailyBudget` (в
**миллионных долях рубля**), `placement`, `productAutopilotStrategy`, `autopilot`, `createdAt`,
`updatedAt`, `productCampaignMode`.

### `POST /api/client/statistics/products/sku` — статистика по товарам «Оплата за клик»

```json
{"campaignIds": ["123456"], "dateFrom": "2026-08-01", "dateTo": "2026-08-31"}
```

Ответ `rows[]` — по строке на SKU+день+кампанию:

| Поле | Что это |
|---|---|
| `sku`, `campaignId`, `date` | ключ строки |
| `views` | показы |
| `clicks` | клики |
| `ctr` | CTR (клики/показы) |
| `expense` | **расход, ₽** |
| `price` | цена товара в рублях |
| `orders`, `sales` | заказы и их стоимость (фактические) |
| `modelOrders`, `modelSales` | заказы и стоимость **модели** (прогноз Ozon) |
| `toCart` | добавления в корзину |
| `avgCpc` | средняя стоимость клика |
| `drr` | ДРР (доля рекламных расходов) |
| `dateAdded` | дата добавления кампании |

`dateFrom` — не раньше предыдущего дня; лимиты выгрузок — в разделе «Ограничения».
Метод **не расходует лимиты** Performance API (по описанию Ozon).

### Как считается «Реклама на SKU»

- Берём `expense` по каждому `sku` за день/кампанию и складываем в `fin_ads` (расходы на рекламу
  по SKU). Это прямая сумма списаний, а не оценка.
- Дополнительно храним `clicks`, `views`, `orders`, `sales`, `modelSales`, `drr` — для отчёта
  «реклама на SKU» и для сверки с начислениями Ozon.
- В юнит-экономике строка «Реклама» вычитается из прибыли **один раз**: если реклама загружена из
  Performance API, удержание «Продвижение» из начислений повторно не вычитаем (в начислениях оно
  тоже есть — ищем по правилу `ads` в `config/ozon_accruals.php` и сравниваем по периоду).
- `GET /api/client/statistics/daily` (и `/json`) — дневная статистика: по умолчанию за 7 дней;
  без суффикса `/json` ответ приходит **CSV**.
- Остальные выгрузки статистики асинхронные: `POST /api/client/statistics` → `UUID` →
  `GET /api/client/statistics/{UUID}` → `GET /api/client/statistics/report?UUID=…`.

## Ограничения

- **50 запросов/сек** на Client-Id по умолчанию; у отдельных методов лимит жёстче и написан в
  описании. Читаем `Ratelimit-Remaining`, при `429` ждём `Retry-After` (не меньше 60 секунд).
- `/v1/analytics/data`: **1 запрос/мин**, без Premium — **50 запросов/сутки** и три месяца истории.
- Окна данных:

| Данные | Окно / ограничение |
|---|---|
| Отправления FBS/FBO | период запроса **не больше года** (`PERIOD_IS_TOO_LONG`) |
| Возвраты | практически — последние 90 дней; период в фильтре один |
| Начисления (`accrual/by-day`) | с **2022-01-01**, только прошедшие дни; `last_id` — 15 минут |
| Реализация (`v2/finance/realization`) | не раньше **августа 2023**; не для договора с ТОО «Озон Маркетплейс Казахстан» |
| Позаказная реализация | только **август 2023 и раньше** |
| Транзакции | не больше **1 месяца** за запрос |
| Cash-flow | только половины месяца (01–15, 16–31) |
| Выкуп товаров | период ≤ **31 дня** |
| Performance API | 100 000 запросов/сутки; выгрузка ≤ 62 дней, ≤ 10 кампаний, 1 одновременная |

## Какие методы использует сервис и с какой частотой

Расписание задаётся в `SyncService::run()` через колонки `stores.*_next_at`; базовый интервал
заказов — `plan.sync_minutes` (по умолчанию 5 минут). Один проход cron — 50 секунд, страницы
отправлений — по 100 штук с паузой 120 мс.

| Источник | Метод | Что даёт | Частота |
|---|---|---|---|
| FBS-отправления | `POST /v4/posting/fbs/list` | заказы, статусы, товары, склады, сроки | **5 мин** |
| FBO-отправления | `POST /v3/posting/fbo/list` | то же для склада Ozon | **5 мин** |
| Возвраты | `POST /v1/returns/list` | возвраты и невыкупы | **30 мин** |
| Товары | `POST /v3/product/list` + `/v3/product/info/list` | SKU, артикул, название, фото, категория | **6 часов** |
| Цены и тарифы | `POST /v5/product/info/prices` | цены, комиссии, эквайринг, индексы цен | **6 часов** |
| Остатки | `POST /v4/product/info/stocks` | FBO/FBS/rFBS остатки | **1 час** |
| Начисления | `POST /v1/finance/accrual/by-day` + `/types` | расходы и компенсации по дням и SKU | **6 часов** (по 3 дня за проход) |
| Реализация | `POST /v2/finance/realization` | официальный отчёт за месяц | **6 часов** (текущий и прошлый месяц) |
| Реклама | Performance API `statistics/products/sku` | расходы и заказы по SKU | **6 часов** (если подключены ключи) |

При ошибке пауза растёт: лимит — `Retry-After` (минимум 61 с), 401/403 — час (и раздел
отключается с подсказкой), 5xx — 2 минуты, прочее — 5 минут; для финансовых источников —
6 часов. Курсоры сохраняются, поэтому следующий проход продолжает с места остановки.

## Что ещё пригодится (идеи развития)

- `POST /v1/finance/accrual/postings` — начисления в разрезе отправлений (замена транзакций).
- `POST /v1/analytics/stocks` — аналитика остатков FBO (в отличие от `v4/product/info/stocks`).
- `POST /v1/product/prices/details` — подробные цены (Premium).
- `POST /v1/posting/fbs/cancel-reason/list`, `/v1/posting/fbo/cancel-reason/list` — справочник
  причин отмены (чтобы показывать «человеческую» причину, а не код).
- `POST /v3/posting/fbs/package-label/create` и `/v2/posting/fbs/package-label/get` — этикетки
  (старые `/v1` и `/v2` отключаются 02.11.2026).
- `POST /v4/posting/fbs/unfulfilled/list` — необработанные отправления (для «соберите сейчас»).
- `POST /v1/actions/products/update` — акции Ozon (с 13.10.2026 старые методы заменены).
- Пуш-уведомления (`Notification`) — вместо частого опроса отправлений.

## Подводные камни (чек-лист)

1. **Пустое тело — это `{}`**, не пустая строка: `Content-Type: application/json` обязателен.
2. `limit` у отправлений — 100 (в примерах Ozon); при `has_next: true` идём по `cursor`, а не по `offset`.
3. `last_changed_status_date` есть **только у FBS**; для FBO — окна по `since`/`to`.
4. `/v3/posting/fbo/get` **не существует** — только `/v2/posting/fbo/get`.
5. Возвраты: **один** период в фильтре, пагинация `last_id` (≤ 15 минут жизни), `limit` ≤ 500.
6. `commission_ratio` в начислениях — **строка**, суммы — `{amount, currency}` строками;
   расходы отрицательные.
7. `net_price` — это себестоимость из кабинета продавца, не ваша закупка.
8. Индексы цен в `v5/prices` и `v3/product/info/list` называются по-разному.
9. `total` в товарных методах умрёт 23.11.2026 — используем `total_items`.
10. Транзакции устаревают 08.09.2026 — основной источник финансов это `accrual/by-day`.
11. `403` — это не только ключ: это ещё и отсутствие Premium у Premium-метода.
12. Ключ Seller API живёт **3 месяца**; `expires_at` отдаёт `/v1/roles`.
13. Год — максимум периода для списков отправлений; иначе `PERIOD_IS_TOO_LONG`.
14. Песочницы нет: любой POST меняет живой кабинет.
