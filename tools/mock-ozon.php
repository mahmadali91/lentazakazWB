<?php
/**
 * Мок Ozon Seller API и Ozon Performance API для локальной разработки и автотестов.
 *
 * Запуск:      php -S 127.0.0.1:8090 tools/mock-ozon.php
 * Подключение: в config/config.php (или config/config.local.php) указать адреса мока:
 *                'ozon' => ['hosts' => [
 *                    'seller'      => 'http://127.0.0.1:8090',
 *                    'performance' => 'http://127.0.0.1:8090',
 *                ]],
 *
 * Seller API: заголовки Client-Id (только цифры) и Api-Key (не короче 20 символов) — любая такая пара
 * считается валидной; иначе 401 {"code":16,"message":"UNAUTHENTICATED","details":[]}.
 * Performance API: POST /api/client/token с любыми непустыми client_id/client_secret отдаёт
 * access_token "mock-perf-token" (expires_in 1800); остальные /api/client/* требуют Bearer с ним.
 *
 * Данные детерминированные: генерируются в памяти процесса по текущей дате (time()) и не меняются
 * между запросами в течение суток — тесты воспроизводимы, ничего чистить не нужно.
 *
 * Примеры:
 *   curl -s http://127.0.0.1:8090/__health
 *   curl -s -X POST http://127.0.0.1:8090/v4/posting/fbs/list \
 *        -H 'Client-Id: 12345' -H 'Api-Key: mock-api-key-0123456789abcdef' \
 *        -H 'Content-Type: application/json' -d '{"filter":{},"limit":3}'
 *   curl -s -X POST http://127.0.0.1:8090/api/client/token \
 *        -H 'Content-Type: application/json' -d '{"client_id":"demo","client_secret":"demo"}'
 */
declare(strict_types=1);

// Все даты мока — в UTC, как в настоящем Ozon API (RFC3339 с суффиксом Z).
date_default_timezone_set('UTC');

// ============================== инфраструктура ==============================

/** Отдаёт JSON и завершает запрос. */
function mz_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Ошибка в формате Ozon: {"code":N,"message":"...","details":[]}. */
function mz_fail(int $status, string $message, int $code = 0): never
{
    mz_out(['code' => $code, 'message' => $message, 'details' => []], $status);
}

function mz_unauthorized(): never
{
    mz_fail(401, 'UNAUTHENTICATED', 16);
}

function mz_not_found(): never
{
    mz_fail(404, 'NOT_FOUND', 5);
}

/** Проверка метода запроса: иначе 405. */
function mz_method(string $method, array $allowed): void
{
    if (!in_array($method, $allowed, true)) {
        mz_fail(405, 'METHOD_NOT_ALLOWED', 3);
    }
}

/** Заголовки запроса: getallheaders() с запасным разбором $_SERVER. */
function mz_headers(): array
{
    static $headers = null;
    if ($headers !== null) {
        return $headers;
    }
    $headers = [];
    if (function_exists('getallheaders')) {
        $raw = getallheaders();
        if (is_array($raw)) {
            foreach ($raw as $name => $value) {
                $headers[strtolower((string) $name)] = (string) $value;
            }
        }
    }
    foreach ($_SERVER as $key => $value) {
        $key = (string) $key;
        if (str_starts_with($key, 'HTTP_')) {
            $name = strtolower(str_replace('_', '-', substr($key, 5)));
            if (!isset($headers[$name])) {
                $headers[$name] = (string) $value;
            }
        }
    }
    if (!isset($headers['authorization'])) {
        $fallback = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if ((string) $fallback !== '') {
            $headers['authorization'] = (string) $fallback;
        }
    }
    return $headers;
}

/** Значение заголовка без учёта регистра имени. */
function mz_header(string $name): string
{
    return (string) (mz_headers()[strtolower($name)] ?? '');
}

/** JSON-тело запроса (пустое тело трактуется как {}). */
function mz_json_input(): array
{
    static $data = null;
    if ($data !== null) {
        return $data;
    }
    $decoded = json_decode((string) file_get_contents('php://input'), true);
    $data = is_array($decoded) ? $decoded : [];
    return $data;
}

/** Seller API: Client-Id из цифр и Api-Key длиной от 20 символов. */
function mz_require_seller(): void
{
    $clientId = trim(mz_header('client-id'));
    $apiKey = trim(mz_header('api-key'));
    if (!preg_match('/^\d+$/', $clientId) || strlen($apiKey) < 20) {
        mz_unauthorized();
    }
}

// ============================ мелкие помощники ==============================

/** Сумма строкой с двумя знаками: "1234.56", "-60.00". */
function mz_money(float $value): string
{
    return number_format(round($value, 2), 2, '.', '');
}

/** Время в ISO 8601 (UTC, как в Ozon). */
function mz_iso(int $timestamp): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
}

/** Разбор даты из запроса (null — если дата не задана или пустая). */
function mz_ts(mixed $value): ?int
{
    if (!is_string($value) || trim($value) === '' || str_starts_with($value, '0001-01-01')) {
        return null;
    }
    $timestamp = strtotime($value);
    return $timestamp === false ? null : $timestamp;
}

/** Целое число страницы: значение из запроса в границах [min, max]. */
function mz_limit(mixed $value, int $default, int $min, int $max): int
{
    $limit = is_numeric($value) ? (int) $value : $default;
    return max($min, min($max, $limit));
}

/** Стабильный хеш строки — основа детерминированной генерации. */
function mz_hash(string $value): int
{
    $hash = 7;
    $length = strlen($value);
    for ($i = 0; $i < $length; $i++) {
        $hash = ($hash * 31 + ord($value[$i])) & 0x7FFFFFFF;
    }
    return $hash;
}

/** Равномерные позиции take штук из диапазона 0..total-1. */
function mz_spread(int $take, int $total): array
{
    if ($take <= 0 || $total <= 0) {
        return [];
    }
    $take = min($take, $total);
    $out = [];
    for ($k = 1; $k <= $take; $k++) {
        $position = (int) floor($total * $k / ($take + 1));
        if ($position >= $total) {
            $position = $total - 1;
        }
        while (in_array($position, $out, true)) {
            $position = ($position + 1) % $total;
        }
        $out[] = $position;
    }
    sort($out);
    return $out;
}

/** Список идентификаторов из массива (или одиночного значения). */
function mz_id_list(mixed $value): array
{
    $out = [];
    if (is_array($value)) {
        foreach ($value as $item) {
            if (is_scalar($item) && (string) $item !== '') {
                $out[] = (string) $item;
            }
        }
        return $out;
    }
    if (is_scalar($value) && (string) $value !== '') {
        $out[] = (string) $value;
    }
    return $out;
}

/** Детерминированный генератор: одинаковый seed — одинаковая последовательность. */
final class MzRng
{
    private int $state;

    public function __construct(int $seed)
    {
        $this->state = ($seed & 0x7FFFFFFF) ?: 12345;
    }

    public function next(): int
    {
        $this->state = (1103515245 * $this->state + 12345) & 0x7FFFFFFF;
        return $this->state;
    }

    /** Целое в диапазоне [min, max]. */
    public function between(int $min, int $max): int
    {
        if ($max <= $min) {
            return $min;
        }
        return $min + $this->next() % ($max - $min + 1);
    }

    /** Денежная сумма в диапазоне [min, max] с копейками. */
    public function money(float $min, float $max): float
    {
        $steps = max(1, (int) round(($max - $min) * 100));
        return round($min + $this->between(0, $steps) / 100, 2);
    }

    /** Перемешивание списка (Fisher–Yates) — детерминированное. */
    public function shuffle(array $items): array
    {
        $items = array_values($items);
        for ($i = count($items) - 1; $i > 0; $i--) {
            $j = $this->next() % ($i + 1);
            $tmp = $items[$i];
            $items[$i] = $items[$j];
            $items[$j] = $tmp;
        }
        return $items;
    }
}

// =============================== товары ====================================

/**
 * 12 SKU каталога «Магниты»: цены 300–2500 ₽, комиссии FBO 15–22 %, FBS 17–24 %,
 * эквайринг 1.5 %, последняя миля 50–90 ₽, магистраль 40–120 ₽, обработка FBS 30–60 ₽.
 * Себестоимость не задаётся — её вводит пользователь в кабинете сервиса.
 */
