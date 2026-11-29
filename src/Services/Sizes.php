<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Размеры товара (баркоды) и себестоимость по размеру.
 * Себестоимость товара (products.cost_price) — «для всех размеров»; если у размера задана своя — она важнее.
 * Список размеров собирается из отчётов реализации WB и заказов.
 */
final class Sizes
{
    /** Размеры из строк отчёта WB (после загрузки отчёта или файла). */
    public static function fromReport(int $storeId, int $reportId): void
    {
        DB::exec("INSERT IGNORE INTO product_sizes (store_id, barcode, nm_id, ts_name, updated_at)
            SELECT store_id, barcode, MAX(nm_id), LEFT(MAX(ts_name), 60), NOW() FROM wb_report_rows
            WHERE store_id = ? AND report_id = ? AND barcode IS NOT NULL AND barcode <> '' AND nm_id IS NOT NULL GROUP BY store_id, barcode", [$storeId, $reportId]);
    }

    /** Размер из заказа. */
    public static function fromOrder(int $storeId, ?string $barcode, ?int $nmId, ?string $size): void
    {
        $barcode = trim((string) $barcode);
        if ($barcode === '' || !$nmId) {
            return;
        }
        DB::exec('INSERT INTO product_sizes (store_id, barcode, nm_id, ts_name, updated_at) VALUES (?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE ts_name = COALESCE(ts_name, VALUES(ts_name))',
            [$storeId, mb_substr($barcode, 0, 64), $nmId, $size !== null && $size !== '' ? mb_substr($size, 0, 60) : null]);
    }

    /** Размеры из карточки товара (Контент): все баркоды, даже без продаж; название размера из карточки важнее. */
    public static function fromCard(int $storeId, array $card): void
    {
        $nm = (int) ($card['nmID'] ?? 0);
        foreach ((array) ($card['sizes'] ?? []) as $sz) {
            $name = trim((string) ($sz['techSize'] ?? '')) ?: trim((string) ($sz['wbSize'] ?? ''));
            foreach ((array) ($sz['skus'] ?? []) as $sku) {
                $sku = trim((string) $sku);
                if ($sku === '' || !$nm) {
                    continue;
                }
                DB::exec('INSERT INTO product_sizes (store_id, barcode, nm_id, ts_name, updated_at) VALUES (?, ?, ?, ?, NOW())
                    ON DUPLICATE KEY UPDATE nm_id = VALUES(nm_id), ts_name = COALESCE(VALUES(ts_name), ts_name)',
                    [$storeId, mb_substr($sku, 0, 64), $nm, $name !== '' && $name !== '0' ? mb_substr($name, 0, 60) : null]);
            }
        }
    }

    /** Себестоимость по размерам: "store:barcode" => цена. */
    public static function costs(string $storeIn): array
    {
        $out = [];
        foreach (DB::all("SELECT store_id, barcode, cost_price FROM product_sizes WHERE store_id IN ($storeIn) AND cost_price IS NOT NULL") as $r) {
            $out[$r['store_id'] . ':' . $r['barcode']] = (float) $r['cost_price'];
        }
        return $out;
    }

    /**
     * Размеры товаров для формы себестоимости: "store:nm" => [[barcode, ts_name, cost_price], ...].
     * Размеры сортируются как в WB: по числу, затем по названию.
     */
    public static function forProducts(array $storeIds): array
    {
        if (!$storeIds) {
            return [];
        }
        $in = implode(',', array_map('intval', $storeIds));
        $by = [];
        foreach (DB::all("SELECT store_id, nm_id, barcode, ts_name, cost_price FROM product_sizes WHERE store_id IN ($in)") as $r) {
            $by[$r['store_id'] . ':' . $r['nm_id']][] = $r;
        }
        foreach ($by as &$list) {
            usort($list, static fn($a, $b) => self::sizeKey((string) $a['ts_name']) <=> self::sizeKey((string) $b['ts_name']) ?: strcmp((string) $a['barcode'], (string) $b['barcode']));
        }
        return $by;
    }

    private static function sizeKey(string $ts): array
    {
        $order = ['XXS' => 1, 'XS' => 2, 'S' => 3, 'M' => 4, 'L' => 5, 'XL' => 6, 'XXL' => 7, '2XL' => 7, 'XXXL' => 8, '3XL' => 8, '4XL' => 9, '5XL' => 10];
        $u = mb_strtoupper(trim($ts));
        if (isset($order[$u])) {
            return [0, $order[$u], ''];
        }
        return is_numeric(str_replace(',', '.', $u)) ? [1, (float) str_replace(',', '.', $u), ''] : [2, 0, $u];
    }

    /** Сохранить себестоимость размеров из формы: scost["store_barcode"] (пусто — как у товара). */
    public static function save(array $input, array $allowedStores): int
    {
        $n = 0;
        foreach ($input as $key => $v) {
            if (!preg_match('/^(\d+)_(.{1,64})$/u', (string) $key, $m) || !in_array((int) $m[1], $allowedStores, true)) {
                continue;
            }
            $v = str_replace([' ', "\u{A0}", ','], ['', '', '.'], trim((string) $v));
            $cost = $v === '' || !is_numeric($v) ? null : max(0.0, round((float) $v, 2));
            $n += DB::exec('UPDATE product_sizes SET cost_price = ?, updated_at = NOW() WHERE store_id = ? AND barcode = ? AND NOT (cost_price <=> ?)',
                [$cost, (int) $m[1], $m[2], $cost]);
        }
        return $n;
    }
}
