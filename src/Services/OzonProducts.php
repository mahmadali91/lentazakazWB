<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/** Карточки товаров Ozon: SKU, артикул, фото, тарифы и цены Ozon, себестоимость, остатки. */
final class OzonProducts
{
    /** Минимальная запись о товаре (из отправления или начислений), чтобы можно было указать себестоимость. */
    public static function remember(int $storeId, ?int $sku, ?string $offerId, ?string $name = null): void
    {
        if (!$sku) {
            return;
        }
        DB::exec('INSERT INTO oz_products (store_id, sku, offer_id, name, updated_at) VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE offer_id = COALESCE(offer_id, VALUES(offer_id)), name = COALESCE(name, VALUES(name))', [
            $storeId, $sku, $offerId !== null ? mb_substr($offerId, 0, 120) : null,
            $name !== null ? mb_substr($name, 0, 255) : null, now(),
        ]);
    }

    /** Карточка из /v3/product/info/list. */
    public static function upsertInfo(int $storeId, array $item): void
    {
        $sku = (int) ($item['sku'] ?? 0);
        if ($sku <= 0) {
            return;
        }
        $image = null;
        if (!empty($item['primary_image']) && is_string($item['primary_image'])) {
            $image = $item['primary_image'];
        } elseif (!empty($item['images'][0]) && is_string($item['images'][0])) {
            $image = $item['images'][0];
        }
        $volume = null;
        $dims = null;
        $weight = null;
        $d = is_array($item['dimensions'] ?? null) ? $item['dimensions'] : [];
        $l = (float) ($d['length'] ?? 0);
        $w = (float) ($d['width'] ?? 0);
        $h = (float) ($d['height'] ?? 0);
        if ($l > 0 && $w > 0 && $h > 0) {
            // Ozon отдаёт габариты в миллиметрах (иногда в сантиметрах — приводим к литрам по порядку величины)
            $scale = max($l, $w, $h) > 200 ? 1000.0 : 10.0;
            $volume = round($l * $w * $h / $scale / 1000, 3);
            $dims = round($l / ($scale / 10), 1) . '×' . round($w / ($scale / 10), 1) . '×' . round($h / ($scale / 10), 1);
        }
        if (isset($d['weight']) && is_numeric($d['weight'])) {
            $weight = (int) round((float) $d['weight'] * ((float) $d['weight'] < 100 ? 1000 : 1));
        }
        DB::exec('INSERT INTO oz_products (store_id, sku, product_id, offer_id, name, category, brand, image, volume_l, dims, weight_g, updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE product_id = VALUES(product_id), offer_id = COALESCE(VALUES(offer_id), offer_id),
              name = COALESCE(VALUES(name), name), category = COALESCE(VALUES(category), category), brand = COALESCE(VALUES(brand), brand),
              image = COALESCE(VALUES(image), image), volume_l = COALESCE(VALUES(volume_l), volume_l), dims = COALESCE(VALUES(dims), dims),
              weight_g = COALESCE(VALUES(weight_g), weight_g), updated_at = VALUES(updated_at)', [
            $storeId, $sku, (int) ($item['id'] ?? $item['product_id'] ?? 0) ?: null, mb_substr((string) ($item['offer_id'] ?? ''), 0, 120) ?: null,
            mb_substr((string) ($item['name'] ?? ''), 0, 255) ?: null, isset($item['category_id']) ? 'category ' . $item['category_id'] : null,
            mb_substr((string) ($item['brand'] ?? ''), 0, 160) ?: null, $image !== null ? mb_substr($image, 0, 500) : null,
            $volume, $dims, $weight, now(),
        ]);
    }

    /** Кэш соответствий product_id/offer_id → sku для цен: в /v5/product/info/prices поля sku нет. */
    private static array $skuCache = [];

    private static function resolveSku(int $storeId, array $item): int
    {
        $sku = (int) ($item['sku'] ?? 0);
        if ($sku > 0) {
            return $sku;
        }
        if (!isset(self::$skuCache[$storeId])) {
            self::$skuCache[$storeId] = ['pid' => [], 'offer' => []];
            foreach (DB::all('SELECT sku, product_id, offer_id FROM oz_products WHERE store_id = ?', [$storeId]) as $p) {
                if ($p['product_id'] !== null && (int) $p['product_id'] > 0) {
                    self::$skuCache[$storeId]['pid'][(string) (int) $p['product_id']] = (int) $p['sku'];
                }
                if ($p['offer_id'] !== null && $p['offer_id'] !== '') {
                    self::$skuCache[$storeId]['offer'][mb_strtolower((string) $p['offer_id'])] = (int) $p['sku'];
                }
            }
        }
        $pid = isset($item['product_id']) ? (string) (int) $item['product_id'] : '';
        if ($pid !== '' && isset(self::$skuCache[$storeId]['pid'][$pid])) {
            return (int) self::$skuCache[$storeId]['pid'][$pid];
        }
        $offer = isset($item['offer_id']) ? mb_strtolower(trim((string) $item['offer_id'])) : '';
        if ($offer !== '' && isset(self::$skuCache[$storeId]['offer'][$offer])) {
            return (int) self::$skuCache[$storeId]['offer'][$offer];
        }
        return 0;
    }

    /** Цены и тарифы Ozon из /v5/product/info/prices. */
    public static function applyPrice(int $storeId, array $item): void
    {
        $sku = self::resolveSku($storeId, $item);
        if ($sku <= 0) {
            return;
        }
        $price = is_array($item['price'] ?? null) ? $item['price'] : [];
        $c = is_array($item['commissions'] ?? null) ? $item['commissions'] : [];
        $idx = is_array($item['price_indexes'] ?? null) ? $item['price_indexes'] : [];
        $ozonIdx = is_array($idx['ozon_index_data'] ?? null) ? $idx['ozon_index_data'] : [];
        $extIdx = is_array($idx['external_index_data'] ?? null) ? $idx['external_index_data'] : [];
        $num = static fn($v) => is_numeric($v) ? round((float) $v, 2) : null;
        $competitor = $num($ozonIdx['min_price'] ?? null) ?? $num($extIdx['min_price'] ?? null);
        self::remember($storeId, $sku, isset($item['offer_id']) ? (string) $item['offer_id'] : null);
        DB::exec('UPDATE oz_products SET price = ?, old_price = ?, min_price = ?, marketing_price = ?, net_price = ?, vat = ?,
                commission_fbo = ?, commission_fbs = ?, commission_rfbs = ?, commission_fbp = ?, acquiring = ?,
                last_mile_fbo = ?, last_mile_fbs = ?, direct_flow_fbo = ?, direct_flow_fbs = ?,
                return_flow_fbo = ?, return_flow_fbs = ?, first_mile_fbs = ?,
                price_index = ?, competitor_price = ?, updated_at = ?
            WHERE store_id = ? AND sku = ?', [
            $num($price['price'] ?? null), $num($price['old_price'] ?? null), $num($price['min_price'] ?? null),
            $num($price['marketing_seller_price'] ?? null), $num($price['net_price'] ?? null), $num($price['vat'] ?? null),
            $num($c['sales_percent_fbo'] ?? null), $num($c['sales_percent_fbs'] ?? null), $num($c['sales_percent_rfbs'] ?? null),
            $num($c['sales_percent_fbp'] ?? null), $num($item['acquiring'] ?? null),
            $num($c['fbo_deliv_to_customer_amount'] ?? null), $num($c['fbs_deliv_to_customer_amount'] ?? null),
            $num($c['fbo_direct_flow_trans_max_amount'] ?? null), $num($c['fbs_direct_flow_trans_max_amount'] ?? null),
            $num($c['fbo_return_flow_amount'] ?? null), $num($c['fbs_return_flow_amount'] ?? null),
            $num($c['fbs_first_mile_max_amount'] ?? null),
            isset($idx['color_index']) ? mb_substr((string) $idx['color_index'], 0, 16) : null, $competitor, now(),
            $storeId, $sku,
        ]);
    }

    /** Остатки из /v4/product/info/stocks. */
    public static function applyStock(int $storeId, array $item): void
    {
        $sku = (int) ($item['sku'] ?? 0);
        if ($sku <= 0) {
            $stocks = (array) ($item['stocks'] ?? []);
            $sku = (int) ($stocks[0]['sku'] ?? 0);
        }
        if ($sku <= 0) {
            return;
        }
        $fbo = $fbs = $rfbs = 0;
        foreach ((array) ($item['stocks'] ?? []) as $st) {
            $present = max(0, (int) ($st['present'] ?? 0) - (int) ($st['reserved'] ?? 0));
            match (strtolower((string) ($st['type'] ?? ''))) {
                'fbo' => $fbo += $present,
                'rfbs' => $rfbs += $present,
                default => $fbs += $present,
            };
        }
        self::remember($storeId, $sku, isset($item['offer_id']) ? (string) $item['offer_id'] : null);
        DB::exec('UPDATE oz_products SET stock_fbo = ?, stock_fbs = ?, stock_rfbs = ?, stock_total = ?, stock_at = ? WHERE store_id = ? AND sku = ?', [
            $fbo, $fbs, $rfbs, $fbo + $fbs + $rfbs, now(), $storeId, $sku,
        ]);
    }

    public static function cost(int $storeId, int $sku): ?float
    {
        $v = DB::value('SELECT cost_price FROM oz_products WHERE store_id = ? AND sku = ?', [$storeId, $sku]);
        return $v === null ? null : (float) $v;
    }

    /** Сохраняет себестоимость (пачкой) из формы. */
    public static function saveCosts(int $storeId, array $costs): int
    {
        $n = 0;
        foreach ($costs as $sku => $value) {
            $v = str_replace([',', ' '], ['.', ''], trim((string) $value));
            $sku = (int) $sku;
            if ($sku <= 0) {
                continue;
            }
            if ($v === '') {
                DB::exec('UPDATE oz_products SET cost_price = NULL WHERE store_id = ? AND sku = ?', [$storeId, $sku]);
                continue;
            }
            if (!is_numeric($v) || (float) $v < 0) {
                continue;
            }
            $n += DB::exec('UPDATE oz_products SET cost_price = ? WHERE store_id = ? AND sku = ?', [round((float) $v, 2), $storeId, $sku]);
        }
        return $n;
    }

    /**
     * Товары кабинета для страницы «Товары и цены».
     * @return array{rows: array, total: int}
     */
    public static function page(array $storeIds, string $q = '', int $limit = 100, int $offset = 0): array
    {
        if (!$storeIds) {
            return ['rows' => [], 'total' => 0];
        }
        $in = implode(',', array_map('intval', $storeIds));
        $where = "pr.store_id IN ($in)";
        $params = [];
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where .= ' AND (pr.name LIKE ? OR pr.offer_id LIKE ? OR pr.brand LIKE ? OR CAST(pr.sku AS CHAR) = ?)';
            $params = [$like, $like, $like, $q];
        }
        $total = (int) DB::value("SELECT COUNT(*) FROM oz_products pr WHERE $where", $params);
        $rows = DB::all("SELECT pr.*, s.name AS store_name, s.currency AS store_currency,
                (SELECT COALESCE(SUM(pi.quantity),0) FROM oz_posting_items pi JOIN oz_postings p ON p.id = pi.posting_id
                    WHERE pi.store_id = pr.store_id AND pi.sku = pr.sku AND p.created_at >= ? AND p.status <> 'cancelled') AS sold30,
                (SELECT COALESCE(SUM(pi.price * pi.quantity),0) FROM oz_posting_items pi JOIN oz_postings p ON p.id = pi.posting_id
                    WHERE pi.store_id = pr.store_id AND pi.sku = pr.sku AND p.created_at >= ? AND p.status <> 'cancelled') AS revenue30
            FROM oz_products pr JOIN stores s ON s.id = pr.store_id
            WHERE $where ORDER BY COALESCE(pr.price,0) * 0 DESC, pr.name LIMIT " . (int) $limit . ' OFFSET ' . (int) $offset,
            array_merge([date('Y-m-d H:i:s', time() - 30 * 86400), date('Y-m-d H:i:s', time() - 30 * 86400)], $params));
        return ['rows' => $rows, 'total' => $total];
    }

    /** Все товары магазина для расчёта цен под маржу (без пагинации, до 5000). */
    public static function all(array $storeIds, int $max = 5000): array
    {
        if (!$storeIds) {
            return [];
        }
        $in = implode(',', array_map('intval', $storeIds));
        return DB::all("SELECT pr.*, s.name AS store_name, s.currency AS store_currency FROM oz_products pr
            JOIN stores s ON s.id = pr.store_id WHERE pr.store_id IN ($in) ORDER BY pr.name LIMIT " . (int) $max);
    }
}
