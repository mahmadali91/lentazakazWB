<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Отправления Ozon: запись из API и выборки для ленты.
 *
 * Одно отправление (posting) содержит несколько товаров; статусы Ozon:
 * awaiting_packaging → awaiting_deliver → delivering → delivered, отмена — cancelled, возврат — returned.
 */
final class OzonPostings
{
    public const STATUSES = ['awaiting_packaging', 'awaiting_deliver', 'delivering', 'delivered', 'cancelled', 'returned'];
    public const SCHEMES = ['FBO', 'FBS', 'RFBS', 'FBP', 'CROSSBORDER', 'FBOECONOMY', 'FBSECONOMY'];

    /** @var array<int,float>|null пересчёт сумм в рубли по курсу ЦБ (ключ — store_id) */
    public static ?array $fx = null;

    private static function px(string $col, string $storeCol = 'p.store_id'): string
    {
        if (!self::$fx) {
            return $col;
        }
        $case = '';
        foreach (self::$fx as $id => $rate) {
            $case .= ' WHEN ' . (int) $id . ' THEN ' . sprintf('%.8F', $rate);
        }
        return "($col * CASE $storeCol$case ELSE 1 END)";
    }

    private static function f(int $storeId): float
    {
        return self::$fx[$storeId] ?? 1.0;
    }

