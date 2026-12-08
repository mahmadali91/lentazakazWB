<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;

/**
 * Инструменты API/MCP по магазинам Ozon (в общем списке — с префиксом ozon_, см. ApiTools) — только чтение.
 * Ключ создаётся владельцем кабинета; доступ — ко всем магазинам его кабинета.
 */
final class OzonApiTools
{
    /** @return array<int, array{name:string, description:string, inputSchema:array}> */
    public static function definitions(array $account): array
    {
        $store = ['type' => 'string', 'description' => 'ID магазина (необязательно, по умолчанию — все магазины кабинета)'];
        $period = ['type' => 'string', 'description' => 'Период: today, yesterday, 7d, 30d, custom (с from/to), либо ГГГГ-ММ для финансов'];
        $from = ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД (для period=custom)'];
        $to = ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД'];
        $defs = [
            ['name' => 'account_info', 'description' => 'Кабинет, тариф, магазины Ozon, доступные разделы ключа и ошибки синхронизации', 'properties' => []],
            ['name' => 'orders_summary', 'description' => 'KPI ленты заказов: отправления, доставлено, отмены, возвраты, средний чек, прибыль ≈, топ товаров, график',
                'properties' => ['period' => $period, 'from' => $from, 'to' => $to, 'store_id' => $store, 'scheme' => ['type' => 'string', 'description' => 'FBS, FBO, RFBS, SELLER (все схемы продавца)']]],
            ['name' => 'list_orders', 'description' => 'Отправления с товарами и расчётом прибыли по каждому SKU',
                'properties' => ['period' => $period, 'from' => $from, 'to' => $to, 'store_id' => $store, 'status' => ['type' => 'string', 'description' => 'created, delivering, delivered, cancelled, returned'], 'q' => ['type' => 'string', 'description' => 'Поиск: номер отправления, заказа, артикул, SKU, название, город'], 'limit' => ['type' => 'integer', 'description' => 'До 200']]],
            ['name' => 'products', 'description' => 'Товары кабинета: цена, себестоимость, тарифы Ozon, остатки, продажи за 30 дней',
                'properties' => ['store_id' => $store, 'q' => ['type' => 'string', 'description' => 'Поиск по названию, артикулу, бренду, SKU'], 'limit' => ['type' => 'integer', 'description' => 'До 500']]],
            ['name' => 'prices_margin', 'description' => 'Анализ цены и маржи по SKU: комиссия Ozon, логистика, налог, себестоимость, маржа FBO/FBS, цена под целевую маржу',
                'properties' => ['store_id' => $store, 'q' => ['type' => 'string'], 'scheme' => ['type' => 'string', 'description' => 'fbo или fbs'], 'limit' => ['type' => 'integer', 'description' => 'До 500']]],
            ['name' => 'finance_summary', 'description' => 'Чистая прибыль по данным Ozon за период: выручка, комиссия, логистика, реклама, услуги, к оплате, себестоимость, налоги, маржа',
                'properties' => ['period' => $period, 'from' => $from, 'to' => $to, 'store_id' => $store]],
            ['name' => 'finance_opiu', 'description' => 'ОПИУ по неделям или месяцам: те же статьи, что в сводке, строками по периодам',
                'properties' => ['period' => $period, 'from' => $from, 'to' => $to, 'store_id' => $store, 'group' => ['type' => 'string', 'description' => 'week или month']]],
            ['name' => 'finance_sku', 'description' => 'Прибыль по SKU с ABC-анализом (по выручке и по прибыли)',
                'properties' => ['period' => $period, 'from' => $from, 'to' => $to, 'store_id' => $store, 'sort' => ['type' => 'string', 'description' => 'profit, revenue, margin, qty, loss'], 'limit' => ['type' => 'integer']]],
            ['name' => 'finance_accruals', 'description' => 'Начисления Ozon по названиям и статьям за период (логистика, хранение, продвижение, компенсации и т. д.)',
                'properties' => ['period' => $period, 'from' => $from, 'to' => $to, 'store_id' => $store]],
            ['name' => 'finance_reports', 'description' => 'Отчёты Ozon по месяцам (реализация) и сгенерированные отчёты (хранение/размещение)',
                'properties' => ['store_id' => $store]],
            ['name' => 'finance_posting', 'description' => 'Начисления и реализация по одному отправлению',
                'properties' => ['posting_number' => ['type' => 'string', 'description' => 'Номер отправления Ozon'], 'store_id' => $store]],
            ['name' => 'ads', 'description' => 'Реклама Ozon Performance API: расходы по SKU за период',
                'properties' => ['period' => $period, 'from' => $from, 'to' => $to, 'store_id' => $store]],
            ['name' => 'sync_status', 'description' => 'Состояние синхронизации: когда обновлялись отправления, товары, цены, финансы, ошибки, журнал',
                'properties' => ['store_id' => $store, 'log_limit' => ['type' => 'integer', 'description' => 'Сколько строк журнала (до 50)']]],
            ['name' => 'admin_overview', 'description' => 'Только для администратора: клиенты, магазины, ошибки, платежи',
                'properties' => ['limit' => ['type' => 'integer']]],
        ];
        return array_map(static function (array $d): array {
            $props = [];
            foreach ($d['properties'] as $k => $v) {
                $props[$k] = $v;
            }
            return ['name' => $d['name'], 'description' => $d['description'], 'inputSchema' => ['type' => 'object', 'properties' => $props ?: new \stdClass()]];
        }, $defs);
    }