function mz_products(): array
{
    static $list = null;
    if ($list !== null) {
        return $list;
    }

    $names = [
        'Магнит неодимовый 10x2 мм',
        'Магнит неодимовый 15x3 мм',
        'Магнит неодимовый 20x5 мм',
        'Магнит неодимовый 25x5 мм',
        'Магнит неодимовый 30x5 мм',
        'Магнит неодимовый 40x5 мм',
        'Магнит неодимовый 8x3 мм',
        'Магнит неодимовый 12x3 мм',
        'Магнит неодимовый 6x2 мм',
        'Магнит неодимовый 20x10 мм',
        'Магнит неодимовый 50x10 мм',
        'Магнит-кольцо неодимовый 20x10 мм',
    ];
    $prices = [349.0, 499.0, 599.0, 749.0, 899.0, 1090.0, 1290.0, 1490.0, 1690.0, 1890.0, 2190.0, 2490.0];

    $list = [];
    foreach ($names as $i => $name) {
        $price = $prices[$i];
        $sku = 100000001 + $i;
        // Локальные демо-картинки из репозитория, чтобы скриншоты и тесты не зависели от внешнего CDN
        $image = '/assets/img/demo/magnet-' . (($i % 6) + 1) . '.svg';
        $list[] = [
            'index' => $i,
            'sku' => $sku,
            'product_id' => 900000001 + $i,
            'offer_id' => 'OZ-' . str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
            'name' => $name,
            'brand' => 'МагнитПро',
            'category_id' => 17000000,
            'barcode' => '2000' . str_pad((string) $sku, 9, '0', STR_PAD_LEFT),
            'price' => $price,
            'old_price' => round($price * 1.3 / 10) * 10,
            'min_price' => round($price * 0.92, 2),
            'marketing_seller_price' => round($price * 0.97, 2),
            'commission_fbo' => 15.0 + ($i % 8),
            'commission_fbs' => 17.0 + ($i % 8),
            'commission_rfbs' => 21.0 + ($i % 5),
            'commission_fbp' => 16.0 + ($i % 6),
            'acquiring' => 1.5,
            'last_mile_fbo' => (float) (50 + ($i * 7) % 41),
            'last_mile_fbs' => (float) (55 + ($i * 9) % 36),
            'direct_flow_fbo' => (float) (40 + ($i * 11) % 81),
            'direct_flow_fbs' => (float) (45 + ($i * 13) % 76),
            'first_mile_fbs' => (float) (30 + ($i * 5) % 31),
            'return_flow_fbo' => (float) (70 + ($i * 3) % 61),
            'return_flow_fbs' => (float) (80 + ($i * 7) % 51),
            'stock_fbo' => 100,
            'stock_fbs' => 20,
            'image' => $image,
        ];
    }
    return $list;
}

/** Товар каталога по SKU. */
function mz_product_by_sku(int $sku): ?array
{
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (mz_products() as $product) {
            $map[(int) $product['sku']] = $product;
        }
    }
    return $map[$sku] ?? null;
}

// ============================ отправления ==================================

/**
 * Отправления за последние 35 дней: 80 FBS и 40 FBO.
 * Большинство доставлено, 6 отменено, 3 возвращено, последние 3 дня — ожидают упаковки/отгрузки.
 * Сортировка — по created_at по возрастанию (как Ozon при sort_dir=ASC).
 */
function mz_postings(): array
{
    static $all = null;
    if ($all !== null) {
        return $all;
    }

    $now = time();
    $today = (int) strtotime('today');
    $days = 35;

    $all = array_merge(
        mz_make_postings('FBS', 80, 10001, $today, $days, $now),
        mz_make_postings('FBO', 40, 20001, $today, $days, $now)
    );

    usort($all, static function (array $a, array $b): int {
        return $a['_ts'] <=> $b['_ts'] ?: strcmp((string) $a['posting_number'], (string) $b['posting_number']);
    });

    // Отмены и возвраты выбираем из «зрелых» отправлений (старше 4 дней), равномерно по списку.
    $mature = [];
    foreach ($all as $index => $posting) {
        if (intdiv($now - (int) $posting['_ts'], 86400) >= 4) {
            $mature[] = $index;
        }
    }
    $cancelled = [];
    foreach (mz_spread(6, count($mature)) as $position) {
        $cancelled[] = $mature[$position];
    }
    $free = [];
    foreach ($mature as $index) {
        if (!in_array($index, $cancelled, true)) {
            $free[] = $index;
        }
    }
    $returned = [];
    foreach (mz_spread(3, count($free)) as $position) {
        $returned[] = $free[$position];
    }

    // Часть свежих отправлений (3–5 дней) ещё в пути, остальные уже доставлены:
    // так в «сегодня» есть и доставки, и доставленные заказы предыдущих дней.
    $young = [];
    foreach ($all as $index => $posting) {
        if (in_array($index, $cancelled, true) || in_array($index, $returned, true)) {
            continue;
        }
        $age = intdiv($now - (int) $posting['_ts'], 86400);
        if ($age >= 3 && $age < 6) {
            $young[] = $index;
        }
    }
    $delivering = [];
    foreach (mz_spread(6, count($young)) as $position) {
        $delivering[] = $young[$position];
    }

    // Часть заказов последних трёх дней уже доставлена экспресс-доставкой (is_express),
    // остальные ждут упаковки или отгрузки.
    $fresh = [];
    foreach ($all as $index => $posting) {
        if (intdiv($now - (int) $posting['_ts'], 86400) < 3) {
            $fresh[] = $index;
        }
    }
    $express = [];
    foreach (mz_spread((int) ceil(count($fresh) * 0.4), count($fresh)) as $position) {
        $express[] = $fresh[$position];
    }

    foreach ($all as $index => $posting) {
        $age = intdiv($now - (int) $posting['_ts'], 86400);
        $isExpress = in_array($index, $express, true);
        if (in_array($index, $cancelled, true)) {
            $status = 'cancelled';
        } elseif (in_array($index, $returned, true)) {
            $status = 'returned';
        } elseif ($age < 3 && $isExpress) {
            $status = 'delivered';
        } elseif ($age < 2) {
            $status = 'awaiting_packaging';
        } elseif ($age < 3) {
            $status = 'awaiting_deliver';
        } elseif (in_array($index, $delivering, true)) {
            $status = 'delivering';
        } else {
            $status = 'delivered';
        }
        $all[$index] = mz_finalize_posting($posting, $status, $now, $isExpress);
    }

    return $all;
}

/** Базовые отправления одной схемы за $days дней. */
function mz_make_postings(string $scheme, int $count, int $orderBase, int $today, int $days, int $now): array
{
    $cities = [
        ['Москва', 'Москва'],
        ['Санкт-Петербург', 'Ленинградская область'],
        ['Казань', 'Республика Татарстан'],
        ['Екатеринбург', 'Свердловская область'],
        ['Новосибирск', 'Новосибирская область'],
        ['Краснодар', 'Краснодарский край'],
    ];
    $warehouses = [
        ['Коледино', 1020001],
        ['Электросталь', 1020002],
        ['Тула', 1020003],
        ['Ростов-на-Дону', 1020004],
    ];
    $deliveryTypes = ['Курьер', 'Пункт выдачи', 'Постамат'];
    $products = mz_products();

    $out = [];
    for ($i = 0; $i < $count; $i++) {
        // Раскладываем отправления по дням: 0 — самый старый день, days-1 — сегодня.
        $dayIndex = intdiv($i * $days, $count);
        $minute = 9 * 60 + (($i * 53) % 540);
        $ts = $today - ($days - 1 - $dayIndex) * 86400 + $minute * 60 + (($i * 17) % 60);
        if ($ts > $now - 600) {
            $ts = $now - 600;
        }
        $city = $cities[$i % count($cities)];
        $warehouse = $warehouses[($i + ($scheme === 'FBO' ? 1 : 0)) % count($warehouses)];
        $orderNumber = sprintf('%05d-%04d', $orderBase, $i + 1);

        $first = ($i * 5 + 3) % count($products);
        $lines = [$products[$first]];
        if (($i * 7) % 10 >= 6) {
            $lines[] = $products[($first + 1 + $i % 11) % count($products)];
        }
        $postingProducts = [];
        foreach ($lines as $product) {
            $postingProducts[] = [
                'sku' => $product['sku'],
                'name' => $product['name'],
                'quantity' => 1,
                'offer_id' => $product['offer_id'],
                'price' => mz_money((float) $product['price']),
                'currency_code' => 'RUB',
                'is_marketplace' => false,
                'digital_codes' => [],
            ];
        }

        $out[] = [
            '_ts' => $ts,
            'scheme' => $scheme,
            'posting_number' => $scheme . '-' . $orderNumber . '-1',
            'order_id' => ($scheme === 'FBO' ? 200000000 : 100000000) + $i + 1,
            'order_number' => $orderNumber,
            'products' => $postingProducts,
            'analytics_data' => [
                'region' => $city[1],
                'city' => $city[0],
                'delivery_type' => $deliveryTypes[$i % count($deliveryTypes)],
                'warehouse' => $warehouse[0],
                'warehouse_id' => $warehouse[1],
                'is_legal' => $i % 5 === 0,
                'is_premium' => $i % 3 === 0,
                'payment_type_group_name' => 'Карты оплаты',
                'currency_code' => 'RUB',
                'is_express' => false,
            ],
            'delivery_method' => [
                'id' => 21321684818000 + $i,
                'name' => 'Ozon Логистика',
                'warehouse_id' => $warehouse[1],
                'tpl_provider_id' => 24,
                'tpl_provider' => 'Ozon Логистика',
                'warehouse' => $warehouse[0],
            ],
            'tracking_number' => 'RU' . str_pad((string) (7000000000 + ($ts % 100000) + $i), 10, '0', STR_PAD_LEFT),
            'tpl_provider_id' => 24,
            'tpl_provider' => 'Ozon Логистика',
            'warehouse_id' => $warehouse[1],
            'is_express' => false,
            'customer' => ['name' => 'Покупатель Ozon', 'phone' => ''],
            'substatus' => null,
        ];
    }
    return $out;
}

