<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * «Товары и прибыль» Ozon — как у WB: товар (модель Ozon, объединяющая размеры и цвета) → размеры/варианты
 * (артикул продавца) → SKU (основной и уценённые копии с тем же артикулом).
 *
 * По каждому товару и размеру:
 *  - расчёт на единицу по тарифам Ozon: цена − комиссия − эквайринг − логистика − налог − прочие − себестоимость;
 *  - факт за 30 дней по начислениям Ozon: выручка, все удержания, себестоимость, налог, чистая прибыль.
 */
final class OzonCatalog
{
    public const FACT_DAYS = 30;

    /**
     * @return array{groups: array, total: int, with_cost: int, fact_from: string, fact_to: string}
     */
    public static function build(array $storeIds, array $settings, string $q = '', bool $onlyEmpty = false): array
    {
        $out = ['groups' => [], 'total' => 0, 'with_cost' => 0, 'fact_from' => '', 'fact_to' => ''];
        if (!$storeIds) {
            return $out;
        }
        $in = implode(',', array_map('intval', $storeIds));
        $stores = [];
        foreach (DB::all("SELECT * FROM stores WHERE id IN ($in)") as $s) {
            $stores[(int) $s['id']] = $s;
        }
        $rows = DB::all("SELECT pr.* FROM oz_products pr WHERE pr.store_id IN ($in)");
        $groupCost = [];
        foreach (DB::all("SELECT store_id, grp, cost_price FROM oz_group_costs WHERE store_id IN ($in)") as $g) {
            $groupCost[(int) $g['store_id'] . '|' . $g['grp']] = $g['cost_price'] !== null ? (float) $g['cost_price'] : null;
        }

        // Заказы за 30 дней по SKU и схеме (основная схема — где больше заказов)
        $since = date('Y-m-d H:i:s', strtotime('today') - (self::FACT_DAYS - 1) * 86400);
        $orders = [];
        foreach (DB::all("SELECT pi.store_id, pi.sku, p.scheme, COALESCE(SUM(pi.quantity),0) q, COALESCE(SUM(pi.price * pi.quantity),0) rev
            FROM oz_posting_items pi JOIN oz_postings p ON p.id = pi.posting_id
            WHERE pi.store_id IN ($in) AND p.created_at >= ? AND p.status <> 'cancelled'
            GROUP BY pi.store_id, pi.sku, p.scheme", [$since]) as $r) {
            $k = (int) $r['store_id'] . '|' . (int) $r['sku'];
            $orders[$k] ??= ['q' => 0, 'rev' => 0.0, 'schemes' => []];
            $orders[$k]['q'] += (int) $r['q'];
            $orders[$k]['rev'] += (float) $r['rev'];
            $sch = strtoupper((string) $r['scheme']) === 'FBO' ? 'fbo' : 'fbs';
            $orders[$k]['schemes'][$sch] = ($orders[$k]['schemes'][$sch] ?? 0) + (int) $r['q'];
        }

        // Факт за 30 дней по начислениям (по SKU)
        $factTo = date('Y-m-d');
        $factFrom = date('Y-m-d', strtotime('today') - (self::FACT_DAYS - 1) * 86400);
        $fact = [];
        foreach (OzonFinance::sku($storeIds, $factFrom, $factTo, 'profit', 100000)['rows'] as $f) {
            $fact[(int) ($f['store_id'] ?? 0) . '|' . (int) $f['sku']] = $f;
            $fact['*|' . (int) $f['sku']] = $f;
        }
        $out['fact_from'] = $factFrom;
        $out['fact_to'] = $factTo;

        $groups = [];
        foreach ($rows as $r) {
            $sid = (int) $r['store_id'];
            $grp = (string) ($r['grp'] ?? '') !== '' ? (string) $r['grp'] : OzonProducts::variantKey($r);
            $gk = $sid . '|' . $grp;
            $vk = OzonProducts::variantKey($r);
            $groups[$gk] ??= [
                'key' => $gk, 'store_id' => $sid, 'grp' => $grp, 'store_name' => $stores[$sid]['name'] ?? '',
                'group_cost' => $groupCost[$gk] ?? null, 'variants' => [], 'search' => '',
            ];
            $g = &$groups[$gk];
            $g['variants'][$vk] ??= [
                'key' => $vk, 'offer_id' => $r['offer_id'], 'size' => null, 'color' => null, 'name' => null, 'image' => null,
                'skus' => [], 'main' => null, 'stock_fbo' => null, 'stock_fbs' => null, 'orders30' => 0, 'revenue30' => 0.0,
                'schemes' => [], 'own_cost' => null, 'cost' => null,
            ];
            $v = &$g['variants'][$vk];
            $v['skus'][] = ['sku' => (int) $r['sku'], 'name' => $r['name'], 'discounted' => mb_stripos((string) $r['name'], 'уценен') !== false || mb_stripos((string) $r['name'], 'уценён') !== false];
            // Основной SKU варианта — с ценой Ozon (уценённые копии без цены)
            $isMain = $v['main'] === null || ((float) ($r['price'] ?? 0) > 0 && (float) ($v['main']['price'] ?? 0) <= 0);
            if ($isMain) {
                $v['main'] = $r;
            }
            $v['size'] ??= $r['size_name'];
            $v['color'] ??= $r['color_name'];
            if ($isMain || $v['name'] === null) {
                $v['name'] = $r['name'] ?: $v['name'];
            }
            if ($r['image'] && ($isMain || $v['image'] === null)) {
                $v['image'] = $r['image'];
            }
            if ($r['stock_fbo'] !== null || $r['stock_fbs'] !== null) {
                $v['stock_fbo'] = (int) $v['stock_fbo'] + (int) $r['stock_fbo'];
                $v['stock_fbs'] = (int) $v['stock_fbs'] + (int) $r['stock_fbs'];
            }
            $o = $orders[$sid . '|' . (int) $r['sku']] ?? null;
            if ($o) {
                $v['orders30'] += $o['q'];
                $v['revenue30'] += $o['rev'];
                foreach ($o['schemes'] as $sch => $n) {
                    $v['schemes'][$sch] = ($v['schemes'][$sch] ?? 0) + $n;
                }
            }
            if ($r['own_cost'] !== null) {
                $v['own_cost'] = (float) $r['own_cost'];
            }
            if ($r['cost_price'] !== null && ($isMain || $v['cost'] === null)) {
                $v['cost'] = (float) $r['cost_price'];
            }
            $g['search'] .= ' ' . mb_strtolower($r['name'] . ' ' . $r['offer_id'] . ' ' . $r['brand'] . ' ' . $r['sku']);
            unset($v, $g);
        }

        $qq = mb_strtolower(trim($q));
        $list = [];
        foreach ($groups as $g) {
            if ($qq !== '' && !str_contains($g['search'], $qq)) {
                continue;
            }
            $g = self::finishGroup($g, $stores, $settings, $fact);
            $out['total']++;
            if ($g['has_cost']) {
                $out['with_cost']++;
            }
            if ($onlyEmpty && $g['has_cost']) {
                continue;
            }
            unset($g['search']);
            $list[] = $g;
        }
        usort($list, static fn($a, $b) => [$b['orders30'], $b['stock']] <=> [$a['orders30'], $a['stock']] ?: strcmp((string) $a['name'], (string) $b['name']));
        $out['groups'] = $list;
        return $out;
    }

    /** Итоги группы: варианты, расчёт на единицу, факт за 30 дней. */
    private static function finishGroup(array $g, array $stores, array $settings, array $fact): array
    {
        $store = $stores[$g['store_id']] ?? [];
        $target = (float) ($settings['margin'] ?? 10);
        $variants = [];
        foreach ($g['variants'] as $v) {
            $main = $v['main'];
            $v['price'] = (float) ($main['price'] ?? 0) > 0 ? (float) $main['price'] : null;
            $v['avg_price'] = $v['orders30'] > 0 ? round($v['revenue30'] / $v['orders30'], 2) : null;
            $v['scheme'] = self::scheme($v);
            $v['calc'] = null;
            if ($v['price'] !== null) {
                $p = $main;
                $p['cost_price'] = $v['cost'];
                $case = OzonUnitEcon::priceCases($p, $store, $settings, $target)[$v['scheme']];
                $v['calc'] = $case + ['price' => $v['price'], 'other' => (float) $settings['other'],
                    'tariff' => (float) ($main['commission_fbo'] ?? 0) > 0 || (float) ($main['commission_fbs'] ?? 0) > 0];
            }
            $v['fact'] = self::sumFact(array_column($v['skus'], 'sku'), $g['store_id'], $fact);
            $v['discounted'] = count(array_filter($v['skus'], static fn($s) => $s['discounted']));
            unset($v['main'], $v['schemes'], $v['revenue30']);
            $variants[] = $v;
        }
        usort($variants, static fn($a, $b) => self::sizeOrder($a) <=> self::sizeOrder($b) ?: strnatcasecmp((string) $a['offer_id'], (string) $b['offer_id']));
        // Лицо товара — вариант с ценой и наибольшим числом заказов
        $face = $variants[0];
        foreach ($variants as $v) {
            if (($v['price'] !== null) > ($face['price'] !== null) || (($v['price'] !== null) === ($face['price'] !== null) && $v['orders30'] > $face['orders30'])) {
                $face = $v;
            }
        }
        $g['variants'] = $variants;
        $g['multi'] = count($variants) > 1;
        $g['name'] = $face['name'] ?: ($face['offer_id'] ?: 'SKU ' . ($face['skus'][0]['sku'] ?? ''));
        $g['image'] = $face['image'];
        foreach ($variants as $v) {
            $g['image'] ??= $v['image'];
        }
        $g['offer_id'] = $face['offer_id'];
        $g['orders30'] = array_sum(array_column($variants, 'orders30'));
        $g['stock_fbo'] = array_sum(array_map(static fn($v) => (int) $v['stock_fbo'], $variants));
        $g['stock_fbs'] = array_sum(array_map(static fn($v) => (int) $v['stock_fbs'], $variants));
        $g['stock_known'] = count(array_filter($variants, static fn($v) => $v['stock_fbo'] !== null || $v['stock_fbs'] !== null)) > 0;
        $g['stock'] = $g['stock_fbo'] + $g['stock_fbs'];
        $g['own_count'] = count(array_filter($variants, static fn($v) => $v['own_cost'] !== null));
        $g['has_cost'] = count(array_filter($variants, static fn($v) => $v['cost'] === null)) === 0;
        $g['skus'] = array_sum(array_map(static fn($v) => count($v['skus']), $variants));
        $g['discounted'] = array_sum(array_column($variants, 'discounted'));
        $g['scheme'] = $face['scheme'];
        $g['avg_price'] = $g['orders30'] > 0
            ? round(array_sum(array_map(static fn($v) => (float) $v['avg_price'] * $v['orders30'], $variants)) / $g['orders30'], 2) : null;
        $g['calc'] = self::weighted(array_filter($variants, static fn($v) => $v['calc'] !== null));
        $g['fact'] = self::mergeFacts(array_column($variants, 'fact'));
        return $g;
    }

    /** Основная схема продажи: по заказам за 30 дней, иначе по остаткам. */
    private static function scheme(array $v): string
    {
        $s = $v['schemes'];
        if ($s) {
            arsort($s);
            return (string) array_key_first($s);
        }
        return (int) $v['stock_fbs'] > 0 && (int) $v['stock_fbo'] === 0 ? 'fbs' : 'fbo';
    }

    /** Порядок размеров: числовые по возрастанию, затем буквенные XS…XXL, затем остальные. */
    private static function sizeOrder(array $v): array
    {
        $s = mb_strtoupper(trim((string) $v['size']));
        if ($s === '') {
            return [2, 0];
        }
        if (preg_match('/^(\d+(?:[.,]\d+)?)/', $s, $m)) {
            return [0, (float) str_replace(',', '.', $m[1])];
        }
        $letters = ['XXS' => 1, 'XS' => 2, 'S' => 3, 'M' => 4, 'L' => 5, 'XL' => 6, 'XXL' => 7, '2XL' => 7, 'XXXL' => 8, '3XL' => 8, '4XL' => 9, '5XL' => 10];
        return [1, $letters[$s] ?? 50];
    }

    /** Расчёт на единицу по товару: среднее по размерам с весом по заказам за 30 дней. */
    private static function weighted(array $variants): ?array
    {
        if (!$variants) {
            return null;
        }
        $w = [];
        foreach ($variants as $i => $v) {
            $w[$i] = max(0, (int) $v['orders30']);
        }
        if (array_sum($w) === 0) {
            $w = array_fill_keys(array_keys($variants), 1);
        }
        $sum = array_sum($w);
        $first = reset($variants)['calc'];
        $out = $first;
        foreach (['price', 'commission', 'acquiring', 'logistics', 'tax', 'vat', 'other', 'return_fee'] as $k) {
            $out[$k] = round(array_sum(array_map(static fn($i) => (float) ($variants[$i]['calc'][$k] ?? 0) * $w[$i], array_keys($variants))) / $sum, 2);
        }
        $withCost = array_filter($variants, static fn($v) => $v['calc']['cost'] !== null);
        if (count($withCost) === count($variants)) {
            $out['cost'] = round(array_sum(array_map(static fn($i) => (float) $variants[$i]['calc']['cost'] * $w[$i], array_keys($variants))) / $sum, 2);
            $out['profit'] = round($out['price'] - $out['commission'] - $out['acquiring'] - $out['logistics'] - $out['tax'] - $out['vat'] - $out['other'] - $out['cost'], 2);
            $out['margin'] = $out['price'] > 0 ? round($out['profit'] / $out['price'] * 100, 1) : null;
        } else {
            $out['cost'] = null;
            $out['profit'] = null;
            $out['margin'] = null;
        }
        $out['fee_pct'] = $out['price'] > 0 ? round($out['commission'] / $out['price'] * 100, 1) : $first['fee_pct'];
        return $out;
    }

    /** Факт по начислениям за 30 дней для набора SKU. */
    private static function sumFact(array $skus, int $storeId, array $fact): array
    {
        $rows = [];
        foreach ($skus as $sku) {
            $f = $fact[$storeId . '|' . $sku] ?? $fact['*|' . $sku] ?? null;
            if ($f) {
                $rows[] = $f;
            }
        }
        return self::mergeFacts($rows);
    }

    private static function mergeFacts(array $rows): array
    {
        $t = ['revenue' => 0.0, 'commission' => 0.0, 'categories' => [], 'qty' => 0, 'disposed_qty' => 0, 'cost' => 0.0, 'tax' => 0.0,
            'vat' => 0.0, 'payout' => 0.0, 'profit' => 0.0, 'fees_total' => 0.0, 'has' => false];
        foreach ($rows as $f) {
            if (array_key_exists('has', $f) && !$f['has']) {
                continue;
            }
            $t['has'] = true;
            foreach (['revenue', 'commission', 'cost', 'tax', 'vat', 'payout', 'profit', 'fees_total'] as $k) {
                $t[$k] = round($t[$k] + (float) ($f[$k] ?? 0), 2);
            }
            $t['qty'] += (int) ($f['qty'] ?? 0);
            $t['disposed_qty'] += (int) ($f['disposed_qty'] ?? 0);
            foreach ((array) ($f['categories'] ?? []) as $c => $v) {
                $t['categories'][$c] = round(($t['categories'][$c] ?? 0) + (float) $v, 2);
            }
        }
        $t['per_unit'] = $t['qty'] > 0 ? round($t['profit'] / $t['qty'], 2) : null;
        $t['margin'] = $t['revenue'] > 0 ? round($t['profit'] / $t['revenue'] * 100, 1) : null;
        return $t;
    }
}