    public static function call(string $name, array $a, array $account): array
    {
        $plan = Plans::forUser($account);
        $storeIds = self::storeIds($a, $account, $plan);
        $sort = in_array($a['sort'] ?? 'profit', ['profit', 'revenue', 'margin', 'qty', 'loss'], true) ? (string) $a['sort'] : 'profit';
        $limit = min(500, max(1, (int) ($a['limit'] ?? 300)));
        $group = ($a['group'] ?? 'month') === 'week' ? 'week' : 'month';
        $logLimit = min(50, max(1, (int) ($a['log_limit'] ?? 10)));
        $defs = [
            'account_info' => fn() => self::accountInfo($account, $plan, $storeIds),
            'orders_summary' => fn() => self::ordersSummary($a, $account, $plan, $storeIds),
            'list_orders' => fn() => self::listOrders($a, $account, $plan, $storeIds),
            'products' => fn() => self::products($a, $account, $plan, $storeIds),
            'prices_margin' => fn() => self::pricesMargin($a, $account, $plan, $storeIds),
            'finance_summary' => fn() => self::finance(fn(string $f, string $t) => self::financeSummary($f, $t, $account, $storeIds), $a),
            'finance_opiu' => fn() => self::finance(fn(string $f, string $t) => OzonFinance::opiu($storeIds, $f, $t, $group), $a),
            'finance_sku' => fn() => self::finance(fn(string $f, string $t) => OzonFinance::sku($storeIds, $f, $t, $sort, $limit), $a),
            'finance_accruals' => fn() => self::finance(fn(string $f, string $t) => self::accruals($f, $t, $storeIds), $a),
            'finance_reports' => fn() => self::reports($storeIds),
            'finance_posting' => fn() => self::postingDetail((string) ($a['posting_number'] ?? ''), $storeIds),
            'ads' => fn() => self::finance(fn(string $f, string $t) => OzonFinance::ads($storeIds, $f, $t, 500), $a),
            'sync_status' => fn() => self::syncStatus($storeIds, $logLimit),
            'admin_overview' => fn() => self::adminOverview($account, min(200, max(1, (int) ($a['limit'] ?? 50)))),
        ];
        if (!isset($defs[$name])) {
            throw new \InvalidArgumentException('Неизвестный инструмент: ' . $name);
        }
        return $defs[$name]();
    }

    /** Магазины кабинета (с учётом store_id из параметров). */
    private static function storeIds(array $a, array $account, array $plan): array
    {
        $ids = StoreService::visibleIds((int) $account['id'], $plan, null, 'ozon');
        $want = (int) ($a['store_id'] ?? 0);
        if ($want > 0) {
            if (!in_array($want, $ids, true)) {
                throw new \InvalidArgumentException('Магазин ' . $want . ' не принадлежит кабинету.');
            }
            return [$want];
        }
        return $ids;
    }

