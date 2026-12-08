<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Финансы Ozon — та же логика, что в таблице «Ozon analitika 1.9.5» (лист «Отчет реализации · новый вид»):
 * выручка по цене продавца, возвраты, комиссия Ozon, логистика, последняя миля, эквайринг, продвижение,
 * обработка возвратов, услуги FBO, утилизация, компенсации, бонусы, звёзды, баллы, себестоимость,
 * налоги, «К оплате», чистая прибыль и маржа.
 *
 * Источники:
 *  1. Начисления Ozon (/v1/finance/accrual/by-day) — основной: в них есть и реализация (sale_amount), и комиссия,
 *     и все услуги с типами начислений. Если они доступны за период — считаем только по ним.
 *  2. Если начислений нет (бета-метод закрыт) — отчёт о реализации (/v2/finance/realization) для выручки,
 *     комиссии и доставки, а услуги берём из транзакций (/v3/finance/transaction/list).
 *
 * Суммы в начислениях и транзакциях приходят со знаком: расходы отрицательные. Поэтому «К оплате» —
 * это арифметическая сумма всех начислений, а не разность положительных величин.
 */
final class OzonFinance
{
    /** Статьи расходов (ключ => подпись). */
    public const CATEGORIES = [
        'commission'         => 'Комиссия Ozon',
        'logistics'          => 'Логистика и магистраль',
        'last_mile'          => 'Последняя миля',
        'returns_processing' => 'Обработка возвратов и отмен',
        'acquiring'          => 'Эквайринг',
        'ads'                => 'Продвижение и реклама',
        'fbo_services'       => 'Услуги FBO: сборка, хранение, размещение',
        'utilization'        => 'Утилизация',
        'compensation'       => 'Компенсации и декомпенсации',
        'seller_bonus'       => 'Бонусы продавца',
        'stars'              => 'Звёздные товары',
        'points'             => 'Баллы за скидку и лояльность',
        'other_services'     => 'Прочие услуги',
        'other_charges'      => 'Прочие начисления',
    ];

    /** Показатели для графика и ОПИУ (ключ => подпись). */
    public const METRICS = [
        'revenue'    => 'Выручка',
        'payout'     => 'К оплате',
        'profit'     => 'Чистая прибыль',
        'margin'     => 'Чистая маржа, %',
        'cost'       => 'Себестоимость',
        'commission' => 'Комиссия Ozon',
        'logistics'  => 'Логистика',
        'ads'        => 'Продвижение',
        'tax'        => 'Налог',
        'qty'        => 'Продажи, шт',
        'orders'     => 'Заказов',
    ];

    /** Правила сопоставления названия начисления статье (кэш на процесс). */
    private static ?array $rules = null;

    public static function category(?string $typeName): string
    {
        if (self::$rules === null) {
            $rules = require BASE_PATH . '/config/ozon_accruals.php';
            self::$rules = is_array($rules) ? $rules : [];
        }
        $name = (string) $typeName;
        if ($name === '') {
            return 'other_charges';
        }
        foreach (self::$rules as $rule) {
            if (is_array($rule) && count($rule) >= 2 && preg_match((string) $rule[0], $name)) {
                return (string) $rule[1];
            }
        }
        return 'other_charges';
    }

    /** Период по коду: w4, w12, all, ГГГГ-ММ, week:ГГГГ-ММ-ДД, месяц (2026-11-01…). */
    public static function period(string $period): array
    {
        $now = time();
        $from = $to = null;
        if (preg_match('/^week:(\d{4}-\d{2}-\d{2})$/', $period, $m)) {
            $from = strtotime($m[1]);
            $to = strtotime($m[1] . ' +7 days') - 1;
        } elseif (preg_match('/^(\d{4}-\d{2})$/', $period, $m)) {
            $from = strtotime($m[1] . '-01');
            $to = strtotime($m[1] . '-01 +1 month') - 1;
        } elseif (preg_match('/^from:(\d{4}-\d{2}-\d{2}):(\d{4}-\d{2}-\d{2})$/', $period, $m)) {
            $from = strtotime($m[1]);
            $to = strtotime($m[2]);
        } else {
            switch ($period) {
                case 'w4':
                    $from = strtotime('monday this week') - 3 * 7 * 86400;
                    $to = $now;
                    break;
                case 'w12':
                    $from = strtotime('monday this week') - 11 * 7 * 86400;
                    $to = $now;
                    break;
                case 'all':
                    $from = strtotime('first day of january');
                    $to = $now;
                    break;
                default:
                    $period = 'w12';
                    $from = strtotime('monday this week') - 11 * 7 * 86400;
                    $to = $now;
            }
        }
        return ['code' => $period, 'from' => date('Y-m-d', (int) $from), 'to' => date('Y-m-d', (int) $to)];
    }

    /** Есть ли начисления Ozon за период (основной источник). */
    public static function hasAccruals(array $storeIds, string $from, string $to): bool
    {
        if (!$storeIds) {
            return false;
        }
        $in = implode(',', array_map('intval', $storeIds));
        return (bool) DB::value("SELECT 1 FROM oz_accruals WHERE store_id IN ($in) AND day BETWEEN ? AND ? LIMIT 1", [$from, $to]);
    }

    /** Есть ли отчёт о реализации за период (месяцы пересекаются). */
    public static function hasRealization(array $storeIds, string $from, string $to): bool
    {
        if (!$storeIds) {
            return false;
        }
        $in = implode(',', array_map('intval', $storeIds));
        $months = self::monthsBetween($from, $to);
        if (!$months) {
            return false;
        }
        return (bool) DB::value("SELECT 1 FROM oz_realization WHERE store_id IN ($in) AND month IN ('" . implode("','", $months) . "') LIMIT 1");
    }