/** Проставляет статус и связанные даты отправления. */
function mz_finalize_posting(array $posting, string $status, int $now, bool $isExpress = false): array
{
    $created = (int) $posting['_ts'];
    $inProcess = min($now - 300, $created + (15 + $created % 45) * 60);
    $awaiting = in_array($status, ['awaiting_packaging', 'awaiting_deliver'], true);

    $shipped = null;
    if (!$awaiting) {
        $shipped = $inProcess + 3600 + ($created % 9) * 900;
        if ($shipped > $now - 600) {
            $shipped = max($inProcess, $now - 600);
        }
    }
    $delivered = null;
    if (in_array($status, ['delivered', 'returned'], true) && $shipped !== null) {
        $delivered = $shipped + 86400 + ($created % 5) * 3600;
        if ($delivered > $now - 600) {
            $delivered = max($shipped, $now - 600);
        }
    }
    $cancellation = null;
    if ($status === 'cancelled') {
        $byClient = $created % 2 === 0;
        $cancellation = [
            'cancel_reason_id' => $byClient ? 352 : 401,
            'cancel_reason' => $byClient ? 'Клиент отменил заказ' : 'Товар закончился на складе',
            'cancellation_type' => $byClient ? 'client' : 'seller',
            'cancelled_after_ship' => true,
            'affiliate_comment' => '',
            'approval_date' => mz_iso($inProcess),
            'approval_amount' => null,
        ];
    }

    $posting['status'] = $status;
    $posting['is_express'] = $isExpress;
    $posting['analytics_data']['is_express'] = $isExpress;
    if ($isExpress) {
        $posting['delivery_method']['name'] = 'Ozon Логистика Экспресс';
        $posting['tpl_provider'] = 'Ozon Логистика Экспресс';
    }
    $posting['created_at'] = mz_iso($created);
    $posting['in_process_at'] = mz_iso($inProcess);
    $posting['shipment_date'] = $shipped !== null ? mz_iso($shipped) : null;
    $posting['delivering_date'] = $delivered !== null ? mz_iso($delivered) : null;
    $posting['cancellation'] = $cancellation;
    return $posting;
}

/** Отправление без служебных полей (ключи с подчёркиванием). */
function mz_public_posting(array $posting): array
{
    $out = [];
    foreach ($posting as $key => $value) {
        if (str_starts_with((string) $key, '_')) {
            continue;
        }
        $out[$key] = $value;
    }
    return $out;
}

/** POST /v4/posting/fbs/list и POST /v3/posting/fbo/list. */
function mz_postings_list(bool $fbo, array $input): array
{
    $filter = is_array($input['filter'] ?? null) ? $input['filter'] : [];
    $since = mz_ts($filter['since'] ?? null);
    $to = mz_ts($filter['to'] ?? null);
    $statuses = mz_id_list($filter['statuses'] ?? null);
    $orderNumbers = mz_id_list($filter['order_numbers'] ?? null);
    $postingNumbers = mz_id_list($filter['posting_numbers'] ?? null);
    $changed = is_array($filter['last_changed_status_date'] ?? null) ? $filter['last_changed_status_date'] : null;
    $changedFrom = $changed !== null ? mz_ts($changed['from'] ?? null) : null;
    $changedTo = $changed !== null ? mz_ts($changed['to'] ?? null) : null;

    $rows = [];
    foreach (mz_postings() as $posting) {
        if (($posting['scheme'] === 'FBO') !== $fbo) {
            continue;
        }
        if ($since !== null && (int) $posting['_ts'] < $since) {
            continue;
        }
        if ($to !== null && (int) $posting['_ts'] > $to) {
            continue;
        }
        if ($statuses && !in_array((string) $posting['status'], $statuses, true)) {
            continue;
        }
        if ($orderNumbers && !in_array((string) $posting['order_number'], $orderNumbers, true)) {
            continue;
        }
        if ($postingNumbers && !in_array((string) $posting['posting_number'], $postingNumbers, true)) {
            continue;
        }
        if ($changedFrom !== null || $changedTo !== null) {
            // Ozon сравнивает дату смены статуса; если её нет — берём created_at.
            $changedAt = mz_ts($posting['delivering_date'] ?? null) ?? (int) $posting['_ts'];
            if ($changedFrom !== null && $changedAt < $changedFrom) {
                continue;
            }
            if ($changedTo !== null && $changedAt > $changedTo) {
                continue;
            }
        }
        $rows[] = $posting;
    }

    $limit = mz_limit($input['limit'] ?? null, 100, 1, 100);
    $cursor = is_scalar($input['cursor'] ?? null) ? trim((string) $input['cursor']) : '';
    $offset = $cursor !== '' && ctype_digit($cursor) ? (int) $cursor : 0;
    $slice = array_slice($rows, $offset, $limit);
    $hasNext = $offset + count($slice) < count($rows);
    $nextCursor = $hasNext ? (string) ($offset + count($slice)) : '';

    $postings = [];
    foreach ($slice as $posting) {
        $postings[] = mz_public_posting($posting);
    }

    // Официальный ответ Ozon обёрнут в result; плоские поля добавлены для клиентов,
    // которые читают postings/has_next/cursor с верхнего уровня.
    return [
        'result' => ['postings' => $postings, 'has_next' => $hasNext, 'cursor' => $nextCursor],
        'postings' => $postings,
        'has_next' => $hasNext,
        'cursor' => $nextCursor,
    ];
}

/** POST /v3/posting/fbs/get и POST /v3/posting/fbo/get. */
function mz_posting_get(bool $fbo, array $input): never
{
    $number = isset($input['posting_number']) && is_scalar($input['posting_number']) ? (string) $input['posting_number'] : '';
    if ($number === '') {
        mz_fail(400, 'INVALID_ARGUMENT', 3);
    }
    foreach (mz_postings() as $posting) {
        if ((string) $posting['posting_number'] === $number && ($posting['scheme'] === 'FBO') === $fbo) {
            mz_out(['result' => mz_public_posting($posting)]);
        }
    }
    mz_not_found();
}

// =============================== возвраты ==================================

/** 6 возвратов по доставленным FBS-отправлениям: id 501..506, типы FullReturn/ClientReturn/PartialReturn. */
function mz_returns(): array
{
    static $list = null;
    if ($list !== null) {
        return $list;
    }

    $now = time();
    $candidates = [];
    foreach (mz_postings() as $posting) {
        if ($posting['scheme'] !== 'FBS' || $posting['status'] !== 'delivered') {
            continue;
        }
        $age = intdiv($now - (int) $posting['_ts'], 86400);
        if ($age < 6 || $age > 30) {
            continue;
        }
        $candidates[] = $posting;
    }

    $types = ['ClientReturn', 'FullReturn', 'ClientReturn', 'PartialReturn', 'ClientReturn', 'FullReturn'];
    $places = ['Склад Ozon Коледино', 'Пункт выдачи Ozon', 'Склад Ozon Электросталь'];
    $targets = ['Склад продавца «МагнитПро»', 'Склад продавца «МагнитПро» (Тула)'];

    $list = [];
    $number = 500;
    foreach (mz_spread(6, count($candidates)) as $position) {
        $posting = $candidates[$position];
        $number++;
        $product = $posting['products'][0];
        $returnAt = (mz_ts($posting['delivering_date'] ?? null) ?? (int) $posting['_ts']) + 3 * 86400;
        if ($returnAt > $now - 3600) {
            $returnAt = $now - 3600;
        }
        $list[] = [
            'id' => $number,
            'posting_number' => $posting['posting_number'],
            'order_number' => $posting['order_number'],
            'type' => $types[count($list) % count($types)],
            'schema' => 'FBS',
            'product' => [
                'sku' => (int) $product['sku'],
                'offer_id' => $product['offer_id'],
                'name' => $product['name'],
                'price' => (float) $product['price'],
                'quantity' => 1,
            ],
            'logistic' => ['return_date' => mz_iso($returnAt)],
            'visual' => [
                'visual_status_name' => 'Возврат получен',
                'visual_status_change_moment' => mz_iso($returnAt),
            ],
            'place' => $places[count($list) % count($places)],
            'target_place' => $targets[count($list) % count($targets)],
            'created_at' => mz_iso($returnAt),
        ];
    }
    return $list;
}