    /** Период из параметров периода (для заказов) — как в ленте. */
    private static function periodBounds(array $a, ?array $plan = null): array
    {
        $code = (string) ($a['period'] ?? '7d');
        $maxDays = (int) ($plan['history_days'] ?? 31);
        $minFrom = strtotime('today') - ($maxDays - 1) * 86400;
        switch ($code) {
            case 'today':
                $from = strtotime('today');
                $to = time();
                break;
            case 'yesterday':
                $from = strtotime('yesterday');
                $to = strtotime('today') - 1;
                break;
            case '7d':
                $from = strtotime('today') - 6 * 86400;
                $to = time();
                break;
            case '30d':
                $from = strtotime('today') - 29 * 86400;
                $to = time();
                break;
            case 'custom':
                $from = strtotime((string) ($a['from'] ?? date('Y-m-d'))) ?: strtotime('today');
                $to = (strtotime((string) ($a['to'] ?? date('Y-m-d'))) ?: time()) + 86399;
                break;
            default:
                $from = strtotime('today') - 6 * 86400;
                $to = time();
        }
        $from = max($from, $minFrom);
        return ['from' => date('Y-m-d H:i:s', $from), 'to' => date('Y-m-d H:i:s', max($from, $to)),
            'status' => (string) ($a['status'] ?? ''), 'scheme' => (string) ($a['scheme'] ?? ''), 'q' => (string) ($a['q'] ?? ''),
            'period' => $code, 'date_by' => in_array((string) ($a['status'] ?? ''), ['delivered', 'cancelled', 'returned'], true) ? 'status' : ''];
    }

    /** Период для финансов: ГГГГ-ММ, w4, w12, all или from/to. */
    private static function financePeriod(array $a): array
    {
        if (!empty($a['from']) && !empty($a['to'])) {
            return ['from' => substr((string) $a['from'], 0, 10), 'to' => substr((string) $a['to'], 0, 10)];
        }
        return OzonFinance::period((string) ($a['period'] ?? 'w12'));
    }

    private static function finance(callable $fn, array $a): array
    {
        $p = self::financePeriod($a);
        $data = $fn($p['from'], $p['to']);
        return ['period' => $p] + $data;
    }