    /** @return string[] месяцы ГГГГ-ММ, которые пересекаются с периодом */
    public static function monthsBetween(string $from, string $to): array
    {
        $out = [];
        $t = strtotime(substr($from, 0, 7) . '-01');
        $end = strtotime(substr($to, 0, 7) . '-01');
        for ($i = 0; $i < 36 && $t <= $end; $i++) {
            $out[] = date('Y-m', $t);
            $t = strtotime('first day of next month', $t);
        }
        return $out;
    }

    /**
     * Полная сводка за период: итоги, разбивка по статьям, по месяцам, по SKU.
     * @return array{source:string, totals:array, months:array, categories:array, by_type:array, by_sku:array, hints:array}
     */
    public static function summary(array $storeIds, string $from, string $to, ?int $userId = null): array
    {
        return self::aggregate($storeIds, $from, $to, $userId, true);
    }

    /**
     * С 1 декабря 2026 Ozon отменил баллы за скидки и поменял расчёт вознаграждения.
     * До этой даты в начислении «Реализация»: sale_amount — цена продавца, bonus — баллы за скидки
     * (уже внутри sale_amount), commission — вознаграждение Ozon.
     * С этой даты: sale_amount — часть, оплаченная покупателем, bonus — доплата Ozon продавцу,
     * а вознаграждение Ozon уже вычтено из (sale_amount + bonus); в commission остаётся только небольшой сбор.
     * Ниже — SQL-выражения, которые приводят оба вида к одной схеме: выручка по цене продавца,
     * комиссия Ozon (вся), баллы (только до декабря) и налоговая база (сколько заплатил покупатель).
     */
    public const NEW_SCHEME_FROM = '2026-12-01';

