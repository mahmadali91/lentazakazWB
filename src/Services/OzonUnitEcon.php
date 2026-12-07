<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Юнит-экономика отправления Ozon — та же логика, что в таблице «цены под маржу»:
 *
 * Прибыль = цена продавца − комиссия Ozon − эквайринг − логистика (обработка + магистраль + последняя миля)
 *           − налог − НДС − прочие расходы − себестоимость.
 *
 * Тарифы Ozon (проценты и суммы) приходят из /v5/product/info/prices по каждому SKU и уже учитывают
 * категорию, схему и габариты. Если тарифов ещё нет — берутся общие ставки из настроек.
 */
final class OzonUnitEcon
{
    public const DEFAULTS = [
        'commission' => 20.0,  // комиссия Ozon, % — если тариф категории неизвестен
        'acquiring'  => 1.5,   // эквайринг Ozon, % — если тариф неизвестен
        'logistics'  => 100.0, // логистика, ₽ — если тариф неизвестен
        'tax'        => 6.0,   // налог, % (УСН «доходы»)
        'vat'        => 0.0,   // НДС, % (для раздела «Финансы»; 0 — без НДС)
        'other'      => 0.0,   // прочие расходы на единицу, ₽
        'margin'     => 10.0,  // целевая маржа для расчёта «цены под маржу», %
    ];

    /** Настройки Ozon хранятся в users.profit_settings под ключом «ozon» (остальные ключи — настройки WB). */
    public static function settings(array $account): array
    {
        $all = json_decode((string) ($account['profit_settings'] ?? ''), true);
        $saved = is_array($all) ? ($all['ozon'] ?? null) : null;
        $s = self::DEFAULTS;
        if (is_array($saved)) {
            foreach (self::DEFAULTS as $k => $v) {
                if (isset($saved[$k]) && is_numeric($saved[$k])) {
                    $s[$k] = (float) $saved[$k];
                }
            }
        }
        return $s;
    }

    public static function save(int $accountId, array $input): void
    {
        $current = self::settings(DB::one('SELECT profit_settings FROM users WHERE id = ?', [$accountId]) ?? []);
        $s = [];
        foreach ($current as $k => $default) {
            $v = str_replace([',', ' '], ['.', ''], (string) ($input[$k] ?? $default));
            $max = in_array($k, ['commission', 'tax', 'vat', 'acquiring', 'margin'], true) ? 100.0 : 1000000.0;
            $s[$k] = is_numeric($v) ? max(0.0, min($max, (float) $v)) : $default;
        }
        $all = json_decode((string) DB::value('SELECT profit_settings FROM users WHERE id = ?', [$accountId]), true);
        $all = is_array($all) ? $all : [];
        $all['ozon'] = $s;
        DB::exec('UPDATE users SET profit_settings = ? WHERE id = ?', [json_encode($all), $accountId]);
    }

    /** @return array{stores: array<int,array>, settings: array} */
    public static function context(array $storeIds, array $settings): array
    {
        static $cache = [];
        $key = implode(',', $storeIds) . '|' . md5(json_encode($settings));
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        $stores = [];
        if ($storeIds) {
            $in = implode(',', array_map('intval', $storeIds));
            foreach (DB::all("SELECT id, name, currency, tax_rate, vat_rate FROM stores WHERE id IN ($in)") as $s) {
                $stores[(int) $s['id']] = $s;
            }
        }
        return $cache[$key] = ['stores' => $stores, 'settings' => $settings];
    }