    private static function accountInfo(array $account, array $plan, array $storeIds): array
    {
        $in = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
        $stores = DB::all("SELECT id, name, client_id, seller_name, seller_tin, currency, is_premium, is_active, roles,
                fbs_ok_at, fbo_ok_at, returns_ok_at, cards_ok_at, prices_ok_at, stocks_ok_at, fin_ok_at, accr_ok_at, last_error, last_error_at
            FROM stores WHERE id IN ($in) ORDER BY id");
        return [
            'account' => ['id' => (int) $account['id'], 'email' => $account['email'], 'name' => $account['name']],
            'plan' => ['code' => $plan['code'], 'name' => $plan['name'], 'expires_at' => $plan['expires_at'], 'history_days' => $plan['history_days'],
                'sync_minutes' => $plan['sync_minutes'], 'profit' => !empty($plan['profit']), 'finance' => !empty($plan['finance'])],
            'stores' => array_map(static fn($s) => $s + [
                'client_id' => $s['client_id'] !== '' ? substr((string) $s['client_id'], 0, 4) . '…' : '',
                'scopes' => OzonStores::scopes($s),
            ], $stores),
            'note' => 'Данные только для чтения. Суммы — в валюте магазина (обычно ₽).',
        ];
    }

    private static function ordersSummary(array $a, array $account, array $plan, array $storeIds): array
    {
        self::requireProfit($plan);
        $f = self::periodBounds($a, $plan);
        $profit = OzonUnitEcon::settings($account);
        $kpi = OzonPostings::kpi($storeIds, $f, $profit);
        return ['period' => $f, 'kpi' => $kpi, 'chart' => OzonPostings::chart($storeIds, $f),
            'top_products' => OzonPostings::topProducts($storeIds, $f, 10), 'labels' => self::orderLabels()];
    }

    private static function listOrders(array $a, array $account, array $plan, array $storeIds): array
    {
        $f = self::periodBounds($a, $plan);
        $profit = !empty($plan['profit']) ? OzonUnitEcon::settings($account) : null;
        $limit = min(200, max(1, (int) ($a['limit'] ?? 50)));
        return ['period' => $f, 'orders' => OzonPostings::list($storeIds, $f, $limit, null, null, $profit), 'labels' => self::orderLabels()];
    }

    private static function products(array $a, array $account, array $plan, array $storeIds): array
    {
        $res = OzonProducts::page($storeIds, (string) ($a['q'] ?? ''), min(500, max(1, (int) ($a['limit'] ?? 100))), 0);
        $settings = OzonUnitEcon::settings($account);
        $target = (float) $settings['margin'];
        $stores = [];
        foreach (DB::all('SELECT * FROM stores WHERE id IN (' . ($storeIds ? implode(',', array_map('intval', $storeIds)) : '0') . ')') as $s) {
            $stores[(int) $s['id']] = $s;
        }
        $rows = [];
        foreach ($res['rows'] as $p) {
            $p['margin'] = OzonUnitEcon::priceCases($p, $stores[(int) $p['store_id']] ?? [], $settings, $target);
            $rows[] = $p;
        }
        return ['total' => $res['total'], 'products' => $rows];
    }

    private static function pricesMargin(array $a, array $account, array $plan, array $storeIds): array
    {
        self::requireProfit($plan);
        $settings = OzonUnitEcon::settings($account);
        $target = (float) $settings['margin'];
        $mode = (string) ($a['scheme'] ?? 'fbo') === 'fbs' ? 'fbs' : 'fbo';
        $in = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
        $where = "pr.store_id IN ($in)";
        $params = [];
        if ((string) ($a['q'] ?? '') !== '') {
            $like = '%' . $a['q'] . '%';
            $where .= ' AND (pr.name LIKE ? OR pr.offer_id LIKE ? OR pr.brand LIKE ?)';
            $params = [$like, $like, $like];
        }
        $stores = [];
        foreach (DB::all("SELECT * FROM stores WHERE id IN ($in)") as $s) {
            $stores[(int) $s['id']] = $s;
        }
        $rows = [];
        foreach (DB::all("SELECT pr.*, s.name AS store_name FROM oz_products pr JOIN stores s ON s.id = pr.store_id
                WHERE $where ORDER BY pr.name LIMIT " . min(500, max(1, (int) ($a['limit'] ?? 100))), $params) as $p) {
            $c = OzonUnitEcon::priceCases($p, $stores[(int) $p['store_id']] ?? [], $settings, $target);
            $rows[] = ['sku' => (int) $p['sku'], 'offer_id' => $p['offer_id'], 'name' => $p['name'], 'store' => $p['store_name'],
                'price' => $p['price'], 'cost' => $p['cost_price'], 'margin' => $c[$mode]['margin'], 'profit' => $c[$mode]['profit'],
                'target_price' => $c[$mode]['target_price'], 'below_target' => $c[$mode]['below_target'], 'calc' => $c[$mode]];
        }
        return ['scheme' => $mode, 'target_margin_pct' => $target, 'rows' => $rows];
    }

    private static function financeSummary(string $from, string $to, array $account, array $storeIds): array
    {
        $data = OzonFinance::summary($storeIds, $from, $to, (int) $account['id']);
        return ['source' => $data['source'], 'totals' => $data['totals'], 'months' => $data['months'],
            'categories' => $data['categories'], 'labels' => OzonFinance::METRICS, 'category_labels' => OzonFinance::CATEGORIES, 'hints' => $data['hints']];
    }

    private static function accruals(string $from, string $to, array $storeIds): array
    {
        $data = OzonFinance::summary($storeIds, $from, $to, null);
        return ['by_type' => $data['by_type'], 'categories' => $data['categories'],
            'category_labels' => OzonFinance::CATEGORIES, 'source' => $data['source']];
    }

    private static function reports(array $storeIds): array
    {
        $in = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
        return ['realization' => OzonFinance::realizationMonths($storeIds, date('Y-m-01', strtotime('-11 months')), date('Y-m-d')),
            'generated' => DB::all("SELECT store_id, code, report_type, period_from, period_to, state, rows_count, file_url, created_at
                FROM oz_reports WHERE store_id IN ($in) ORDER BY created_at DESC LIMIT 50")];
    }

    private static function postingDetail(string $postingNumber, array $storeIds): array
    {
        if ($postingNumber === '') {
            throw new \InvalidArgumentException('Укажите posting_number.');
        }
        $in = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
        $posting = DB::one("SELECT * FROM oz_postings WHERE store_id IN ($in) AND posting_number = ? LIMIT 1", [$postingNumber]);
        if (!$posting) {
            throw new \InvalidArgumentException('Отправление ' . $postingNumber . ' не найдено в кабинете.');
        }
        return [
            'posting' => $posting,
            'items' => DB::all('SELECT * FROM oz_posting_items WHERE store_id = ? AND posting_id = ?', [$posting['store_id'], $posting['id']]),
            'accruals' => DB::all('SELECT day, kind, sku, type_name, amount, sale_amount, sale_price, seller_price, qty, commission, sale_commission, delivery, bonus, coinvestment
                FROM oz_accruals WHERE store_id = ? AND posting_number = ? ORDER BY day, id', [$posting['store_id'], $postingNumber]),
            'realization' => DB::all('SELECT month, row_no, sku, sales_qty, sales_total, sales_commission, delivery_total, return_qty, return_total
                FROM oz_realization WHERE store_id = ? AND posting_number = ? ORDER BY month, row_no', [$posting['store_id'], $postingNumber]),
        ];
    }

    private static function syncStatus(array $storeIds, int $logLimit): array
    {
        $in = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
        $stores = [];
        foreach (DB::all("SELECT * FROM stores WHERE id IN ($in) ORDER BY id") as $s) {
            $stores[] = [
                'id' => (int) $s['id'], 'name' => $s['name'], 'scopes' => OzonStores::scopes($s),
                'next' => ['fbs' => $s['fbs_next_at'], 'fbo' => $s['fbo_next_at'], 'returns' => $s['returns_next_at'], 'cards' => $s['cards_next_at'],
                    'prices' => $s['prices_next_at'], 'stocks' => $s['stocks_next_at'], 'fin' => $s['fin_next_at'], 'accr' => $s['accr_next_at'], 'ads' => $s['ads_next_at']],
                'last_ok' => ['fbs' => $s['fbs_ok_at'], 'fbo' => $s['fbo_ok_at'], 'returns' => $s['returns_ok_at'], 'cards' => $s['cards_ok_at'],
                    'prices' => $s['prices_ok_at'], 'stocks' => $s['stocks_ok_at'], 'fin' => $s['fin_ok_at'], 'accr' => $s['accr_ok_at'], 'ads' => $s['ads_ok_at']],
                'accrual_state' => json_decode((string) $s['accr_state'], true) ?: null,
                'last_error' => $s['last_error'], 'postings' => (int) DB::value('SELECT COUNT(*) FROM oz_postings WHERE store_id = ?', [$s['id']]),
                'accruals' => (int) DB::value('SELECT COUNT(*) FROM oz_accruals WHERE store_id = ?', [$s['id']]),
                'recent_log' => DB::all('SELECT created_at, source, ok, rows_count, message FROM sync_log WHERE store_id = ? ORDER BY id DESC LIMIT ' . $logLimit, [$s['id']]),
            ];
        }
        return ['cron_last_run' => DB::setting('cron_last_run'), 'stores' => $stores];
    }

    private static function adminOverview(array $account, int $limit): array
    {
        if ((int) $account['id'] !== 1 && $account['role'] !== 'admin') {
            throw new \InvalidArgumentException('Инструмент доступен только администратору сервиса.');
        }
        return [
            'counters' => DB::one('SELECT (SELECT COUNT(*) FROM users) users, (SELECT COUNT(*) FROM stores) stores,
                (SELECT COUNT(*) FROM oz_postings) postings, (SELECT COUNT(*) FROM oz_accruals) accruals') ?: [],
            'users' => DB::all("SELECT u.id, u.email, u.name, u.plan_code, u.plan_expires_at, u.is_blocked, u.created_at,
                    (SELECT COUNT(*) FROM stores s WHERE s.user_id = u.id) stores
                FROM users u ORDER BY u.created_at DESC LIMIT " . $limit),
            'errors' => DB::all("SELECT id, name, last_error, last_error_at FROM stores WHERE last_error IS NOT NULL ORDER BY last_error_at DESC LIMIT 50"),
            'payments' => DB::all('SELECT user_id, plan_code, amount, status, paid_at FROM payments ORDER BY id DESC LIMIT 50'),
        ];
    }

    private static function requireProfit(array $plan): void
    {
        if (empty($plan['profit'])) {
            throw new \InvalidArgumentException('Расчёт прибыли доступен на платных тарифах.');
        }
    }

    private static function orderLabels(): array
    {
        return ['orders' => 'Заказы', 'orders_sum' => 'Сумма заказов', 'buyout' => 'Доставлено', 'buyout_sum' => 'Сумма доставленного',
            'cancel' => 'Отмены', 'returns' => 'Возвраты', 'avg' => 'Средний чек', 'profit' => 'Прибыль ≈',
            'revenue' => 'Выручка', 'commission' => 'Комиссия Ozon', 'logistics' => 'Логистика', 'payout' => 'К оплате', 'margin' => 'Маржа'];
    }
}