    private static function revSql(): string
    {
        $d = self::NEW_SCHEME_FROM;
        // У возврата Ozon присылает цену продавца со знаком минус — берём модуль, знак — по сумме реализации
        return "(CASE WHEN day >= '$d' THEN (CASE WHEN seller_price <> 0 AND qty <> 0 AND sale_amount + bonus > 0 THEN ABS(seller_price) * ABS(qty)
            WHEN seller_price <> 0 AND qty <> 0 AND sale_amount + bonus < 0 THEN -ABS(seller_price) * ABS(qty) ELSE sale_amount + bonus END) ELSE sale_amount END)";
    }

    private static function commSql(): string
    {
        $d = self::NEW_SCHEME_FROM;
        return "(CASE WHEN day >= '$d' THEN sale_amount + bonus + commission - " . self::revSql() . "
            ELSE (CASE WHEN commission <> 0 THEN commission ELSE sale_commission END) END)";
    }

    /** Количество: возврат (отрицательная реализация) уменьшает продажи, а не увеличивает их. */
    private static function qtySql(): string
    {
        return '(CASE WHEN sale_amount + bonus < 0 THEN -ABS(qty) ELSE qty END)';
    }

    private static function bonusSql(): string
    {
        return "(CASE WHEN day >= '" . self::NEW_SCHEME_FROM . "' THEN 0 ELSE bonus END)";
    }

    /** Налоговая база — цена реализации (сколько заплатил покупатель), как в таблице «Налоговая база». */
    private static function taxBaseSql(): string
    {
        return "(CASE WHEN day >= '" . self::NEW_SCHEME_FROM . "' THEN sale_amount - coinvestment ELSE sale_amount - bonus - coinvestment END)";
    }

    /**
     * @param bool $withSku считать ли разбивку по SKU (для страницы финансов она не нужна)
     */
    private static function aggregate(array $storeIds, string $from, string $to, ?int $userId, bool $withSku): array
    {
        $empty = [
            'source' => 'none', 'totals' => self::blankTotals(), 'months' => [], 'categories' => [],
            'by_type' => [], 'by_sku' => [], 'hints' => [], 'expenses' => [],
        ];
        if (!$storeIds) {
            return $empty;
        }
        $in = implode(',', array_map('intval', $storeIds));
        $accrualSrc = self::hasAccruals($storeIds, $from, $to);
        $realSrc = self::hasRealization($storeIds, $from, $to);
        if (!$accrualSrc && !$realSrc) {
            $empty['hints'][] = 'За выбранный период данных ещё нет. Финансы загружаются из Ozon раз в 6 часов; '
                . 'для нового магазина первая загрузка занимает несколько минут после появления заказов.';
            return $empty;
        }

        $totals = self::blankTotals();
        $months = [];
        $cats = [];
        $byType = [];
        $bySku = [];
        // Количество и себестоимость: по SKU и по месяцам (из начислений, иначе из отчёта о реализации)
        $qtyBySku = [];
        $qtyMonth = [];
        $dispBySku = [];
        $dispMonth = [];
        $source = $accrualSrc ? 'accruals' : 'realization';

        if ($accrualSrc) {
            // Реализация и комиссия из строк «sale»
            $sale = DB::all("SELECT DATE_FORMAT(day, '%Y-%m') ym, sku,
                    COALESCE(SUM(" . self::revSql() . "),0) rev, COALESCE(SUM(" . self::commSql() . "),0) comm,
                    COALESCE(SUM(" . self::bonusSql() . "),0) bonus, COALESCE(SUM(coinvestment),0) coinv, COALESCE(SUM(sale_price),0) price_sum,
                    COALESCE(SUM(" . self::qtySql() . "),0) qty, COUNT(*) n,
                    COALESCE(SUM(CASE WHEN sale_amount + bonus < 0 THEN " . self::revSql() . " ELSE 0 END),0) ret_sum,
                    COALESCE(SUM(CASE WHEN sale_amount + bonus < 0 THEN ABS(qty) ELSE 0 END),0) ret_qty
                FROM oz_accruals WHERE store_id IN ($in) AND day BETWEEN ? AND ? AND kind = 'sale'
                GROUP BY ym, sku", [$from, $to]);
            foreach ($sale as $r) {
                $ym = (string) $r['ym'];
                $rev = (float) $r['rev'];
                $comm = (float) $r['comm'];
                $bonus = (float) $r['bonus'];
                $coinv = (float) $r['coinv'];
                $months[$ym] ??= self::blankTotals();
                $totals['revenue'] += $rev;
                $totals['commission'] += $comm;
                $totals['bonus'] += $bonus;
                $totals['coinvest'] += $coinv;
                $months[$ym]['revenue'] += $rev;
                $months[$ym]['commission'] += $comm;
                $months[$ym]['bonus'] += $bonus;
                $months[$ym]['coinvest'] += $coinv;
                // Возвраты — справочно (уже вычтены из выручки), как строка «Возврат товара покупателям» в таблице
                $totals['returns_sum'] += (float) $r['ret_sum'];
                $totals['returns_qty'] += (int) $r['ret_qty'];
                $months[$ym]['returns_sum'] += (float) $r['ret_sum'];
                $months[$ym]['returns_qty'] += (int) $r['ret_qty'];
                $sku = (int) $r['sku'];
                $q = (int) ($r['qty'] ?? 0);
                $totals['qty'] += $q;
                $months[$ym]['qty'] += $q;
                if ($sku > 0) {
                    $qtyBySku[$sku] = ($qtyBySku[$sku] ?? 0) + $q;
                    $qtyMonth[$ym][$sku] = ($qtyMonth[$ym][$sku] ?? 0) + $q;
                    if ($withSku) {
                        $bySku[$sku] ??= self::blankSku($sku);
                        $bySku[$sku]['revenue'] += $rev;
                        $bySku[$sku]['commission'] += $comm;
                        $bySku[$sku]['bonus'] += $bonus;
                        $bySku[$sku]['coinvest'] += $coinv;
                        $bySku[$sku]['qty'] += $q;
                    }
                }
            }
            // Услуги: доставка, комиссии, реклама, хранение, эквайринг и т. д.
            $fees = DB::all("SELECT DATE_FORMAT(day, '%Y-%m') ym, kind, sku, type_name, COALESCE(SUM(amount),0) amt
                FROM oz_accruals WHERE store_id IN ($in) AND day BETWEEN ? AND ? AND kind IN ('fee','delivery','non_item','container')
                GROUP BY ym, kind, sku, type_name", [$from, $to]);
            foreach ($fees as $r) {
                $ym = (string) $r['ym'];
                $name = (string) ($r['type_name'] ?? '');
                $cat = self::category($name);
                $amt = (float) $r['amt'];
                if ($cat === 'commission' && $r['kind'] === 'sale') {
                    continue;
                }
                $months[$ym] ??= self::blankTotals();
                $totals['categories'][$cat] = ($totals['categories'][$cat] ?? 0) + $amt;
                $months[$ym]['categories'][$cat] = ($months[$ym]['categories'][$cat] ?? 0) + $amt;
                $typeKey = $name !== '' ? $name : '—';
                $byType[$typeKey] = ($byType[$typeKey] ?? 0) + $amt;
                $sku = (int) ($r['sku'] ?? 0);
                if ($sku > 0 && $withSku) {
                    $bySku[$sku] ??= self::blankSku($sku);
                    $bySku[$sku]['categories'][$cat] = ($bySku[$sku]['categories'][$cat] ?? 0) + $amt;
                }
            }
            // Утилизированный товар: себестоимость списанных единиц — тоже расход (как в таблице владельца)
            foreach (self::disposedRows($in, $from, $to, "DATE_FORMAT(day, '%Y-%m')") as $r) {
                $ym = (string) $r['p'];
                $sku = (int) $r['sku'];
                $n = (int) $r['n'];
                $months[$ym] ??= self::blankTotals();
                $totals['disposed_qty'] += $n;
                $months[$ym]['disposed_qty'] += $n;
                $dispBySku[$sku] = ($dispBySku[$sku] ?? 0) + $n;
                $dispMonth[$ym][$sku] = ($dispMonth[$ym][$sku] ?? 0) + $n;
                if ($withSku) {
                    $bySku[$sku] ??= self::blankSku($sku);
                    $bySku[$sku]['disposed_qty'] += $n;
                }
            }
            // Количество уже посчитано из начислений (поле qty строк «sale»)
        } else {
            // Отчёт о реализации: выручка, комиссия, доставка, бонусы и возвраты по месяцам
            $rows = DB::all("SELECT month ym, sku,
                    COALESCE(SUM(sales_total),0) sales, COALESCE(SUM(return_total),0) returns,
                    COALESCE(SUM(sales_commission),0) sale_comm, COALESCE(SUM(return_comm),0) ret_comm,
                    COALESCE(SUM(delivery_total),0) delivery, COALESCE(SUM(sales_bonus),0) bonus,
                    COALESCE(SUM(return_bonus),0) ret_bonus, COALESCE(SUM(sales_stars),0) stars,
                    COALESCE(SUM(sales_comp),0) comp, COALESCE(SUM(sales_qty),0) qty, COALESCE(SUM(return_qty),0) ret_qty
                FROM oz_realization WHERE store_id IN ($in) AND month BETWEEN ? AND ? GROUP BY ym, sku",
                [substr($from, 0, 7), substr($to, 0, 7)]);
            foreach ($rows as $r) {
                $ym = (string) $r['ym'];
                $months[$ym] ??= self::blankTotals();
                $rev = (float) $r['sales'];
                $ret = (float) $r['returns'];
                $comm = (float) $r['sale_comm'] + (float) $r['ret_comm'];
                $del = (float) $r['delivery'];
                $bonus = (float) $r['bonus'] + (float) $r['ret_bonus'];
                $stars = (float) $r['stars'];
                $comp = (float) $r['comp'];
                $qty = (int) $r['qty'] - (int) $r['ret_qty'];
                $skuR = (int) $r['sku'];
                if ($skuR > 0) {
                    $qtyBySku[$skuR] = ($qtyBySku[$skuR] ?? 0) + $qty;
                    $qtyMonth[$ym][$skuR] = ($qtyMonth[$ym][$skuR] ?? 0) + $qty;
                }
                $totals['revenue'] += $rev;
                $totals['returns'] += $ret;
                $totals['commission'] += $comm;
                $totals['categories']['logistics'] = ($totals['categories']['logistics'] ?? 0) + $del;
                $totals['bonus'] += $bonus;
                $totals['stars'] += $stars;
                $totals['compensation'] += $comp;
                $totals['qty'] += $qty;
                foreach (['revenue' => $rev, 'returns' => $ret, 'commission' => $comm, 'bonus' => $bonus, 'stars' => $stars, 'compensation' => $comp, 'qty' => $qty] as $k => $v) {
                    $months[$ym][$k] += $v;
                }
                $months[$ym]['categories']['logistics'] = ($months[$ym]['categories']['logistics'] ?? 0) + $del;
                $sku = (int) $r['sku'];
                if ($sku > 0 && $withSku) {
                    $bySku[$sku] ??= self::blankSku($sku);
                    $bySku[$sku]['revenue'] += $rev;
                    $bySku[$sku]['returns'] += $ret;
                    $bySku[$sku]['commission'] += $comm;
                    $bySku[$sku]['categories']['logistics'] = ($bySku[$sku]['categories']['logistics'] ?? 0) + $del;
                    $bySku[$sku]['bonus'] += $bonus;
                    $bySku[$sku]['stars'] += $stars;
                    $bySku[$sku]['compensation'] += $comp;
                    $bySku[$sku]['qty'] += $qty;
                }
            }
            // Услуги из транзакций (резерв, если бета-начисления недоступны)
            $tx = DB::all("SELECT DATE_FORMAT(operation_date, '%Y-%m') ym, operation_type_name name, type, COALESCE(SUM(amount),0) amt
                FROM oz_transactions WHERE store_id IN ($in) AND operation_date BETWEEN ? AND ?
                  AND type IN ('services','compensation','other','transferDelivery')
                GROUP BY ym, name, type", [$from, $to]);
            foreach ($tx as $r) {
                $cat = self::category((string) $r['name']);
                $amt = (float) $r['amt'];
                $ym = (string) $r['ym'];
                $months[$ym] ??= self::blankTotals();
                $totals['categories'][$cat] = ($totals['categories'][$cat] ?? 0) + $amt;
                $months[$ym]['categories'][$cat] = ($months[$ym]['categories'][$cat] ?? 0) + $amt;
                $byType[(string) $r['name']] = ($byType[(string) $r['name']] ?? 0) + $amt;
            }
        }

        // Себестоимость: количество (из реализации) × себестоимость SKU
        $costs = [];
        foreach (DB::all("SELECT store_id, sku, cost_price FROM oz_products WHERE store_id IN ($in) AND cost_price IS NOT NULL") as $p) {
            $costs[(int) $p['store_id']][(int) $p['sku']] = (float) $p['cost_price'];
        }
        // Себестоимость: количество (начисления/реализация) × себестоимость SKU, в том числе по месяцам
        $prodCosts = [];
        foreach (DB::all("SELECT store_id, sku, cost_price FROM oz_products WHERE store_id IN ($in) AND cost_price IS NOT NULL AND cost_price > 0") as $p) {
            $prodCosts[(int) $p['sku']][] = (float) $p['cost_price'];
        }
        $cost = 0.0;
        foreach ($qtyBySku as $sku => $q) {
            foreach ($prodCosts[(int) $sku] ?? [] as $unitCost) {
                $cost += $q * $unitCost;
            }
        }
        foreach ($dispBySku as $sku => $q) {
            foreach ($prodCosts[(int) $sku] ?? [] as $unitCost) {
                $cost += $q * $unitCost;
            }
        }
        if ($withSku) {
            foreach ($bySku as $sku => $row) {
                $c = 0.0;
                foreach ($prodCosts[(int) $sku] ?? [] as $unitCost) {
                    $c += ((int) $row['qty'] + (int) ($row['disposed_qty'] ?? 0)) * $unitCost;
                }
                $bySku[$sku]['cost'] = round($c, 2);
            }
        }
        foreach ($months as $ym => $m) {
            $mc = 0.0;
            foreach (($qtyMonth[$ym] ?? []) as $sku => $q) {
                foreach ($prodCosts[(int) $sku] ?? [] as $unitCost) {
                    $mc += $q * $unitCost;
                }
            }
            foreach (($dispMonth[$ym] ?? []) as $sku => $q) {
                foreach ($prodCosts[(int) $sku] ?? [] as $unitCost) {
                    $mc += $q * $unitCost;
                }
            }
            $months[$ym]['cost'] = round($mc, 2);
        }
        $totals['cost'] = round($cost, 2);

        // Налог и НДС — по каждому магазину от налоговой базы (цена реализации, как в таблице)
        $tax = 0.0;
        $vat = 0.0;
        $stores = [];
        foreach (DB::all("SELECT id, tax_rate, vat_rate, weekly_expense FROM stores WHERE id IN ($in)") as $s) {
            $stores[(int) $s['id']] = $s;
        }
        foreach (self::taxByPeriod($in, $from, $to, "DATE_FORMAT(day, '%Y-%m')") as $ym => $t) {
            $tax += $t['tax'];
            $vat += $t['vat'];
            $totals['tax_base'] += $t['base'];
            if (isset($months[$ym])) {
                $months[$ym]['tax'] = round($t['tax'], 2);
                $months[$ym]['vat'] = round($t['vat'], 2);
                $months[$ym]['tax_base'] = round($t['base'], 2);
            }
        }
        $totals['tax'] = round($tax, 2);
        $totals['vat'] = round($vat, 2);
        // Налог по SKU — от налоговой базы его продаж, по ставкам магазина
        if ($withSku && $accrualSrc) {
            foreach (DB::all("SELECT store_id, sku, COALESCE(SUM(" . self::taxBaseSql() . "),0) base FROM oz_accruals
                WHERE store_id IN ($in) AND day BETWEEN ? AND ? AND kind = 'sale' GROUP BY store_id, sku", [$from, $to]) as $r) {
                $sku = (int) $r['sku'];
                if (!isset($bySku[$sku])) {
                    continue;
                }
                $st = $stores[(int) $r['store_id']] ?? [];
                $base = (float) $r['base'];
                $vatPct = (float) ($st['vat_rate'] ?? 0);
                $v = $vatPct > 0 ? $base * $vatPct / (100 + $vatPct) : 0.0;
                $bySku[$sku]['vat'] = round((float) $bySku[$sku]['vat'] + $v, 2);
                $bySku[$sku]['tax'] = round((float) $bySku[$sku]['tax'] + ($base - $v) * (float) ($st['tax_rate'] ?? 6) / 100, 2);
            }
        }

        // Операционные расходы (ручные) и фиксированные недельные расходы магазинов
        $expenses = 0.0;
        if ($userId !== null) {
            $expenses = (float) DB::value("SELECT COALESCE(SUM(amount),0) FROM fin_expenses
                WHERE user_id = ? AND marketplace = 'ozon' AND day BETWEEN ? AND ?" . ($storeIds ? ' AND (store_id IS NULL OR store_id IN (' . $in . '))' : ''),
                array_merge([$userId, $from, $to], []));
            $totals['expenses'] = round($expenses, 2);
        }
        $weekly = 0.0;
        $days = max(1, (int) ((strtotime($to) - strtotime($from)) / 86400) + 1);
        foreach ($stores as $s) {
            if ($s['weekly_expense'] !== null && (float) $s['weekly_expense'] > 0) {
                $weekly += (float) $s['weekly_expense'] * $days / 7;
            }
        }
        $totals['weekly_expenses'] = round($weekly, 2);

        // Итоги: к оплате и чистая прибыль
        foreach ($totals as $k => $v) {
            if (is_float($v) || is_int($v)) {
                $totals[$k] = (float) $v;
            }
        }
        foreach (['months' => $months, 'totals' => $totals] as $ref => $t) {
            if ($ref === 'totals') {
                $totals = self::finalize($t);
                $months = array_map(fn($m) => self::finalize($m), $months);
            }
        }
        foreach ($bySku as $sku => $s) {
            $bySku[$sku] = self::finalizeSku($s);
        }
        ksort($months);
        ksort($byType);
        $totals['orders'] = (int) DB::value("SELECT COUNT(*) FROM oz_postings WHERE store_id IN ($in) AND created_at BETWEEN ? AND ?
            AND status <> 'cancelled'", [$from . ' 00:00:00', $to . ' 23:59:59']);
        if (!empty($months)) {
            $months = array_map(static fn($m) => $m, $months);
        }
        return [
            'source'     => $source,
            'totals'     => $totals,
            'months'     => $months,
            'categories' => $totals['categories'],
            'by_type'    => $byType,
            'by_sku'     => $bySku,
            'hints'      => [],
            'expenses'   => [],
        ];
    }

    private static function blankTotals(): array
    {
        return [
            'revenue' => 0.0, 'returns' => 0.0, 'commission' => 0.0, 'bonus' => 0.0, 'stars' => 0.0, 'coinvest' => 0.0,
            'compensation' => 0.0, 'categories' => [], 'qty' => 0, 'orders' => 0, 'cost' => 0.0, 'tax' => 0.0, 'vat' => 0.0, 'tax_base' => 0.0,
            'returns_sum' => 0.0, 'returns_qty' => 0, 'disposed_qty' => 0,
            'expenses' => 0.0, 'weekly_expenses' => 0.0, 'payout' => 0.0, 'profit' => 0.0, 'margin' => 0.0,
        ];
    }

    private static function blankSku(int $sku): array
    {
        return ['sku' => $sku, 'revenue' => 0.0, 'returns' => 0.0, 'commission' => 0.0, 'bonus' => 0.0, 'stars' => 0.0,
            'coinvest' => 0.0, 'compensation' => 0.0, 'categories' => [], 'qty' => 0, 'disposed_qty' => 0, 'cost' => 0.0, 'tax' => 0.0, 'vat' => 0.0,
            'profit' => 0.0, 'margin' => 0.0];
    }

    /** Итоговая сумма категорий, «К оплате» и прибыль для набора строк. */
    public static function finalize(array $t): array
    {
        $fees = 0.0;
        foreach ((array) ($t['categories'] ?? []) as $v) {
            $fees += (float) $v;
        }
        // bonus (баллы за скидки) и coinvest (программы партнёров) уже входят в сумму реализации —
        // к выплате повторно не добавляем (сверено с выгрузкой начислений Ozon за октябрь 2026 до копейки)
        $payout = (float) $t['revenue'] + (float) $t['returns'] + (float) $t['commission'] + $fees
            + (float) $t['stars'] + (float) $t['compensation'];
        $profit = $payout - (float) $t['cost'] - (float) $t['tax'] - (float) $t['vat'] - (float) $t['expenses'] - (float) $t['weekly_expenses'];
        $t['fees_total'] = round($fees, 2);
        $t['payout'] = round($payout, 2);
        $t['profit'] = round($profit, 2);
        $revenue = (float) $t['revenue'] + (float) $t['returns'];
        $t['margin'] = $revenue > 0 ? round($profit / $revenue * 100, 1) : 0.0;
        return $t;
    }

    private static function finalizeSku(array $s): array
    {
        $fees = 0.0;
        foreach ((array) ($s['categories'] ?? []) as $v) {
            $fees += (float) $v;
        }
        $s['fees_total'] = round($fees, 2);
        $s['payout'] = round((float) $s['revenue'] + (float) $s['returns'] + (float) $s['commission'] + $fees
            + (float) $s['stars'] + (float) $s['compensation'], 2);
        $s['profit'] = round($s['payout'] - (float) $s['cost'] - (float) ($s['tax'] ?? 0) - (float) ($s['vat'] ?? 0), 2);
        $rev = (float) $s['revenue'] + (float) $s['returns'];
        $s['margin'] = $rev > 0 ? round($s['profit'] / $rev * 100, 1) : 0.0;
        return $s;
    }

    /**
     * Прибыль по SKU за период с ABC-анализом (по выручке и по прибыли).
     * @return array{rows: array, abc_revenue: array, abc_profit: array}
     */
    public static function sku(array $storeIds, string $from, string $to, string $sort = 'profit', int $limit = 300): array
    {
        $a = self::aggregate($storeIds, $from, $to, null, true);
        $bySku = $a['by_sku'];
        if (!$bySku) {
            return ['rows' => [], 'abc_revenue' => [], 'abc_profit' => [], 'source' => $a['source']];
        }
        $in = implode(',', array_map('intval', $storeIds));
        $prod = [];
        foreach (DB::all("SELECT sku, store_id, name, offer_id, image, price, cost_price FROM oz_products WHERE store_id IN ($in)") as $p) {
            $prod[(int) $p['sku']] ??= $p;
        }
        $rows = [];
        foreach ($bySku as $sku => $s) {
            $p = $prod[$sku] ?? null;
            $s['name'] = $p['name'] ?? null;
            $s['offer_id'] = $p['offer_id'] ?? null;
            $s['image'] = $p['image'] ?? null;
            $s['price'] = $p['price'] ?? null;
            $s['cost_price'] = $p['cost_price'] ?? null;
            $s['store_id'] = $p['store_id'] ?? null;
            if ($s['qty'] === 0 && !empty($s['revenue']) && !empty($p['price'])) {
                $s['qty'] = (int) round($s['revenue'] / (float) $p['price']);
            }
            $s['margin'] = ((float) $s['revenue'] + (float) $s['returns']) > 0
                ? round($s['profit'] / ((float) $s['revenue'] + (float) $s['returns']) * 100, 1) : 0.0;
            $rows[] = $s;
        }
        $sorters = [
            'profit' => static fn($x, $y) => $y['profit'] <=> $x['profit'],
            'revenue' => static fn($x, $y) => $y['revenue'] <=> $x['revenue'],
            'margin' => static fn($x, $y) => $y['margin'] <=> $x['margin'],
            'qty' => static fn($x, $y) => $y['qty'] <=> $x['qty'],
            'loss' => static fn($x, $y) => $x['profit'] <=> $y['profit'],
        ];
        usort($rows, $sorters[$sort] ?? $sorters['profit']);
        $rows = array_slice($rows, 0, $limit);
        return ['rows' => $rows, 'abc_revenue' => self::abc($rows, 'revenue'), 'abc_profit' => self::abc($rows, 'profit'), 'source' => $a['source']];
    }

    /** ABC: накопленная доля до 80% — A, до 95% — B, остальное — C. */
    private static function abc(array $rows, string $field): array
    {
        $vals = array_map(static fn($r) => max(0.0, (float) $r[$field]), $rows);
        $total = array_sum($vals);
        if ($total <= 0) {
            return [];
        }
        arsort($vals);
        $acc = 0.0;
        $out = [];
        foreach ($vals as $sku => $v) {
            $acc += $v;
            $share = $acc / $total;
            $out[$sku] = $share <= 0.8 ? 'A' : ($share <= 0.95 ? 'B' : 'C');
        }
        return $out;
    }

    /**
     * ОПИУ по неделям или месяцам: те же показатели, что в сводке, но строками по периодам.
     * @return array{group: string, rows: array, metrics: array}
     */
    public static function opiu(array $storeIds, string $from, string $to, string $group = 'month'): array
    {
        $a = self::aggregate($storeIds, $from, $to, null, false);
        $rows = [];
        foreach ($a['months'] as $ym => $m) {
            $m = self::finalize($m);
            $m['period'] = $ym;
            $rows[$ym] = $m;
        }
        if ($group === 'week') {
            // Пересобираем по неделям из начислений
            $rows = self::weeklyRows($storeIds, $from, $to);
        }
        return ['group' => $group, 'rows' => array_values($rows), 'metrics' => self::METRICS, 'source' => $a['source']];
    }

    /**
     * Налог и НДС по периодам: от налоговой базы каждого магазина по его ставкам.
     * @return array<string, array{tax: float, vat: float, base: float}>
     */
    private static function taxByPeriod(string $in, string $from, string $to, string $periodExpr): array
    {
        $rates = [];
        foreach (DB::all("SELECT id, tax_rate, vat_rate FROM stores WHERE id IN ($in)") as $st) {
            $rates[(int) $st['id']] = $st;
        }
        $out = [];
        foreach (DB::all("SELECT store_id, $periodExpr p, COALESCE(SUM(" . self::taxBaseSql() . "),0) base FROM oz_accruals
            WHERE store_id IN ($in) AND day BETWEEN ? AND ? AND kind = 'sale' GROUP BY store_id, p", [$from, $to]) as $r) {
            $st = $rates[(int) $r['store_id']] ?? [];
            $base = (float) $r['base'];
            $vatPct = (float) ($st['vat_rate'] ?? 0);
            $taxPct = (float) ($st['tax_rate'] ?? 6);
            $v = $vatPct > 0 ? $base * $vatPct / (100 + $vatPct) : 0.0;
            $p = (string) $r['p'];
            $out[$p] ??= ['tax' => 0.0, 'vat' => 0.0, 'base' => 0.0];
            $out[$p]['tax'] += ($base - $v) * $taxPct / 100;
            $out[$p]['vat'] += $v;
            $out[$p]['base'] += $base;
        }
        return $out;
    }

    private static function blankWeek(string $wk): array
    {
        return ['period' => $wk, 'revenue' => 0, 'returns' => 0, 'commission' => 0, 'bonus' => 0, 'stars' => 0,
            'coinvest' => 0, 'compensation' => 0, 'categories' => [], 'qty' => 0, 'cost' => 0, 'tax' => 0, 'vat' => 0,
            'expenses' => 0, 'weekly_expenses' => 0, 'returns_sum' => 0, 'returns_qty' => 0, 'disposed_qty' => 0];
    }

    /**
     * Утилизированные единицы по SKU и периодам: строка начисления «Утилизация» — одна единица
     * (отмена начисления — минус единица).
     * @return array<int, array{p: string, sku: int, n: int}>
     */
    private static function disposedRows(string $in, string $from, string $to, string $periodExpr): array
    {
        $out = [];
        foreach (DB::all("SELECT $periodExpr p, sku, type_name, SUM(CASE WHEN amount < 0 THEN 1 WHEN amount > 0 THEN -1 ELSE 0 END) n
            FROM oz_accruals WHERE store_id IN ($in) AND day BETWEEN ? AND ? AND kind IN ('fee','delivery','non_item') AND sku > 0
            GROUP BY p, sku, type_name", [$from, $to]) as $r) {
            if ((int) $r['n'] !== 0 && self::category((string) $r['type_name']) === 'utilization') {
                $out[] = ['p' => (string) $r['p'], 'sku' => (int) $r['sku'], 'n' => (int) $r['n']];
            }
        }
        return $out;
    }

    /** ОПИУ по неделям (понедельник — начало недели). */
    private static function weeklyRows(array $storeIds, string $from, string $to): array
    {
        $in = implode(',', array_map('intval', $storeIds));
        $rows = [];
        $sale = DB::all("SELECT DATE_FORMAT(day - INTERVAL WEEKDAY(day) DAY, '%Y-%m-%d') wk,
                COALESCE(SUM(" . self::revSql() . "),0) rev, COALESCE(SUM(" . self::commSql() . "),0) comm,
                COALESCE(SUM(" . self::bonusSql() . "),0) bonus, COALESCE(SUM(coinvestment),0) coinv,
                COALESCE(SUM(CASE WHEN sale_amount + bonus < 0 THEN " . self::revSql() . " ELSE 0 END),0) ret_sum,
                COALESCE(SUM(CASE WHEN sale_amount + bonus < 0 THEN ABS(qty) ELSE 0 END),0) ret_qty
            FROM oz_accruals WHERE store_id IN ($in) AND day BETWEEN ? AND ? AND kind = 'sale' GROUP BY wk", [$from, $to]);
        foreach ($sale as $r) {
            $wk = (string) $r['wk'];
            $rows[$wk] ??= self::blankWeek($wk);
            $rows[$wk]['revenue'] += (float) $r['rev'];
            $rows[$wk]['commission'] += (float) $r['comm'];
            $rows[$wk]['bonus'] += (float) $r['bonus'];
            $rows[$wk]['coinvest'] += (float) $r['coinv'];
            $rows[$wk]['returns_sum'] += (float) $r['ret_sum'];
            $rows[$wk]['returns_qty'] += (int) $r['ret_qty'];
        }
        $fees = DB::all("SELECT DATE_FORMAT(day - INTERVAL WEEKDAY(day) DAY, '%Y-%m-%d') wk, type_name, COALESCE(SUM(amount),0) amt
            FROM oz_accruals WHERE store_id IN ($in) AND day BETWEEN ? AND ? AND kind IN ('fee','delivery','non_item','container')
            GROUP BY wk, type_name", [$from, $to]);
        foreach ($fees as $r) {
            $wk = (string) $r['wk'];
            $rows[$wk] ??= self::blankWeek($wk);
            $cat = self::category((string) $r['type_name']);
            $rows[$wk]['categories'][$cat] = ($rows[$wk]['categories'][$cat] ?? 0) + (float) $r['amt'];
        }
        // Количество и себестоимость по неделям (как в сводке: количество × себестоимость SKU)
        $prodCosts = [];
        foreach (DB::all("SELECT sku, cost_price FROM oz_products WHERE store_id IN ($in) AND cost_price IS NOT NULL AND cost_price > 0") as $p) {
            $prodCosts[(int) $p['sku']][] = (float) $p['cost_price'];
        }
        foreach (DB::all("SELECT DATE_FORMAT(day - INTERVAL WEEKDAY(day) DAY, '%Y-%m-%d') wk, sku, COALESCE(SUM(" . self::qtySql() . "),0) q
            FROM oz_accruals WHERE store_id IN ($in) AND day BETWEEN ? AND ? AND kind = 'sale' GROUP BY wk, sku", [$from, $to]) as $r) {
            $wk = (string) $r['wk'];
            if (!isset($rows[$wk])) {
                continue;
            }
            $rows[$wk]['qty'] += (int) $r['q'];
            foreach ($prodCosts[(int) $r['sku']] ?? [] as $unitCost) {
                $rows[$wk]['cost'] += (int) $r['q'] * $unitCost;
            }
        }
        // Себестоимость утилизированного товара по неделям
        foreach (self::disposedRows($in, $from, $to, "DATE_FORMAT(day - INTERVAL WEEKDAY(day) DAY, '%Y-%m-%d')") as $r) {
            $wk = (string) $r['p'];
            $rows[$wk] ??= self::blankWeek($wk);
            $rows[$wk]['disposed_qty'] += (int) $r['n'];
            foreach ($prodCosts[(int) $r['sku']] ?? [] as $unitCost) {
                $rows[$wk]['cost'] += (int) $r['n'] * $unitCost;
            }
        }
        foreach (self::taxByPeriod($in, $from, $to, "DATE_FORMAT(day - INTERVAL WEEKDAY(day) DAY, '%Y-%m-%d')") as $wk => $t) {
            if (isset($rows[$wk])) {
                $rows[$wk]['tax'] = round($t['tax'], 2);
                $rows[$wk]['vat'] = round($t['vat'], 2);
                $rows[$wk]['tax_base'] = round($t['base'], 2);
            }
        }
        ksort($rows);
        return array_map(static fn($r) => self::finalize($r), $rows);
    }

    /**
     * Детализация по отправлениям: начисления и реализация по каждому отправлению.
     * @return array{rows: array, source: string}
     */
    public static function postings(array $storeIds, string $from, string $to, int $limit = 300): array
    {
        if (!$storeIds) {
            return ['rows' => [], 'source' => 'none'];
        }
        $in = implode(',', array_map('intval', $storeIds));
        $rows = DB::all("SELECT posting_number, COUNT(*) n, COALESCE(SUM(" . self::revSql() . "),0) revenue,
                COALESCE(SUM(" . self::commSql() . "),0) commission,
                COALESCE(SUM(" . self::bonusSql() . "),0) bonus, COALESCE(SUM(coinvestment),0) coinvest, MIN(day) first_day, MAX(day) last_day
            FROM oz_accruals WHERE store_id IN ($in) AND day BETWEEN ? AND ? AND kind = 'sale' AND posting_number IS NOT NULL
            GROUP BY posting_number ORDER BY revenue DESC LIMIT " . (int) $limit, [$from, $to]);
        if ($rows) {
            $numbers = array_column($rows, 'posting_number');
            $fees = [];
            foreach ($rows as $r) {
                $fees[$r['posting_number']] = 0.0;
            }
            if ($numbers) {
                $ql = DB::all("SELECT posting_number, COALESCE(SUM(amount),0) amt FROM oz_accruals
                    WHERE store_id IN ($in) AND day BETWEEN ? AND ? AND kind IN ('fee','delivery') AND posting_number IN ('"
                    . implode("','", array_map(static fn($n) => str_replace("'", "''", (string) $n), $numbers)) . "')
                    GROUP BY posting_number", [$from, $to]);
                foreach ($ql as $q) {
                    $fees[(string) $q['posting_number']] = (float) $q['amt'];
                }
            }
            foreach ($rows as &$r) {
                $r['fees'] = round($fees[(string) $r['posting_number']] ?? 0, 2);
                // баллы и программы партнёров уже внутри выручки — к выплате не добавляем, как в сводке
                $r['payout'] = round((float) $r['revenue'] + (float) $r['commission'] + $r['fees'], 2);
            }
            unset($r);
            return ['rows' => $rows, 'source' => 'accruals'];
        }
        $rows = DB::all("SELECT posting_number, MAX(order_date) order_date, COALESCE(SUM(sales_total),0) revenue,
                COALESCE(SUM(return_total),0) returns, COALESCE(SUM(sales_commission),0) commission,
                COALESCE(SUM(delivery_total),0) delivery
            FROM oz_realization WHERE store_id IN ($in) AND month BETWEEN ? AND ? AND posting_number IS NOT NULL
            GROUP BY posting_number ORDER BY revenue DESC LIMIT " . (int) $limit, [substr($from, 0, 7), substr($to, 0, 7)]);
        foreach ($rows as &$r) {
            $r['fees'] = round((float) $r['delivery'] + (float) $r['returns'], 2);
            $r['payout'] = round((float) $r['revenue'] + (float) $r['commission'] + $r['fees'], 2);
        }
        unset($r);
        return ['rows' => $rows, 'source' => 'realization'];
    }

    /** Отчёты Ozon по месяцам (реализация): строки и суммы — для сверки. */
    public static function realizationMonths(array $storeIds, string $from, string $to): array
    {
        if (!$storeIds) {
            return [];
        }
        $in = implode(',', array_map('intval', $storeIds));
        return DB::all("SELECT month, COUNT(*) rows_count, COALESCE(SUM(sales_qty),0) qty, COALESCE(SUM(sales_total),0) sales,
                COALESCE(SUM(return_total),0) returns, COALESCE(SUM(sales_commission),0) commission,
                COALESCE(SUM(delivery_total),0) delivery, COUNT(DISTINCT posting_number) postings
            FROM oz_realization WHERE store_id IN ($in) AND month BETWEEN ? AND ? GROUP BY month ORDER BY month DESC",
            [substr($from, 0, 7), substr($to, 0, 7)]);
    }

    /** Реклама по SKU из Performance API за период. */
    public static function ads(array $storeIds, string $from, string $to, int $limit = 200): array
    {
        if (!$storeIds) {
            return ['rows' => [], 'total' => 0.0];
        }
        $in = implode(',', array_map('intval', $storeIds));
        $rows = DB::all("SELECT sku, MAX(campaign_name) campaign, COALESCE(SUM(spend),0) spend, COALESCE(SUM(clicks),0) clicks,
                COALESCE(SUM(orders),0) orders, COALESCE(SUM(revenue),0) revenue
            FROM oz_ads WHERE store_id IN ($in) AND day BETWEEN ? AND ? GROUP BY sku ORDER BY spend DESC LIMIT " . (int) $limit, [$from, $to]);
        $total = (float) DB::value("SELECT COALESCE(SUM(spend),0) FROM oz_ads WHERE store_id IN ($in) AND day BETWEEN ? AND ?", [$from, $to]);
        return ['rows' => $rows, 'total' => $total];
    }

    /** Категории — подписанные строки для таблиц. */
    public static function categories(): array
    {
        return self::CATEGORIES;
    }
}