    /**
     * Тарифы Ozon для SKU: проценты комиссии и суммы логистики по схеме.
     * @return array{fee_pct: float, acquiring_pct: float, logistics: float, return_fee: float}
     */
    public static function fees(array $item, string $scheme, array $settings): array
    {
        $s = strtoupper($scheme);
        $price = (float) ($item['price'] ?? 0);
        $comm = match (true) {
            str_starts_with($s, 'FBO') => $item['commission_fbo'] ?? null,
            $s === 'RFBS' => $item['commission_rfbs'] ?? null,
            $s === 'FBP' => $item['commission_fbp'] ?? null,
            default => $item['commission_fbs'] ?? null,
        };
        $commPct = $comm !== null && (float) $comm > 0 ? (float) $comm : (float) $settings['commission'];
        // Ozon отдаёт acquiring абсолютной суммой за экземпляр, а не процентом; процент считаем от цены
        $acqAbs = isset($item['acquiring']) && (float) $item['acquiring'] > 0
            ? (float) $item['acquiring']
            : round($price * (float) $settings['acquiring'] / 100, 2);
        if (str_starts_with($s, 'FBO')) {
            $parts = [$item['direct_flow_fbo'] ?? null, $item['last_mile_fbo'] ?? null];
            $ret = $item['return_flow_fbo'] ?? null;
        } elseif ($s === 'RFBS') {
            // доставку оплачивает продавец самостоятельно
            $parts = [];
            $ret = null;
        } else {
            $parts = [$item['first_mile_fbs'] ?? null, $item['direct_flow_fbs'] ?? null, $item['last_mile_fbs'] ?? null];
            $ret = $item['return_flow_fbs'] ?? null;
        }
        $sum = 0.0;
        foreach ($parts as $p) {
            if ($p !== null && (float) $p > 0) {
                $sum += (float) $p;
            }
        }
        if ($sum <= 0) {
            $sum = (float) $settings['logistics'];
        }
        return ['fee_pct' => $commPct, 'acquiring' => round($acqAbs, 2), 'logistics' => round($sum, 2), 'return_fee' => $ret !== null ? round((float) $ret, 2) : 0.0];
    }

    /**
     * Расчёт по одному товару отправления (на единицу и на количество).
     * $item: sku, offer_id, name, quantity, price, commission_*, acquiring, direct_flow_*, last_mile_*, first_mile_*, return_flow_*, cost_price.
     * @return array|null null — нет цены
     */
    public static function item(array $posting, array $item, array $ctx, array $settings): ?array
    {
        $price = isset($item['price']) && $item['price'] !== null ? (float) $item['price'] : null;
        if ($price === null || $price <= 0) {
            return null;
        }
        $qty = max(1, (int) ($item['quantity'] ?? 1));
        $scheme = (string) ($posting['scheme'] ?? 'FBS');
        $sid = (int) $posting['store_id'];
        $store = $ctx['stores'][$sid] ?? [];
        $fees = self::fees($item, $scheme, $settings);
        $status = (string) ($posting['status'] ?? '');

        $commission = round($price * $fees['fee_pct'] / 100, 2);
        $acquiring = $fees['acquiring'];
        $acqPct = $price > 0 ? round($acquiring / $price * 100, 2) : 0.0;
        $logistics = $fees['logistics'];
        $other = (float) $settings['other'];
        $vatPct = (float) ($store['vat_rate'] ?? $settings['vat']);
        $taxPct = (float) ($store['tax_rate'] ?? $settings['tax']);
        $vat = $vatPct > 0 ? round($price * $vatPct / (100 + $vatPct), 2) : 0.0;
        $taxBase = $price - $vat;
        $tax = round($taxBase * $taxPct / 100, 2);
        $cost = isset($item['cost_price']) && $item['cost_price'] !== null ? (float) $item['cost_price'] : null;

        $cancelled = $status === 'cancelled';
        $returned = $status === 'returned';
        if ($cancelled || $returned) {
            // Продажи нет: при отмене/возврате после отгрузки Ozon удерживает логистику и обработку возврата
            $shipped = !empty($posting['shipment_date']) || in_array($status, ['delivered', 'returned'], true);
            $loss = $shipped ? round($logistics + $fees['return_fee'], 2) : 0.0;
            return [
                'kind' => 'loss',
                'price' => $price,
                'commission_pct' => $fees['fee_pct'],
                'commission' => 0.0,
                'commission_src' => '',
                'acquiring_pct' => $acqPct,
                'acquiring' => 0.0,
                'logistics' => $loss,
                'logistics_src' => $shipped ? 'логистика туда и обработка возврата по тарифу Ozon' : 'отмена до отгрузки — удержаний нет',
                'tax_pct' => $taxPct,
                'tax' => 0.0,
                'vat' => 0.0,
                'other' => 0.0,
                'cost' => $cost,
                'qty' => $qty,
                'profit_unit' => -$loss,
                'profit' => round(-$loss * $qty, 2),
            ];
        }

        $profitUnit = $cost === null ? null : round($price - $commission - $acquiring - $logistics - $tax - $other - $cost, 2);
        return [
            'kind' => 'sale',
            'price' => $price,
            'commission_pct' => $fees['fee_pct'],
            'commission' => $commission,
            'commission_src' => $fees['fee_pct'] === (float) $settings['commission'] ? 'ставка из настроек — тариф Ozon для товара ещё не загружен' : 'тариф Ozon для категории и схемы',
            'acquiring_pct' => $acqPct,
            'acquiring' => $acquiring,
            'logistics' => $logistics,
            'logistics_src' => $fees['logistics'] === (float) $settings['logistics'] ? 'из настроек — тариф Ozon для товара ещё не загружен' : 'тариф Ozon: обработка + магистраль + последняя миля',
            'tax_pct' => $taxPct,
            'vat_pct' => $vatPct,
            'vat' => $vat,
            'tax' => $tax,
            'other' => $other,
            'cost' => $cost,
            'qty' => $qty,
            'profit_unit' => $profitUnit,
            'profit' => $profitUnit === null ? null : round($profitUnit * $qty, 2),
        ];
    }