    /**
     * Запись отправления из FBS/FBO API.
     * @return int 1 — новое, 2 — обновлено, 0 — без изменений
     */
    public static function upsert(int $storeId, array $o, string $scheme, bool $silent): int
    {
        $number = (string) ($o['posting_number'] ?? '');
        if ($number === '') {
            return 0;
        }
        $a = is_array($o['analytics_data'] ?? null) ? $o['analytics_data'] : [];
        $status = (string) ($o['status'] ?? 'awaiting_packaging');
        $created = oz_time((string) ($o['created_at'] ?? '')) ?? now();
        $statusAt = oz_time((string) ($o['delivering_date'] ?? $o['in_process_at'] ?? '')) ?? $created;
        $products = is_array($o['products'] ?? null) ? $o['products'] : [];
        $total = 0.0;
        $qty = 0;
        $currency = null;
        foreach ($products as $pr) {
            // FBO отдаёт price объектом {amount, currency}, FBS — числом или объектом
            $raw = $pr['price'] ?? 0;
            $p = is_array($raw) ? (float) ($raw['amount'] ?? 0) : (float) $raw;
            $q = (int) ($pr['quantity'] ?? 1);
            $total += $p * $q;
            $qty += $q;
            $currency ??= is_array($raw)
                ? (isset($raw['currency']) ? (string) $raw['currency'] : null)
                : (isset($pr['currency_code']) ? (string) $pr['currency_code'] : null);
        }
        $currency = strtoupper((string) ($a['currency_code'] ?? $currency ?? ''));
        $cancel = is_array($o['cancellation'] ?? null) ? $o['cancellation'] : [];
        $shipment = oz_time((string) ($o['shipment_date'] ?? '')) ?? null;
        $delivering = oz_time((string) ($o['delivering_date'] ?? '')) ?? null;
        $wh = (string) ($a['warehouse'] ?? '');
        $deliveryType = (string) ($a['delivery_type'] ?? (is_array($o['delivery_method'] ?? null) ? ($o['delivery_method']['name'] ?? '') : ''));
        [$isB2b, $isPremium, $isExpress] = [!empty($a['is_legal']) ? 1 : 0, !empty($a['is_premium']) ? 1 : 0, !empty($o['is_express']) ? 1 : 0];

        $existing = DB::one('SELECT id, status, notified_status FROM oz_postings WHERE store_id = ? AND posting_number = ?', [$storeId, $number]);
        if ($existing) {
            DB::exec('UPDATE oz_postings SET order_number = COALESCE(?, order_number), order_id = COALESCE(?, order_id), scheme = ?, status = ?, substatus = ?,
                    cancel_reason = COALESCE(?, cancel_reason), currency = COALESCE(?, currency), in_process_at = COALESCE(?, in_process_at),
                    shipment_date = COALESCE(?, shipment_date), delivering_date = COALESCE(?, delivering_date),
                    status_at = IF(status <> ?, ?, status_at), warehouse = COALESCE(NULLIF(?, \'\'), warehouse),
                    delivery_type = COALESCE(NULLIF(?, \'\'), delivery_type), city = COALESCE(NULLIF(?, \'\'), city),
                    region = COALESCE(NULLIF(?, \'\'), region), is_b2b = ?, is_premium = ?, is_express = ?,
                    total_price = ?, items_count = ?
                WHERE id = ?', [
                $o['order_number'] ?? null, $o['order_id'] ?? null, $scheme, $status, $o['substatus'] ?? null,
                $cancel['cancel_reason'] ?? null, $currency !== '' ? $currency : null, oz_time((string) ($o['in_process_at'] ?? '')),
                $shipment, $delivering, $status, $statusAt,
                $wh, $deliveryType, $a['city'] ?? null, $a['region'] ?? null, $isB2b, $isPremium, $isExpress,
                round($total, 2), $qty, $existing['id'],
            ]);
            self::items((int) $existing['id'], $storeId, $products);
            return 2;
        }
        $id = DB::insert('oz_postings', [
            'store_id' => $storeId, 'posting_number' => $number, 'order_number' => $o['order_number'] ?? null, 'order_id' => $o['order_id'] ?? null,
            'scheme' => $scheme, 'status' => $status, 'substatus' => $o['substatus'] ?? null, 'cancel_reason' => $cancel['cancel_reason'] ?? null,
            'currency' => $currency !== '' ? $currency : null, 'created_at' => $created, 'in_process_at' => oz_time((string) ($o['in_process_at'] ?? '')),
            'shipment_date' => $shipment, 'delivering_date' => $delivering, 'status_at' => $statusAt, 'warehouse' => $wh !== '' ? $wh : null,
            'delivery_type' => $deliveryType !== '' ? $deliveryType : null, 'city' => $a['city'] ?? null, 'region' => $a['region'] ?? null,
            'is_b2b' => $isB2b, 'is_premium' => $isPremium, 'is_express' => $isExpress, 'total_price' => round($total, 2), 'items_count' => $qty,
            'first_seen_at' => now(), 'notified_status' => $silent ? $status : null,
        ]);
        self::items($id, $storeId, $products);
        return 1;
    }

    /** Товары отправления: вставляем/обновляем, лишние строки этого отправления удаляем. */
    private static function items(int $postingId, int $storeId, array $products): void
    {
        $seen = [];
        foreach ($products as $pr) {
            $sku = (int) ($pr['sku'] ?? 0);
            if ($sku <= 0) {
                continue;
            }
            $seen[] = $sku;
            DB::exec('INSERT INTO oz_posting_items (store_id, posting_id, sku, offer_id, name, quantity, price, currency)
                VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE offer_id = COALESCE(VALUES(offer_id), offer_id), name = COALESCE(VALUES(name), name),
                quantity = VALUES(quantity), price = VALUES(price), currency = VALUES(currency)', [
                $storeId, $postingId, $sku, isset($pr['offer_id']) ? mb_substr((string) $pr['offer_id'], 0, 120) : null,
                isset($pr['name']) ? mb_substr((string) $pr['name'], 0, 255) : null, max(1, (int) ($pr['quantity'] ?? 1)),
                is_array($pr['price'] ?? null) ? round((float) ($pr['price']['amount'] ?? 0), 2) : (isset($pr['price']) ? round((float) $pr['price'], 2) : null),
                is_array($pr['price'] ?? null)
                    ? (isset($pr['price']['currency']) ? strtoupper((string) $pr['price']['currency']) : null)
                    : (isset($pr['currency_code']) ? strtoupper((string) $pr['currency_code']) : null),
            ]);
            OzonProducts::remember($storeId, $sku, $pr['offer_id'] ?? null, $pr['name'] ?? null);
        }
        if ($seen) {
            $in = implode(',', array_map('intval', $seen));
            DB::exec("DELETE FROM oz_posting_items WHERE store_id = ? AND posting_id = ? AND sku NOT IN ($in)", [$storeId, $postingId]);
        }
    }

    /** Возврат Ozon: помечаем отправление статусом «возврат» (если оно известно). */
    public static function markReturned(int $storeId, string $postingNumber, ?string $at): void
    {
        if ($postingNumber === '') {
            return;
        }
        $p = DB::one('SELECT id, status FROM oz_postings WHERE store_id = ? AND posting_number = ?', [$storeId, $postingNumber]);
        if (!$p || $p['status'] === 'returned') {
            return;
        }
        $when = $at ?: now();
        DB::exec('UPDATE oz_postings SET status = \'returned\', status_at = ?, notified_status = NULL WHERE id = ?', [$when, $p['id']]);
    }

    // ---------------------------------------------------------------- выборки для ленты

    /** @return array{0:string,1:array} */
    public static function buildWhere(array $storeIds, array $f): array
    {
        $where = [];
        $params = [];
        $in = [];
        foreach (array_values($storeIds) as $i => $id) {
            $in[] = ':s' . $i;
            $params['s' . $i] = $id;
        }
        $where[] = $in ? 'p.store_id IN (' . implode(',', $in) . ')' : '1 = 0';
        $dateCol = ($f['date_by'] ?? '') === 'status' ? 'COALESCE(p.status_at, p.created_at)' : 'p.created_at';
        if (!empty($f['from'])) {
            $where[] = "$dateCol >= :from";
            $params['from'] = $f['from'];
        }
        if (!empty($f['to'])) {
            $where[] = "$dateCol <= :to";
            $params['to'] = $f['to'];
        }
        if (!empty($f['status'])) {
            if ($f['status'] === 'created') {
                $where[] = "p.status IN ('awaiting_packaging','awaiting_deliver','awaiting_approve')";
            } elseif ($f['status'] === 'delivered') {
                $where[] = "p.status = 'delivered'";
            } elseif ($f['status'] === 'cancelled') {
                $where[] = "p.status = 'cancelled'";
            } elseif ($f['status'] === 'returned') {
                $where[] = "p.status = 'returned'";
            } elseif (in_array($f['status'], self::STATUSES, true)) {
                $where[] = 'p.status = :status';
                $params['status'] = $f['status'];
            }
        }
        if (!empty($f['scheme'])) {
            if ($f['scheme'] === 'SELLER') {
                $where[] = "p.scheme IN ('FBS','RFBS','FBP','CROSSBORDER','FBSECONOMY')";
            } elseif (in_array($f['scheme'], self::SCHEMES, true)) {
                $where[] = 'p.scheme = :scheme';
                $params['scheme'] = $f['scheme'];
            }
        }
        if (!empty($f['q'])) {
            $q = (string) $f['q'];
            $like = '%' . $q . '%';
            if (ctype_digit($q) && strlen($q) >= 6) {
                $where[] = '(p.posting_number LIKE :ql OR p.order_number LIKE :ql2 OR EXISTS (SELECT 1 FROM oz_posting_items pi WHERE pi.posting_id = p.id AND (pi.sku = :qsku OR pi.offer_id = :qoff)))';
                $params += ['ql' => $like, 'ql2' => $like, 'qsku' => (int) $q, 'qoff' => $q];
            } else {
                $where[] = '(p.posting_number LIKE :ql OR p.order_number LIKE :ql2 OR p.city LIKE :ql3
                    OR EXISTS (SELECT 1 FROM oz_posting_items pi WHERE pi.posting_id = p.id AND (pi.offer_id LIKE :ql4 OR pi.name LIKE :ql5)))';
                $params += ['ql' => $like, 'ql2' => $like, 'ql3' => $like, 'ql4' => $like, 'ql5' => $like];
            }
        }
        return [implode(' AND ', $where), $params];
    }

    private const SELECT = 'SELECT p.*, s.name AS store_name, s.currency AS store_currency,
            (SELECT pi.sku FROM oz_posting_items pi WHERE pi.posting_id = p.id ORDER BY pi.price DESC LIMIT 1) AS first_sku,
            (SELECT pi.name FROM oz_posting_items pi WHERE pi.posting_id = p.id ORDER BY pi.price DESC LIMIT 1) AS first_name,
            (SELECT pi.offer_id FROM oz_posting_items pi WHERE pi.posting_id = p.id ORDER BY pi.price DESC LIMIT 1) AS first_offer,
            (SELECT COUNT(*) FROM oz_posting_items pi WHERE pi.posting_id = p.id) AS lines_count
        FROM oz_postings p JOIN stores s ON s.id = p.store_id';

    public static function list(array $storeIds, array $f, int $limit = 50, ?int $beforeId = null, ?string $beforeDate = null, ?array $profit = null): array
    {
        [$where, $params] = self::buildWhere($storeIds, $f);
        if ($beforeId !== null && $beforeDate !== null) {
            $where .= ' AND (p.created_at < :bd OR (p.created_at = :bd2 AND p.id < :bid))';
            $params += ['bd' => $beforeDate, 'bd2' => $beforeDate, 'bid' => $beforeId];
        }
        $rows = DB::all(self::SELECT . " WHERE $where ORDER BY p.created_at DESC, p.id DESC LIMIT " . (int) $limit, $params);
        return self::presentMany($rows, $profit);
    }

    public static function changedSince(array $storeIds, array $f, string $since, ?array $profit = null): array
    {
        [$where, $params] = self::buildWhere($storeIds, $f);
        $where .= ' AND p.row_updated_at > :since';
        $params['since'] = $since;
        $rows = DB::all(self::SELECT . " WHERE $where ORDER BY p.created_at DESC LIMIT 200", $params);
        return self::presentMany($rows, $profit);
    }

    public static function all(array $storeIds, array $f, int $max = 50000, ?array $profit = null): \Generator
    {
        [$where, $params] = self::buildWhere($storeIds, $f);
        $stmt = DB::query(self::SELECT . " WHERE $where ORDER BY p.created_at DESC LIMIT " . (int) $max, $params);
        $rows = [];
        while ($row = $stmt->fetch()) {
            $rows[] = $row;
        }
        foreach (self::presentMany($rows, $profit) as $p) {
            yield $p;
        }
    }

    /** KPI: заказы, доставлено, отмены, возвраты, средний чек и прибыль ≈ за период. */
    public static function kpi(array $storeIds, array $f, ?array $profit = null): array
    {
        $f2 = $f;
        unset($f2['status'], $f2['date_by']);
        [$where, $params] = self::buildWhere($storeIds, $f2);
        $r = DB::one("SELECT COUNT(*) AS orders_all,
                SUM(p.status <> 'cancelled') AS orders_count,
                COALESCE(SUM(CASE WHEN p.status <> 'cancelled' THEN " . self::px('p.total_price') . " END),0) AS orders_sum
            FROM oz_postings p WHERE $where", $params) ?? [];
        [$whereS, $paramsS] = self::buildWhere($storeIds, $f2 + ['date_by' => 'status']);
        $s = DB::one("SELECT
                SUM(p.status = 'delivered') AS delivered_count,
                COALESCE(SUM(CASE WHEN p.status = 'delivered' THEN " . self::px('p.total_price') . " END),0) AS delivered_sum,
                SUM(p.status = 'cancelled') AS cancel_count,
                SUM(p.status = 'returned') AS return_count,
                COALESCE(SUM(CASE WHEN p.status = 'returned' THEN " . self::px('p.total_price') . " END),0) AS return_sum
            FROM oz_postings p WHERE $whereS", $paramsS) ?? [];
        $count = (int) ($r['orders_count'] ?? 0);
        $out = [
            'orders'       => $count,
            'orders_sum'   => round((float) ($r['orders_sum'] ?? 0), 2),
            'orders_all'   => (int) ($r['orders_all'] ?? 0),
            'buyout'       => max(0, (int) ($s['delivered_count'] ?? 0) - (int) ($s['return_count'] ?? 0)),
            'buyout_sum'   => round((float) ($s['delivered_sum'] ?? 0) - (float) ($s['return_sum'] ?? 0), 2),
            'buyout_gross' => (int) ($s['delivered_count'] ?? 0),
            'cancel'       => (int) ($s['cancel_count'] ?? 0),
            'returns'      => (int) ($s['return_count'] ?? 0),
            'avg'          => $count ? round((float) $r['orders_sum'] / $count) : 0,
        ];
        if ($profit !== null) {
            $out['profit'] = self::profitTotals($storeIds, $f2, $profit);
            $out['profit']['buyout'] = self::profitTotals($storeIds, $f2 + ['date_by' => 'status', 'status' => 'delivered'], $profit)['orders'];
        }
        return $out;
    }

    /** Суммарная прибыль за период — той же формулой, что в карточке отправления. */
    public static function profitTotals(array $storeIds, array $f, array $profit): array
    {
        [$where, $params] = self::buildWhere($storeIds, $f);
        $rows = DB::all("SELECT p.id, p.store_id, p.scheme, p.status, p.created_at, p.total_price, p.items_count
            FROM oz_postings p WHERE $where", $params);
        $ctx = OzonUnitEcon::context($storeIds, $profit);
        $t = ['orders' => 0.0, 'buyout' => 0.0, 'loss' => 0.0, 'commission' => 0.0, 'logistics' => 0.0, 'no_cost' => 0, 'no_cost_items' => 0];
        $noCost = [];
        foreach ($rows as $p) {
            $items = DB::all("SELECT pi.*, pr.image, pr.cost_price, pr.commission_fbo, pr.commission_fbs, pr.commission_rfbs, pr.commission_fbp,
                    pr.acquiring, pr.direct_flow_fbo, pr.direct_flow_fbs, pr.last_mile_fbo, pr.last_mile_fbs, pr.first_mile_fbs,
                    pr.return_flow_fbo, pr.return_flow_fbs
                FROM oz_posting_items pi LEFT JOIN oz_products pr ON pr.store_id = pi.store_id AND pr.sku = pi.sku
                WHERE pi.store_id = ? AND pi.posting_id = ?", [$p['store_id'], $p['id']]);
            foreach ($items as $it) {
                $b = OzonUnitEcon::item($p, $it, $ctx, $profit);
                if ($b === null) {
                    continue;
                }
                if ($b['profit'] === null) {
                    $t['no_cost']++;
                    $noCost[$p['store_id'] . '_' . $it['sku']] = true;
                    continue;
                }
                if (in_array($p['status'], ['cancelled'], true)) {
                    $t['loss'] += max(0.0, -$b['profit']);
                    continue;
                }
                $t['orders'] += $b['profit'];
                $t['commission'] += $b['commission'];
                $t['logistics'] += $b['logistics'];
            }
        }
        $t['orders'] = round($t['orders'] - $t['loss']);
        $t['no_cost_items'] = count($noCost);
        foreach (['buyout', 'loss', 'commission', 'logistics'] as $k) {
            $t[$k] = round($t[$k]);
        }
        return $t;
    }

    /** Данные для графика: по часам (период ≤ 2 суток) или по дням. */
    public static function chart(array $storeIds, array $f): array
    {
        $f2 = $f;
        unset($f2['status']);
        [$where, $params] = self::buildWhere($storeIds, $f2);
        $from = strtotime((string) ($f['from'] ?? date('Y-m-d')));
        $to = strtotime((string) ($f['to'] ?? now()));
        $hourly = ($to - $from) <= 2 * 86400;
        $fmt = $hourly ? '%Y-%m-%d %H:00' : '%Y-%m-%d';
        $rows = DB::all("SELECT DATE_FORMAT(p.created_at, '$fmt') AS bucket, COUNT(*) AS cnt,
                COALESCE(SUM(" . self::px('p.total_price') . "),0) AS total
            FROM oz_postings p WHERE $where GROUP BY bucket ORDER BY bucket", $params);
        $map = [];
        foreach ($rows as $r) {
            $map[$r['bucket']] = ['count' => (int) $r['cnt'], 'sum' => (float) $r['total']];
        }
        $out = [];
        $step = $hourly ? 3600 : 86400;
        $start = $hourly ? strtotime(date('Y-m-d H:00:00', $from)) : strtotime(date('Y-m-d', $from));
        $end = min($to, time());
        for ($t = $start; $t <= $end && count($out) < 100; $t += $step) {
            $key = $hourly ? date('Y-m-d H:00', $t) : date('Y-m-d', $t);
            $out[] = ['label' => $hourly ? date('H:00', $t) : date('d.m', $t), 'count' => $map[$key]['count'] ?? 0, 'sum' => $map[$key]['sum'] ?? 0];
        }
        return ['hourly' => $hourly, 'points' => $out];
    }

    /** Топ товаров по количеству заказов за период. */
    public static function topProducts(array $storeIds, array $f, int $limit = 5): array
    {
        $f2 = $f;
        unset($f2['status']);
        [$where, $params] = self::buildWhere($storeIds, $f2);
        $rows = DB::all("SELECT pi.sku, MAX(pr.name) AS name, MAX(pi.offer_id) AS offer_id, MAX(pr.image) AS image,
                SUM(pi.quantity) AS cnt, COALESCE(SUM(pi.price * pi.quantity),0) AS total
            FROM oz_postings p JOIN oz_posting_items pi ON pi.posting_id = p.id
            LEFT JOIN oz_products pr ON pr.store_id = pi.store_id AND pr.sku = pi.sku
            WHERE $where AND p.status <> 'cancelled'
            GROUP BY pi.sku ORDER BY cnt DESC LIMIT " . (int) $limit, $params);
        return array_map(static fn($r) => [
            'sku' => (int) $r['sku'], 'nm_id' => (int) $r['sku'], 'title' => $r['name'], 'article' => $r['offer_id'],
            'photo' => $r['image'], 'cnt' => (int) $r['cnt'], 'total' => (float) $r['total'],
        ], $rows);
    }

    /** Приводит строки к виду для фронтенда, подтягивая товары отправлений. */
    private static function presentMany(array $rows, ?array $profit): array
    {
        if (!$rows) {
            return [];
        }
        $ids = array_map(static fn($r) => (int) $r['id'], $rows);
        $in = implode(',', $ids);
        $items = [];
        foreach (DB::all("SELECT pi.*, pr.image, pr.cost_price, pr.commission_fbo, pr.commission_fbs, pr.commission_rfbs, pr.commission_fbp,
                pr.acquiring, pr.direct_flow_fbo, pr.direct_flow_fbs, pr.last_mile_fbo, pr.last_mile_fbs, pr.first_mile_fbs,
                pr.return_flow_fbo, pr.return_flow_fbs
            FROM oz_posting_items pi LEFT JOIN oz_products pr ON pr.store_id = pi.store_id AND pr.sku = pi.sku
            WHERE pi.posting_id IN ($in)") as $it) {
            $items[(int) $it['posting_id']][] = $it;
        }
        $ctx = $profit !== null ? OzonUnitEcon::context(array_values(array_unique(array_map(static fn($r) => (int) $r['store_id'], $rows))), $profit) : [];
        return array_map(static fn($r) => self::present($r, $items[(int) $r['id']] ?? [], $profit, $ctx), $rows);
    }

    private static function present(array $p, array $items, ?array $profit, array $ctx): array
    {
        $k = self::f((int) $p['store_id']);
        $calc = null;
        $postingProfit = null;
        $noCost = false;
        $itemOut = [];
        foreach ($items as $it) {
            $b = $profit !== null && $ctx ? OzonUnitEcon::item($p, $it, $ctx, $profit) : null;
            if ($b) {
                $calc ??= $b;
                if ($b['profit'] === null) {
                    $noCost = true;
                } else {
                    $postingProfit = ($postingProfit ?? 0) + $b['profit'];
                }
            }
            $itemOut[] = [
                'sku'     => (int) $it['sku'],
                'offer'   => $it['offer_id'],
                'name'    => $it['name'],
                'qty'     => (int) $it['quantity'],
                'price'   => $it['price'] !== null ? round((float) $it['price'] * $k, 2) : null,
                'image'   => $it['image'],
                'cost'    => $it['cost_price'] !== null ? round((float) $it['cost_price'] * $k, 2) : null,
                'profit'  => $b['profit'] !== null ? round($b['profit'] * $k, 2) : null,
            ];
        }
        if ($postingProfit !== null) {
            $postingProfit = round($postingProfit * $k, 2);
        }
        if ($calc && $k !== 1.0) {
            foreach (['price', 'commission', 'acquiring', 'logistics', 'tax', 'vat', 'other', 'cost', 'profit'] as $key) {
                if (isset($calc[$key]) && $calc[$key] !== null) {
                    $calc[$key] = round($calc[$key] * $k, 2);
                }
            }
        }
        $title = (string) ($p['first_name'] ?? '');
        $lines = (int) ($p['lines_count'] ?? count($items));
        if ($lines > 1) {
            $title = ($title !== '' ? $title : 'Товар') . ' + ещё ' . ($lines - 1);
        }
        if ($title === '') {
            $title = 'Отправление ' . $p['posting_number'];
        }
        return [
            'id' => (int) $p['id'],
            'srid' => $p['posting_number'],
            'posting_number' => $p['posting_number'],
            'order_number' => $p['order_number'],
            'store' => $p['store_name'],
            'store_id' => (int) $p['store_id'],
            'scheme' => $p['scheme'],
            'scheme_label' => oz_scheme_label($p['scheme']),
            'status' => $p['status'],
            'status_label' => oz_status_label($p['status']),
            'substatus' => $p['substatus'],
            'cancel_type' => $p['cancel_reason'],
            'nm_id' => $p['first_sku'] !== null ? (int) $p['first_sku'] : null,
            'article' => $p['first_offer'],
            'title' => $title,
            'brand' => null,
            'subject' => null,
            'size' => null,
            'photo' => $items[0]['image'] ?? null,
            'warehouse' => $p['warehouse'],
            'city' => $p['city'] ?: $p['region'],
            'district' => $p['region'],
            'delivery_type' => $p['delivery_type'],
            'price' => $p['total_price'] !== null ? round((float) $p['total_price'] * $k, 2) : null,
            'finished_price' => null,
            'spp' => null,
            'is_b2b' => (bool) (int) $p['is_b2b'],
            'is_premium' => (bool) (int) $p['is_premium'],
            'items_count' => (int) $p['items_count'],
            'items' => $itemOut,
            'created_at' => $p['created_at'],
            'created_iso' => date('c', strtotime($p['created_at'])),
            'status_at' => $p['status_at'],
            'status_iso' => $p['status_at'] ? date('c', strtotime($p['status_at'])) : null,
            'updated' => $p['row_updated_at'],
            'cur' => self::$fx ? '₽' : currency_sign((string) ($p['store_currency'] ?? '') ?: 'RUB'),
            'cost' => $calc['cost'] ?? null,
            'profit' => $postingProfit,
            'calc' => $calc,
            'no_cost' => $noCost,
            'stock' => null,
        ];
    }
}