/** POST /v1/returns/list: фильтр по logistic_return_date, limit/offset. */
function mz_returns_list(array $input): array
{
    $filter = is_array($input['filter'] ?? null) ? $input['filter'] : [];
    $period = is_array($filter['logistic_return_date'] ?? null) ? $filter['logistic_return_date'] : [];
    $from = mz_ts($period['time_from'] ?? null);
    $to = mz_ts($period['time_to'] ?? null);

    $rows = [];
    foreach (mz_returns() as $return) {
        $at = mz_ts($return['logistic']['return_date'] ?? null);
        if ($at === null) {
            continue;
        }
        if ($from !== null && $at < $from) {
            continue;
        }
        if ($to !== null && $at > $to) {
            continue;
        }
        $rows[] = $return;
    }

    $limit = mz_limit($input['limit'] ?? null, 100, 1, 1000);
    $offset = isset($input['offset']) && is_numeric($input['offset']) ? max(0, (int) $input['offset']) : 0;
    $slice = array_slice($rows, $offset, $limit);
    $hasNext = $offset + count($slice) < count($rows);
    return ['returns' => $slice, 'has_next' => $hasNext];
}

// =============================== начисления =================================

/** Справочник типов начислений Ozon — 18 типов, id 1..18. */
function mz_accrual_types(): array
{
    static $types = null;
    if ($types !== null) {
        return $types;
    }
    $definitions = [
        [1, 'Комиссия за продажу', 'Вознаграждение Ozon за проданный товар'],
        [2, 'Логистика', 'Доставка отправления со склада Ozon до покупателя'],
        [3, 'Последняя миля', 'Доставка от сортировочного центра до покупателя'],
        [4, 'Магистраль', 'Перевозка отправлений между складами и сортировочными центрами'],
        [5, 'Обработка отправления', 'Сборка и обработка отправления на складе Ozon'],
        [6, 'Эквайринг', 'Комиссия за приём онлайн-оплаты'],
        [7, 'Продвижение товаров', 'Расходы на продвижение: трафареты, поиск, категория'],
        [8, 'Хранение товаров на складе Ozon', 'Хранение остатков FBO на складе Ozon'],
        [9, 'Сборка заказа', 'Сборка заказа FBS на складе продавца'],
        [10, 'Обработка возврата', 'Приём и обработка возвращённого товара'],
        [11, 'Обработка отмены', 'Обработка отменённого отправления'],
        [12, 'Утилизация товара', 'Утилизация невостребованных остатков'],
        [13, 'Компенсация за повреждение', 'Возмещение за повреждённый товар'],
        [14, 'Звёздные товары', 'Начисление за звёздные товары'],
        [15, 'Баллы за скидку', 'Баллы Ozon, оплаченные продавцом'],
        [16, 'Доставка покупателю', 'Стоимость доставки, оплаченная покупателем'],
        [17, 'Обработка невыкупа', 'Обработка отказа покупателя от товара'],
        [18, 'Прочие услуги партнёров', 'Услуги партнёров и подрядчиков Ozon'],
    ];
    $types = [];
    foreach ($definitions as $definition) {
        $types[] = ['id' => $definition[0], 'name' => $definition[1], 'description' => $definition[2]];
    }
    return $types;
}

/**
 * Начисления за один день: 15–40 штук.
 *  - POSTING: по одному на каждое из 3–6 доставленных отправлений дня (реализация, комиссия, доставка);
 *  - ITEM: продвижение (тип 7) по каждому SKU, хранение (8), эквайринг (6);
 *  - NON_ITEM: утилизация (12) и прочие услуги партнёров (18);
 *  - CONTAINER_FEES: сборка заказа (9) — не каждый день.
 * Все суммы — строками, удержания — со знаком минус. accrual_id растёт от дня к дню.
 */
function mz_accruals_day(string $date): array
{
    static $cache = [];
    if (isset($cache[$date])) {
        return $cache[$date];
    }

    $today = (int) strtotime('today');
    $start = strtotime($date . ' 00:00:00');
    if ($start === false || $start < $today - 44 * 86400 || $start > $today) {
        return $cache[$date] = [];
    }

    // accr_id = номер дня × 1000 + порядковый номер: уникальный рост, влезает в 32-битный int.
    $base = intdiv((int) $start, 86400) * 1000;
    $rng = new MzRng(mz_hash('accruals:' . $date));
    $list = [];
    $sequence = 0;
    $append = static function (array $row) use (&$list, &$sequence, $base, $date): void {
        $sequence++;
        $row['accrual_id'] = $base + $sequence;
        $row['date'] = $date;
        $list[] = $row;
    };

    // --- POSTING: до 6 доставленных отправлений этого дня
    $delivered = [];
    foreach (mz_postings() as $posting) {
        if ($posting['status'] !== 'delivered') {
            continue;
        }
        $deliveredAt = mz_ts($posting['delivering_date'] ?? null);
        if ($deliveredAt === null || date('Y-m-d', $deliveredAt) !== $date) {
            continue;
        }
        $delivered[] = $posting;
        if (count($delivered) >= 6) {
            break;
        }
    }

    foreach ($delivered as $posting) {
        $fbo = $posting['scheme'] === 'FBO';
        $products = [];
        $total = 0.0;
        foreach ($posting['products'] as $line) {
            $product = mz_product_by_sku((int) $line['sku']);
            if ($product === null) {
                continue;
            }
            $quantity = (int) $line['quantity'];
            $price = (float) $line['price'];
            $sales = round($price * $quantity, 2);
            $percent = (float) ($fbo ? $product['commission_fbo'] : $product['commission_fbs']);
            $commission = round($sales * $percent / 100, 2);
            $lastMile = (float) ($fbo ? $product['last_mile_fbo'] : $product['last_mile_fbs']);
            $firstMile = $fbo ? 0.0 : (float) $product['first_mile_fbs'];
            $trunk = (float) ($fbo ? $product['direct_flow_fbo'] : $product['direct_flow_fbs']);
            $deliveryTotal = round(-($lastMile + $firstMile + $trunk), 2);
            $products[] = [
                'sku' => (int) $product['sku'],
                'name' => $product['name'],
                'quantity' => $quantity,
                'commission' => [
                    'sale_amount' => mz_money($sales),
                    'sale_price' => mz_money($price),
                    'seller_price' => mz_money($price),
                    'commission' => mz_money(-$commission),
                    'sale_commission' => mz_money(-$commission),
                    'bonus' => '0.00',
                    'coinvestment' => '0.00',
                    'commission_ratio' => round($percent / 100, 4),
                ],
                'delivery' => [
                    'total_accrued' => mz_money($deliveryTotal),
                    'services' => [
                        ['type_id' => 2, 'accrued' => mz_money(-round($lastMile + $firstMile, 2))],
                        ['type_id' => 4, 'accrued' => mz_money(-$trunk)],
                    ],
                ],
            ];
            $total += $sales - $commission + $deliveryTotal;
        }
        if (!$products) {
            continue;
        }
        $append([
            'accrued_category' => 'POSTING',
            'unit_number' => $posting['posting_number'],
            'total_amount' => ['amount' => mz_money($total), 'currency' => 'RUB'],
            'posting' => [
                'posting_number' => $posting['posting_number'],
                'delivery_schema' => $posting['scheme'],
                'order_date' => $posting['created_at'],
                'products' => $products,
            ],
        ]);
    }

    // --- ITEM: продвижение по каждому SKU (тип 7)
    $catalog = mz_products();
    foreach ($catalog as $product) {
        $amount = -$rng->money(8, 60);
        $append([
            'accrued_category' => 'ITEM',
            'unit_number' => '',
            'total_amount' => ['amount' => mz_money($amount), 'currency' => 'RUB'],
            'item_fees' => ['fees' => [[
                'sku' => (int) $product['sku'],
                'fees' => [['type_id' => 7, 'accrued' => mz_money($amount)]],
            ]]],
        ]);
    }

    // --- ITEM: хранение на складе Ozon (тип 8) по нескольким SKU
    $storageSkus = array_slice($rng->shuffle($catalog), 0, $rng->between(3, 6));
    $storageFees = [];
    $storageTotal = 0.0;
    foreach ($storageSkus as $product) {
        $amount = -$rng->money(3, 25);
        $storageTotal += $amount;
        $storageFees[] = ['sku' => (int) $product['sku'], 'fees' => [['type_id' => 8, 'accrued' => mz_money($amount)]]];
    }
    $append([
        'accrued_category' => 'ITEM',
        'unit_number' => '',
        'total_amount' => ['amount' => mz_money($storageTotal), 'currency' => 'RUB'],
        'item_fees' => ['fees' => $storageFees],
    ]);

    // --- ITEM: эквайринг (тип 6) — 1.5 % от суммы продаж по SKU
    $acquiringSkus = array_slice($rng->shuffle($catalog), 0, $rng->between(4, 8));
    $acquiringFees = [];
    $acquiringTotal = 0.0;
    foreach ($acquiringSkus as $product) {
        $amount = -round((float) $product['price'] * 1.5 / 100, 2);
        $acquiringTotal += $amount;
        $acquiringFees[] = ['sku' => (int) $product['sku'], 'fees' => [['type_id' => 6, 'accrued' => mz_money($amount)]]];
    }
    $append([
        'accrued_category' => 'ITEM',
        'unit_number' => '',
        'total_amount' => ['amount' => mz_money($acquiringTotal), 'currency' => 'RUB'],
        'item_fees' => ['fees' => $acquiringFees],
    ]);

    // --- NON_ITEM: утилизация (12) и прочие услуги партнёров (18)
    $utilization = -$rng->money(20, 80);
    $append([
        'accrued_category' => 'NON_ITEM',
        'unit_number' => '',
        'total_amount' => ['amount' => mz_money($utilization), 'currency' => 'RUB'],
        'non_item_fee' => ['type_id' => 12, 'accrued' => mz_money($utilization)],
    ]);
    $partners = -$rng->money(10, 60);
    $append([
        'accrued_category' => 'NON_ITEM',
        'unit_number' => '',
        'total_amount' => ['amount' => mz_money($partners), 'currency' => 'RUB'],
        'non_item_fee' => ['type_id' => 18, 'accrued' => mz_money($partners)],
    ]);

    // --- CONTAINER_FEES: сборка заказа (9) — через день
    if ($rng->next() % 2 === 0) {
        $container = -$rng->money(15, 60);
        $append([
            'accrued_category' => 'CONTAINER_FEES',
            'unit_number' => '',
            'total_amount' => ['amount' => mz_money($container), 'currency' => 'RUB'],
            'container_fees' => ['fees' => [['type_id' => 9, 'accrued' => mz_money($container)]]],
        ]);
    }

    return $cache[$date] = $list;
}