    /**
     * Анализ цены и маржи по карточке товара: FBO и FBS.
     * @return array{fbo: array, fbs: array}
     */
    public static function priceCases(array $product, array $store, array $settings, float $targetMargin): array
    {
        $price = (float) ($product['price'] ?? 0);
        if ($price <= 0) {
            $price = (float) ($product['marketing_price'] ?? 0);
        }
        $cost = $product['cost_price'] !== null ? (float) $product['cost_price'] : null;
        $vatPct = (float) ($store['vat_rate'] ?? $settings['vat']);
        $taxPct = (float) ($store['tax_rate'] ?? $settings['tax']);
        $vat = $vatPct > 0 ? $price * $vatPct / (100 + $vatPct) : 0.0;
        $tax = ($price - $vat) * $taxPct / 100;
        $out = [];
        foreach (['FBO' => 'fbo', 'FBS' => 'fbs'] as $scheme => $prefix) {
            $fees = self::fees([
                'price' => $price,
                'commission_fbo' => $product['commission_fbo'] ?? null,
                'commission_fbs' => $product['commission_fbs'] ?? null,
                'acquiring' => $product['acquiring'] ?? null,
                'direct_flow_fbo' => $product['direct_flow_fbo'] ?? null,
                'last_mile_fbo' => $product['last_mile_fbo'] ?? null,
                'direct_flow_fbs' => $product['direct_flow_fbs'] ?? null,
                'last_mile_fbs' => $product['last_mile_fbs'] ?? null,
                'first_mile_fbs' => $product['first_mile_fbs'] ?? null,
                'return_flow_fbo' => $product['return_flow_fbo'] ?? null,
                'return_flow_fbs' => $product['return_flow_fbs'] ?? null,
            ], $scheme, $settings);
            $commission = round($price * $fees['fee_pct'] / 100, 2);
            $acquiring = $fees['acquiring'];
            $profit = $cost === null ? null : round($price - $commission - $acquiring - $fees['logistics'] - $tax - (float) $settings['other'] - $cost, 2);
            // Цена, при которой маржа равна целевой: (себестоимость + логистика + прочие) / (1 − комиссия% − эквайринг% − налог% − маржа%)
            $denom = 1 - ($fees['fee_pct'] + $taxPct) / 100 - $targetMargin / 100;
            $targetPrice = $cost !== null && $denom > 0.01
                ? round(($cost + $fees['logistics'] + (float) $settings['other'] + $acquiring) / $denom, 0)
                : null;
            $out[$prefix] = [
                'scheme' => $scheme,
                'fee_pct' => $fees['fee_pct'],
                'commission' => $commission,
                'acquiring_pct' => $price > 0 ? round($acquiring / $price * 100, 2) : 0.0,
                'acquiring' => $acquiring,
                'logistics' => $fees['logistics'],
                'return_fee' => $fees['return_fee'],
                'tax_pct' => $taxPct,
                'vat_pct' => $vatPct,
                'vat' => round($vat, 2),
                'tax' => round($tax, 2),
                'cost' => $cost,
                'profit' => $profit,
                'margin' => $profit !== null && $price > 0 ? round($profit / $price * 100, 1) : null,
                'target_price' => $targetPrice,
                'below_target' => $profit !== null && $price > 0 && ($profit / $price * 100) < $targetMargin,
            ];
        }
        return $out;
    }
}