/** POST /v1/finance/accrual/by-day: страница до 40 начислений, last_id — следующий accrual_id. */
function mz_accruals_by_day(array $input): array
{
    $date = isset($input['date']) && is_scalar($input['date']) ? (string) $input['date'] : '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = date('Y-m-d');
    }
    $lastId = isset($input['last_id']) && is_scalar($input['last_id']) ? trim((string) $input['last_id']) : '';
    $limit = isset($input['limit']) ? mz_limit($input['limit'], 40, 1, 40) : 40;

    $all = mz_accruals_day($date);
    $start = 0;
    if ($lastId !== '') {
        $start = count($all);
        $needle = (int) $lastId;
        foreach ($all as $index => $accrual) {
            if ((int) $accrual['accrual_id'] === $needle) {
                $start = $index + 1;
                break;
            }
        }
    }
    $slice = array_slice($all, $start, $limit);
    $hasMore = $start + count($slice) < count($all);
    $nextLastId = '';
    if ($hasMore && $slice) {
        $nextLastId = (string) $slice[count($slice) - 1]['accrual_id'];
    }
    return ['accruals' => $slice, 'last_id' => $nextLastId];
}

// ============================== реализация =================================

/**
 * POST /v2/finance/realization: по строке на каждый доставленный товар месяца.
 * Для текущего месяца берём только первую половину, чтобы данных было меньше;
 * каждая десятая строка — с возвратом (return_commission.quantity = 1).
 */
function mz_realization(int $year, int $month): array
{
    $now = time();
    if ($year < 2000 || $year > 2100) {
        $year = (int) date('Y');
    }
    if ($month < 1 || $month > 12) {
        $month = (int) date('n');
    }
    $start = (int) mktime(0, 0, 0, $month, 1, $year);
    $end = (int) mktime(0, 0, 0, $month + 1, 1, $year);
    $isCurrent = ((int) date('Y') === $year && (int) date('n') === $month);
    if ($isCurrent) {
        $end = min($end, (int) mktime(0, 0, 0, $month, 16, $year));
    }

    $rows = [];
    $number = 0;
    $salesTotal = 0.0;
    $commissionTotal = 0.0;
    $returnsTotal = 0.0;
    foreach (mz_postings() as $posting) {
        if ($posting['status'] !== 'delivered') {
            continue;
        }
        $at = mz_ts($posting['delivering_date'] ?? null);
        if ($at === null || $at < $start || $at >= $end) {
            continue;
        }
        $orderDate = date('Y-m-d', (int) $posting['_ts']);
        $fbo = $posting['scheme'] === 'FBO';
        foreach ($posting['products'] as $line) {
            $product = mz_product_by_sku((int) $line['sku']);
            if ($product === null) {
                continue;
            }
            $number++;
            $price = (float) $line['price'];
            $percent = (float) ($fbo ? $product['commission_fbo'] : $product['commission_fbs']);
            $ratio = round($percent / 100, 4);
            $commission = -round($price * $ratio, 2);
            $payout = round($price + $commission, 2);
            $withReturn = $number % 10 === 0;

            $salesTotal += $price;
            $commissionTotal += $commission;
            if ($withReturn) {
                $returnsTotal += $price;
            }

            $rows[] = [
                'row_number' => $number,
                'item' => [
                    'sku' => (int) $product['sku'],
                    'offer_id' => $product['offer_id'],
                    'name' => $product['name'],
                    'barcode' => $product['barcode'],
                ],
                'order' => [
                    'posting_number' => $posting['posting_number'],
                    'created_date' => $orderDate,
                ],
                'seller_price_per_instance' => $price,
                'commission_ratio' => $ratio,
                'delivery_commission' => [
                    'quantity' => 1,
                    'amount' => $price,
                    'commission' => $commission,
                    'bonus' => 0.0,
                    'compensation' => 0.0,
                    'price_per_instance' => $price,
                    'standard_fee' => 0.0,
                    'total' => $payout,
                ],
                'return_commission' => [
                    'quantity' => $withReturn ? 1 : 0,
                    'amount' => $withReturn ? $price : 0.0,
                    'commission' => $withReturn ? $commission : 0.0,
                    'bonus' => 0.0,
                    'compensation' => 0.0,
                    'price_per_instance' => $price,
                    'standard_fee' => 0.0,
                    'total' => $withReturn ? $price : 0.0,
                ],
                'legal_entity_document' => null,
            ];
        }
    }

    return ['result' => [
        'header' => [
            'seller_name' => 'ИП Магнитова Анна Александровна',
            'seller_inn' => '770123456789',
            'currency' => 'RUB',
            'period' => [
                'year' => $year,
                'month' => $month,
                'date_from' => date('Y-m-d', $start),
                'date_to' => date('Y-m-d', min($end, $now) - 86400),
            ],
            'rows_count' => count($rows),
            'totals' => [
                'sales' => round($salesTotal, 2),
                'commission' => round($commissionTotal, 2),
                'returns' => round($returnsTotal, 2),
                'payout' => round($salesTotal + $commissionTotal - $returnsTotal, 2),
            ],
        ],
        'rows' => $rows,
    ]];
}

// ============================== транзакции =================================

/** POST /v3/finance/transaction/list: операции по доставкам + служебные операции (продвижение, хранение). */
function mz_transactions(array $input): array
{
    $filter = is_array($input['filter'] ?? null) ? $input['filter'] : [];
    $period = is_array($filter['date'] ?? null) ? $filter['date'] : [];
    $from = mz_ts($period['from'] ?? null);
    $to = mz_ts($period['to'] ?? null);
    if ($from === null) {
        $from = (int) strtotime('today') - 30 * 86400;
    }
    if ($to === null) {
        $to = time();
    }
    if ($to < $from) {
        $swap = $from;
        $from = $to;
        $to = $swap;
    }
    $page = isset($input['page']) && is_numeric($input['page']) ? max(1, (int) $input['page']) : 1;
    $pageSize = mz_limit($input['page_size'] ?? null, 1000, 1, 1000);

    $operations = [];
    $id = 800000000;

    foreach (mz_postings() as $posting) {
        if ($posting['status'] !== 'delivered') {
            continue;
        }
        $at = mz_ts($posting['delivering_date'] ?? null) ?? (int) $posting['_ts'];
        if ($at < $from || $at > $to) {
            continue;
        }
        $fbo = $posting['scheme'] === 'FBO';
        $items = [];
        $accruals = 0.0;
        foreach ($posting['products'] as $line) {
            $accruals += (float) $line['price'] * (int) $line['quantity'];
            $items[] = ['sku' => (int) $line['sku'], 'name' => (string) $line['name']];
        }
        $product = mz_product_by_sku((int) ($posting['products'][0]['sku'] ?? 0));
        $percent = 0.0;
        if ($product !== null) {
            $percent = (float) ($fbo ? $product['commission_fbo'] : $product['commission_fbs']);
        }
        $commission = round(-$accruals * $percent / 100, 2);
        $id++;
        $operations[] = [
            'operation_id' => $id,
            'operation_type' => 'OperationAgentDeliveredToCustomer',
            'operation_date' => date('Y-m-d H:i:s', $at),
            'operation_type_name' => 'Доставка покупателю',
            'delivery_charge' => 0,
            'return_delivery_charge' => 0,
            'accruals_for_sale' => round($accruals, 2),
            'sale_commission' => $commission,
            'amount' => round($accruals + $commission, 2),
            'type' => 'orders',
            'posting' => [
                'delivery_schema' => $posting['scheme'],
                'order_date' => $posting['created_at'],
                'posting_number' => $posting['posting_number'],
                'warehouse_id' => (int) $posting['warehouse_id'],
            ],
            'items' => $items,
            'services' => [],
        ];
    }

    // Служебные операции: продвижение и хранение — по одной на каждый день периода.
    $day = (int) strtotime(date('Y-m-d', $from));
    $guard = 0;
    while ($day <= $to && $guard < 90) {
        $guard++;
        $rng = new MzRng(mz_hash('transactions:' . date('Y-m-d', $day)));
        $id++;
        $operations[] = [
            'operation_id' => $id,
            'operation_type' => 'OperationItemMarketing',
            'operation_date' => date('Y-m-d', $day) . ' 03:00:00',
            'operation_type_name' => 'Продвижение товаров',
            'delivery_charge' => 0,
            'return_delivery_charge' => 0,
            'accruals_for_sale' => 0,
            'sale_commission' => 0,
            'amount' => -$rng->money(150, 900),
            'type' => 'services',
            'posting' => null,
            'items' => [],
            'services' => [],
        ];
        $id++;
        $operations[] = [
            'operation_id' => $id,
            'operation_type' => 'OperationStorage',
            'operation_date' => date('Y-m-d', $day) . ' 04:00:00',
            'operation_type_name' => 'Хранение товаров на складе Ozon',
            'delivery_charge' => 0,
            'return_delivery_charge' => 0,
            'accruals_for_sale' => 0,
            'sale_commission' => 0,
            'amount' => -$rng->money(40, 260),
            'type' => 'services',
            'posting' => null,
            'items' => [],
            'services' => [],
        ];
        $day += 86400;
    }

    usort($operations, static function (array $a, array $b): int {
        return strcmp((string) $b['operation_date'], (string) $a['operation_date']);
    });

    $total = count($operations);
    $slice = array_slice($operations, ($page - 1) * $pageSize, $pageSize);
    return ['result' => [
        'operations' => $slice,
        'page_count' => $total > 0 ? (int) ceil($total / $pageSize) : 0,
        'row_count' => $total,
    ]];
}

// ================================ отчёты ===================================

/** POST /v1/report/list: в моке отчёты не генерируются — пустой список. */
function mz_report_list(): array
{
    return ['result' => ['reports' => []], 'reports' => []];
}

/** POST /v1/report/info: «готовый» отчёт со ссылкой на файл. */
function mz_report_info(array $input): array
{
    $code = isset($input['code']) && is_scalar($input['code']) ? (string) $input['code'] : '';
    if ($code === '') {
        $code = 'mock-report-' . date('Ymd');
    }
    $report = [
        'code' => $code,
        'report_type' => 'REALIZATION',
        'status' => 'success',
        'file' => 'https://example.test/report.xlsx',
        'created_at' => date('Y-m-d\TH:i:sP'),
        'params' => [],
    ];
    // Поля отчёта есть и внутри result, и на верхнем уровне — разные клиенты читают по-разному.
    return $report + ['result' => $report];
}

// ============================ кабинет и служебное ==========================

/** POST /v1/seller/info: компания, рейтинги, Premium (нужен при подключении магазина). */
function mz_seller_info(): array
{
    return [
        'company' => [
            'name' => 'ИП Магнитова Анна Александровна',
            'legal_name' => 'ИП Магнитова Анна Александровна',
            'inn' => '770123456789',
            'ogrn' => '324770000000001',
            'kpp' => '',
            'country' => 'RU',
            'currency' => 'RUB',
            'phone' => '+7 900 000-00-00',
            'email' => 'seller@example.test',
            'tax_system' => 'USN',
        ],
        'ratings' => [
            ['name' => 'Premium', 'current_value' => ['status' => 'OK', 'value' => 1]],
            ['name' => 'Рейтинг продавца', 'current_value' => ['status' => 'OK', 'value' => 4.8]],
            ['name' => 'Индекс локализации', 'current_value' => ['status' => 'OK', 'value' => 0.35]],
        ],
        'expires_at' => '2027-12-31T00:00:00Z',
        'is_premium' => true,
        'seller_rating' => 4.8,
    ];
}

/** POST/GET /v1/roles: роли ключа и срок его действия. */
function mz_roles(): array
{
    return [
        'roles' => [
            ['name' => 'Admin', 'methods' => [
                'posting/fbs/list', 'posting/fbs/get', 'posting/fbo/list', 'posting/fbo/get',
                'returns/list', 'product/list', 'product/info/list', 'product/info/prices',
                'product/info/stocks', 'product/info/attributes', 'finance/accrual/types', 'finance/accrual/by-day',
                'finance/realization', 'finance/transaction/list', 'report/list', 'report/info',
            ]],
            ['name' => 'Заказы', 'methods' => [
                'posting/fbs/list', 'posting/fbs/get', 'posting/fbo/list', 'posting/fbo/get', 'returns/list',
            ]],
            ['name' => 'Товары и цены', 'methods' => [
                'product/list', 'product/info/list', 'product/info/prices', 'product/info/stocks', 'product/info/attributes',
            ]],
            ['name' => 'Финансы', 'methods' => [
                'finance/accrual/types', 'finance/accrual/by-day', 'finance/realization', 'finance/transaction/list',
            ]],
        ],
        'expires_at' => '2027-12-31T00:00:00Z',
    ];
}

/** GET /__health: сводка по сгенерированным данным — удобно проверять в тестах. */
function mz_health(): array
{
    $fbs = 0;
    $fbo = 0;
    $delivered = 0;
    $cancelled = 0;
    $returned = 0;
    foreach (mz_postings() as $posting) {
        if ($posting['scheme'] === 'FBO') {
            $fbo++;
        } else {
            $fbs++;
        }
        if ($posting['status'] === 'delivered') {
            $delivered++;
        }
        if ($posting['status'] === 'cancelled') {
            $cancelled++;
        }
        if ($posting['status'] === 'returned') {
            $returned++;
        }
    }
    return [
        'ok' => true,
        'date' => date('Y-m-d'),
        'time' => time(),
        'products' => count(mz_products()),
        'postings_fbs' => $fbs,
        'postings_fbo' => $fbo,
        'postings_delivered' => $delivered,
        'postings_cancelled' => $cancelled,
        'postings_returned' => $returned,
        'returns' => count(mz_returns()),
        'accrual_days' => 45,
    ];
}

// ==================== товары, цены и остатки (API) =========================

/** Карточка товара для POST /v3/product/info/list. */
function mz_product_info_item(array $product): array
{
    return [
        'id' => $product['product_id'],
        'product_id' => $product['product_id'],
        'sku' => $product['sku'],
        'name' => $product['name'],
        'offer_id' => $product['offer_id'],
        'barcode' => $product['barcode'],
        'category_id' => $product['category_id'],
        'brand' => $product['brand'],
        'primary_image' => $product['image'],
        'images' => [$product['image']],
        'dimensions' => ['length' => 120, 'width' => 80, 'height' => 20, 'weight' => 120],
        'archived' => false,
        'is_discounted' => false,
        'color_image' => '',
        'description_category_id' => $product['category_id'],
        'type_id' => 970000000,
        // Три соседних товара — размеры одной модели (карточки)
        'model_info' => ['model_id' => 700000000 + intdiv((int) $product['index'], 6), 'count' => 6],
    ];
}

/** POST /v4/product/info/attributes: модель, «Российский размер» (4295) и «Цвет товара» (10096). */
function mz_product_attributes(array $input): array
{
    $sizes = ['44', '46', '48'];
    $result = [];
    foreach (mz_products() as $product) {
        $i = (int) $product['index'];
        $result[] = [
            'id' => $product['product_id'],
            'sku' => $product['sku'],
            'offer_id' => $product['offer_id'],
            'name' => $product['name'],
            'model_info' => ['model_id' => 700000000 + intdiv($i, 6), 'count' => 6],
            'attributes' => [
                ['id' => 4295, 'complex_id' => 0, 'values' => [['dictionary_value_id' => 0, 'value' => $sizes[$i % 3]]]],
                ['id' => 10096, 'complex_id' => 0, 'values' => [['dictionary_value_id' => 0, 'value' => $i % 6 < 3 ? 'чёрный' : 'белый']]],
            ],
        ];
    }
    return ['result' => $result, 'last_id' => '', 'total' => (string) count($result)];
}

/** POST /v3/product/list: пагинация по last_id (product_id), total_items — всего в кабинете. */
function mz_product_list(array $input): array
{
    $limit = mz_limit($input['limit'] ?? null, 1000, 1, 1000);
    $lastId = isset($input['last_id']) && is_scalar($input['last_id']) ? trim((string) $input['last_id']) : '';
    $after = ctype_digit($lastId) ? (int) $lastId : 0;

    $items = [];
    foreach (mz_products() as $product) {
        if ($after > 0 && (int) $product['product_id'] <= $after) {
            continue;
        }
        $items[] = [
            'sku' => $product['sku'],
            'product_id' => $product['product_id'],
            'offer_id' => $product['offer_id'],
            'archived' => false,
            'has_fbo_stocks' => true,
            'has_fbs_stocks' => true,
            'quants' => [],
        ];
    }

    $slice = array_slice($items, 0, $limit);
    $nextLastId = '';
    if (count($slice) < count($items) && $slice) {
        $nextLastId = (string) $slice[count($slice) - 1]['product_id'];
    }
    return ['result' => [
        'items' => $slice,
        'total_items' => count(mz_products()),
        'last_id' => $nextLastId,
    ]];
}

/** POST /v3/product/info/list: выбирает товары по sku, offer_id или product_id. */
function mz_product_info_list(array $input): array
{
    $skus = mz_id_list($input['sku'] ?? null);
    $offers = mz_id_list($input['offer_id'] ?? null);
    $ids = mz_id_list($input['product_id'] ?? null);
    $all = !$skus && !$offers && !$ids;

    $items = [];
    foreach (mz_products() as $product) {
        $match = $all
            || ($skus && in_array((string) $product['sku'], $skus, true))
            || ($offers && in_array((string) $product['offer_id'], $offers, true))
            || ($ids && in_array((string) $product['product_id'], $ids, true));
        if ($match) {
            $items[] = mz_product_info_item($product);
        }
    }
    return ['items' => $items, 'total' => count($items)];
}

/** Элемент ответа POST /v5/product/info/prices. */
function mz_price_item(array $product): array
{
    $price = (float) $product['price'];
    return [
        'product_id' => $product['product_id'],
        'offer_id' => $product['offer_id'],
        'sku' => $product['sku'],
        'price' => [
            'price' => mz_money($price),
            'old_price' => mz_money((float) $product['old_price']),
            'min_price' => mz_money((float) $product['min_price']),
            'marketing_seller_price' => mz_money((float) $product['marketing_seller_price']),
            'net_price' => 0,
            'vat' => 0,
            'currency_code' => 'RUB',
        ],
        'acquiring' => 1.5,
        'commissions' => [
            'sales_percent_fbo' => (float) $product['commission_fbo'],
            'sales_percent_fbs' => (float) $product['commission_fbs'],
            'sales_percent_rfbs' => (float) $product['commission_rfbs'],
            'sales_percent_fbp' => (float) $product['commission_fbp'],
            'fbo_deliv_to_customer_amount' => (float) $product['last_mile_fbo'],
            'fbo_direct_flow_trans_min_amount' => round((float) $product['direct_flow_fbo'] * 0.8, 2),
            'fbo_direct_flow_trans_max_amount' => (float) $product['direct_flow_fbo'],
            'fbo_return_flow_amount' => (float) $product['return_flow_fbo'],
            'fbs_deliv_to_customer_amount' => (float) $product['last_mile_fbs'],
            'fbs_direct_flow_trans_min_amount' => round((float) $product['direct_flow_fbs'] * 0.8, 2),
            'fbs_direct_flow_trans_max_amount' => (float) $product['direct_flow_fbs'],
            'fbs_first_mile_max_amount' => (float) $product['first_mile_fbs'],
            'fbs_return_flow_amount' => (float) $product['return_flow_fbs'],
        ],
        'price_indexes' => [
            'color_index' => 'GREEN',
            'ozon_index_data' => [
                'min_price' => mz_money(round($price * 0.95, 2)),
                'currency' => 'RUB',
                'price_index_value' => 0.95,
            ],
        ],
    ];
}

/** POST /v5/product/info/prices: постранично (cursor — смещение), total — всего товаров. */
function mz_prices_list(array $input): array
{
    $limit = mz_limit($input['limit'] ?? null, 1000, 1, 1000);
    $cursor = is_scalar($input['cursor'] ?? null) ? trim((string) $input['cursor']) : '';
    $offset = ctype_digit($cursor) ? (int) $cursor : 0;

    $items = [];
    foreach (mz_products() as $product) {
        $items[] = mz_price_item($product);
    }
    $slice = array_slice($items, $offset, $limit);
    $nextCursor = ($offset + count($slice) < count($items)) ? (string) ($offset + count($slice)) : '';
    return ['items' => $slice, 'cursor' => $nextCursor, 'total' => count($items)];
}

/** Элемент ответа POST /v4/product/info/stocks. */
function mz_stock_item(array $product): array
{
    return [
        'product_id' => $product['product_id'],
        'offer_id' => $product['offer_id'],
        'sku' => $product['sku'],
        'stocks' => [
            ['type' => 'fbo', 'present' => (int) $product['stock_fbo'], 'reserved' => 10, 'sku' => $product['sku']],
            ['type' => 'fbs', 'present' => (int) $product['stock_fbs'], 'reserved' => 2, 'sku' => $product['sku']],
        ],
    ];
}

/** POST /v4/product/info/stocks: постранично (cursor — смещение). */
function mz_stocks_list(array $input): array
{
    $limit = mz_limit($input['limit'] ?? null, 1000, 1, 1000);
    $cursor = is_scalar($input['cursor'] ?? null) ? trim((string) $input['cursor']) : '';
    $offset = ctype_digit($cursor) ? (int) $cursor : 0;

    $items = [];
    foreach (mz_products() as $product) {
        $items[] = mz_stock_item($product);
    }
    $slice = array_slice($items, $offset, $limit);
    $nextCursor = ($offset + count($slice) < count($items)) ? (string) ($offset + count($slice)) : '';
    return ['items' => $slice, 'cursor' => $nextCursor];
}

// ========================= Ozon Performance API ============================

/** Проверка токена Performance API: Authorization: Bearer mock-perf-token. */
function mz_perf_authorized(): bool
{
    $authorization = mz_header('authorization');
    if (!preg_match('/^Bearer\s+(\S+)$/i', $authorization, $matches)) {
        return false;
    }
    return $matches[1] === 'mock-perf-token';
}

/** GET /api/client/campaign: две рекламные кампании. */
function mz_perf_campaigns(): array
{
    return ['list' => [
        ['id' => '100', 'title' => 'Трафареты. Поиск', 'state' => 'RUNNING', 'advObjectType' => 'SKU', 'dailyBudget' => '1000'],
        ['id' => '101', 'title' => 'Магниты. Категория', 'state' => 'RUNNING', 'advObjectType' => 'SKU', 'dailyBudget' => '1500'],
    ]];
}

/** POST /api/client/statistics/products/sku: расход и продажи по дням, кампаниям и SKU. */
function mz_perf_products_sku(array $input): array
{
    $campaignIds = [];
    foreach (mz_id_list($input['campaignIds'] ?? null) as $campaignId) {
        $campaignIds[] = $campaignId;
    }
    if (!$campaignIds) {
        $campaignIds = ['100', '101'];
    }
    $from = mz_ts($input['dateFrom'] ?? null) ?? ((int) strtotime('today') - 6 * 86400);
    $to = mz_ts($input['dateTo'] ?? null) ?? time();
    if ($to < $from) {
        $swap = $from;
        $from = $to;
        $to = $swap;
    }

    // Как в Ozon: период — только сегодня или вчера
    if ($from < (int) strtotime('yesterday')) {
        mz_fail(400, 'date range must contain only today or yesterday (' . date('d.m.Y H:i') . ')', 3);
    }
    $catalog = array_slice(mz_products(), 0, 6);
    $rows = [];
    $day = (int) strtotime(date('Y-m-d', $from));
    $guard = 0;
    while ($day <= $to && $guard < 31) {
        $guard++;
        foreach ($campaignIds as $campaignId) {
            foreach ($catalog as $product) {
                $rng = new MzRng(mz_hash('perf-sku:' . $campaignId . ':' . date('Y-m-d', $day) . ':' . $product['sku']));
                $views = $rng->between(200, 1500);
                $clicks = $rng->between(5, 60);
                $orders = $rng->between(0, 6);
                $expense = $rng->money(20, 400);
                $sales = round($orders * (float) $product['price'], 2);
                $rows[] = [
                    'date' => date('Y-m-d', $day),
                    'campaignId' => $campaignId,
                    'sku' => (int) $product['sku'],
                    'expense' => mz_money($expense),
                    'clicks' => (string) $clicks,
                    'orders' => (string) $orders,
                    'modelSales' => mz_money($sales),
                    'views' => (string) $views,
                    'drr' => $sales > 0 ? round($expense / $sales, 4) : 0.0,
                    'avgCpc' => $clicks > 0 ? mz_money($expense / $clicks) : '0.00',
                    'ctr' => $views > 0 ? round($clicks / $views, 4) : 0.0,
                ];
            }
        }
        $day += 86400;
    }
    return ['rows' => $rows];
}

/** GET /api/client/statistics/daily: дневная статистика по кампаниям. */
function mz_perf_daily(array $query): array
{
    $from = mz_ts($query['dateFrom'] ?? null) ?? ((int) strtotime('today') - 6 * 86400);
    $to = mz_ts($query['dateTo'] ?? null) ?? time();
    $campaignIds = ['100', '101'];
    if (isset($query['campaignIds']) && is_string($query['campaignIds']) && trim($query['campaignIds']) !== '') {
        $parsed = array_values(array_filter(array_map('trim', explode(',', $query['campaignIds']))));
        if ($parsed) {
            $campaignIds = $parsed;
        }
    }

    $rows = [];
    $day = (int) strtotime(date('Y-m-d', $from));
    $guard = 0;
    while ($day <= $to && $guard < 31) {
        $guard++;
        foreach ($campaignIds as $campaignId) {
            $rng = new MzRng(mz_hash('perf-daily:' . $campaignId . ':' . date('Y-m-d', $day)));
            $views = $rng->between(1000, 12000);
            $clicks = $rng->between(30, 300);
            $rows[] = [
                'date' => date('Y-m-d', $day),
                'campaignId' => $campaignId,
                'views' => (string) $views,
                'clicks' => (string) $clicks,
                'ctr' => $views > 0 ? round($clicks / $views, 4) : 0.0,
                'expense' => mz_money($rng->money(200, 2500)),
                'orders' => (string) $rng->between(0, 25),
                'sales' => mz_money($rng->money(0, 20000)),
            ];
        }
        $day += 86400;
    }
    return ['rows' => $rows];
}

/** Маршрутизация Performance API (авторизация своя, без Client-Id/Api-Key). */
function mz_perf_route(string $method, string $path): never
{
    if ($path === '/api/client/token') {
        mz_method($method, ['GET', 'POST']);
        $input = mz_json_input();
        $clientId = isset($input['client_id']) && is_scalar($input['client_id'])
            ? trim((string) $input['client_id'])
            : trim((string) ($_POST['client_id'] ?? ''));
        $clientSecret = isset($input['client_secret']) && is_scalar($input['client_secret'])
            ? trim((string) $input['client_secret'])
            : trim((string) ($_POST['client_secret'] ?? ''));
        if ($clientId === '' || $clientSecret === '') {
            mz_out(['error' => 'invalid_client', 'error_description' => 'client_id и client_secret обязательны'], 400);
        }
        mz_out([
            'access_token' => 'mock-perf-token',
            'expires_in' => 1800,
            'token_type' => 'Bearer',
            'scope' => 'campaigns',
        ]);
    }

    if (!mz_perf_authorized()) {
        mz_unauthorized();
    }

    switch ($path) {
        case '/api/client/campaign':
            mz_method($method, ['GET', 'POST']);
            mz_out(mz_perf_campaigns());

        case '/api/client/statistics/products/sku':
            mz_method($method, ['GET', 'POST']);
            mz_out(mz_perf_products_sku(mz_json_input()));

        case '/api/client/statistics/daily':
            mz_method($method, ['GET']);
            mz_out(mz_perf_daily($_GET));
    }
    mz_not_found();
}

// ================================= router ==================================
//
// Маршрут определяется по $_SERVER['REQUEST_URI'] и методу запроса.
// Служебные и Performance-адреса обрабатываются до проверки ключей Seller API.

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
if ($path !== '/') {
    $path = rtrim($path, '/');
    if ($path === '') {
        $path = '/';
    }
}

// --- здоровье мока (без авторизации)
if ($path === '/__health') {
    mz_method($method, ['GET']);
    mz_out(mz_health());
}

// --- Ozon Performance API (своя авторизация)
if (str_starts_with($path, '/api/client/')) {
    mz_perf_route($method, $path);
}

// --- дальше только Seller API: нужны Client-Id и Api-Key
mz_require_seller();

switch ($path) {
    // кабинет
    case '/v1/seller/info':
        mz_method($method, ['POST', 'GET']);
        mz_out(mz_seller_info());

    case '/v1/roles':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_roles());

    // отправления
    case '/v4/posting/fbs/list':
    case '/v3/posting/fbo/list':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_postings_list($path === '/v3/posting/fbo/list', mz_json_input()));

    case '/v3/posting/fbs/get':
    case '/v3/posting/fbo/get':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_posting_get($path === '/v3/posting/fbo/get', mz_json_input()));

    // возвраты
    case '/v1/returns/list':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_returns_list(mz_json_input()));

    // товары, цены, остатки
    case '/v3/product/list':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_product_list(mz_json_input()));

    case '/v3/product/info/list':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_product_info_list(mz_json_input()));

    case '/v4/product/info/attributes':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_product_attributes(mz_json_input()));

    case '/v5/product/info/prices':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_prices_list(mz_json_input()));

    case '/v4/product/info/stocks':
    case '/v3/product/info/stocks':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_stocks_list(mz_json_input()));

    // финансы
    case '/v1/finance/accrual/types':
        mz_method($method, ['POST', 'GET']);
        mz_out(['accrual_types' => mz_accrual_types()]);

    case '/v1/finance/accrual/by-day':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_accruals_by_day(mz_json_input()));

    case '/v2/finance/realization':
        mz_method($method, ['GET', 'POST']);
        $realizationInput = mz_json_input();
        mz_out(mz_realization(
            isset($realizationInput['year']) && is_numeric($realizationInput['year']) ? (int) $realizationInput['year'] : (int) date('Y'),
            isset($realizationInput['month']) && is_numeric($realizationInput['month']) ? (int) $realizationInput['month'] : (int) date('n')
        ));

    case '/v3/finance/transaction/list':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_transactions(mz_json_input()));

    // отчёты
    case '/v1/report/list':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_report_list());

    case '/v1/report/info':
        mz_method($method, ['GET', 'POST']);
        mz_out(mz_report_info(mz_json_input()));
}

mz_not_found();
