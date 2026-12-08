<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\OzonAds;
use App\Services\OzonFinance;
use App\Services\Plans;
use App\Services\StoreService;
use App\Services\OzonUnitEcon;

/** Финансы Ozon: сводка, ОПИУ, прибыль по SKU и ABC, детализация, отчёты, реклама, расходы. */
/** Финансы Ozon по начислениям и отчёту о реализации (выбран магазин Ozon). */
final class OzonFinanceController
{
    /** Вкладки раздела «Финансы». */
    public const TABS = ['' => 'Сводка', 'opiu' => 'ОПИУ', 'sku' => 'Товары и ABC', 'abc' => 'ABC', 'orders' => 'Детализация',
        'accruals' => 'Начисления', 'reports' => 'Отчёты Ozon', 'ads' => 'Реклама', 'expenses' => 'Расходы'];

    /** Категории операционных расходов (ручной ввод). */
    public const EXPENSE_CATEGORIES = ['Реклама вне Ozon', 'Зарплата', 'Аренда и склад', 'Упаковка', 'Доставка до склада',
        'Сервисы и подписки', 'Проценты по кредиту', 'Прочее'];

    /** @return array{0: array, 1: array, 2: int[]} */
    private function context(): array
    {
        Auth::require();
        $account = Auth::account();
        $plan = Plans::forUser($account);
        if (empty($plan['finance'])) {
            flash('error', 'Раздел «Финансы» доступен на тарифах ' . Plans::namesWith('finance') . '.');
            redirect('/app/billing');
        }
        $storeIds = StoreService::visibleIds((int) $account['id'], $plan, null, 'ozon');
        // Начисления Ozon приходят в валюте расчётов (обычно RUB), а цены кабинета могут быть в KGS/BYN — не смешиваем
        if ($storeIds) {
            $in = implode(',', array_map('intval', $storeIds));
            $fin = (string) (DB::value("SELECT fin_currency FROM stores WHERE id IN ($in) AND fin_currency IS NOT NULL AND fin_currency <> '' LIMIT 1") ?: 'RUB');
            currency_use($fin);
        }
        return [$account, $plan, $storeIds];
    }

    /** Период из запроса: w4, w12, all, месяцы, from/to. */
    private static function period(string $default = 'w12'): array
    {
        $code = (string) input('period', $default);
        if ($code === 'custom') {
            $from = (string) input('from', date('Y-m-01'));
            $to = (string) input('to', date('Y-m-d'));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
                $from = date('Y-m-01');
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
                $to = date('Y-m-d');
            }
            return ['code' => 'custom', 'from' => $from, 'to' => $to];
        }
        return OzonFinance::period($code);
    }

    public function index(): string
    {
        $user = Auth::require();
        [$account, $plan, $storeIds] = $this->context();
        $p = self::period('w12');
        $data = OzonFinance::summary($storeIds, $p['from'], $p['to'], (int) $account['id']);
        $settings = OzonUnitEcon::settings($account);
        // Показатели для интерактивного графика: по месяцам
        $series = [];
        foreach ($data['months'] as $ym => $m) {
            $series[] = [
                'k' => $ym, 'revenue' => round((float) $m['revenue'], 2), 'profit' => round((float) $m['profit'], 2),
                'payout' => round((float) $m['payout'], 2), 'cost' => round((float) $m['cost'], 2),
                'commission' => round(-(float) $m['commission'], 2),
                'logistics' => round(-((float) ($m['categories']['logistics'] ?? 0) + (float) ($m['categories']['last_mile'] ?? 0)), 2),
                'ads' => round(-(float) ($m['categories']['ads'] ?? 0), 2),
                'qty' => (int) $m['qty'], 'n' => 1,
                'margin' => (float) ($m['margin'] ?? 0),
            ];
        }
        $stores = [];
        foreach (DB::all('SELECT * FROM stores WHERE id IN (' . ($storeIds ? implode(',', array_map('intval', $storeIds)) : '0') . ')') as $s) {
            $stores[(int) $s['id']] = $s;
        }
        return view('app/ozon/finance', [
            'title'    => 'Финансы',
            'user'     => $user,
            'plan'     => $plan,
            'period'   => $p,
            'fin'      => $data,
            'series'   => $series,
            'settings' => $settings,
            'stores'   => $stores,
            'storeIds' => $storeIds,
            'tab'      => '',
            'nav'      => 'finance',
        ], 'app');
    }

    public function opiu(): string
    {
        $user = Auth::require();
        [$account, $plan, $storeIds] = $this->context();
        $p = self::period('w12');
        $group = (string) input('group', 'month') === 'week' ? 'week' : 'month';
        $data = OzonFinance::opiu($storeIds, $p['from'], $p['to'], $group);
        $summary = OzonFinance::summary($storeIds, $p['from'], $p['to'], (int) $account['id']);
        return view('app/ozon/finance/opiu', [
            'title'   => 'ОПИУ',
            'user'    => $user,
            'plan'    => $plan,
            'period'  => $p,
            'group'   => $group,
            'rows'    => $data['rows'],
            'data'    => $summary,
            'metrics' => OzonFinance::METRICS,
            'tab'     => 'opiu',
            'nav'     => 'finance',
        ], 'app');
    }

    public function sku(): string
    {
        $user = Auth::require();
        [$account, $plan, $storeIds] = $this->context();
        $p = self::period('w12');
        $sort = in_array((string) input('sort', 'profit'), ['profit', 'revenue', 'margin', 'qty', 'loss'], true) ? (string) input('sort', 'profit') : 'profit';
        $data = OzonFinance::sku($storeIds, $p['from'], $p['to'], $sort, 300);
        return view('app/ozon/finance/sku', [
            'title'      => 'Прибыль по товарам',
            'user'       => $user,
            'plan'       => $plan,
            'period'     => $p,
            'sort'       => $sort,
            'rows'       => $data['rows'],
            'abcRevenue' => $data['abc_revenue'],
            'abcProfit'  => $data['abc_profit'],
            'tab'     => 'sku',
            'source'     => $data['source'],
            'nav'        => 'finance',
        ], 'app');
    }

    public function abc(): string
    {
        $user = Auth::require();
        [$account, $plan, $storeIds] = $this->context();
        $p = self::period('w12');
        $data = OzonFinance::sku($storeIds, $p['from'], $p['to'], 'revenue', 500);
        $groups = ['A' => ['revenue' => 0.0, 'profit' => 0.0, 'qty' => 0, 'cnt' => 0], 'B' => ['revenue' => 0.0, 'profit' => 0.0, 'qty' => 0, 'cnt' => 0],
            'C' => ['revenue' => 0.0, 'profit' => 0.0, 'qty' => 0, 'cnt' => 0]];
        $byProfit = $data['abc_profit'];
        foreach ($data['rows'] as $i => $r) {
            $g = $data['abc_revenue'][$i] ?? 'C';
            $groups[$g]['revenue'] += (float) $r['revenue'];
            $groups[$g]['profit'] += (float) $r['profit'];
            $groups[$g]['qty'] += (int) $r['qty'];
            $groups[$g]['cnt']++;
        }
        return view('app/ozon/finance/abc', [
            'title'  => 'ABC-анализ',
            'user'   => $user,
            'plan'   => $plan,
            'period' => $p,
            'rows'   => $data['rows'],
            'groups' => $groups,
            'abcRevenue' => $data['abc_revenue'],
            'abcProfit'  => $byProfit,
            'tab'     => 'abc',
            'source' => $data['source'],
            'nav'    => 'finance',
        ], 'app');
    }

    public function orders(): string
    {
        $user = Auth::require();
        [$account, $plan, $storeIds] = $this->context();
        $p = self::period('w4');
        $data = OzonFinance::postings($storeIds, $p['from'], $p['to'], 300);
        return view('app/ozon/finance/orders', [
            'title'  => 'Детализация по отправлениям',
            'user'   => $user,
            'plan'   => $plan,
            'period' => $p,
            'rows'   => $data['rows'],
            'source' => $data['source'],
            'nav'    => 'finance',
        ], 'app');
    }

    public function accruals(): string
    {
        $user = Auth::require();
        [$account, $plan, $storeIds] = $this->context();
        $p = self::period('w4');
        $data = OzonFinance::summary($storeIds, $p['from'], $p['to'], (int) $account['id']);
        // Начисления по типам с человеческими подписями статей
        $types = [];
        foreach ($data['by_type'] as $name => $amount) {
            $cat = OzonFinance::category((string) $name);
            $types[] = ['name' => $name, 'category' => $cat, 'category_label' => OzonFinance::CATEGORIES[$cat] ?? $cat, 'amount' => (float) $amount];
        }
        usort($types, static fn($a, $b) => $a['amount'] <=> $b['amount']);
        return view('app/ozon/finance/accruals', [
            'title'   => 'Начисления Ozon',
            'user'    => $user,
            'plan'    => $plan,
            'period'  => $p,
            'types'   => $types,
            'tab'     => 'accruals',
            'fin'     => $data,
            'nav'     => 'finance',
        ], 'app');
    }

    public function reports(): string
    {
        $user = Auth::require();
        [$account, $plan, $storeIds] = $this->context();
        $p = self::period('all');
        $months = OzonFinance::realizationMonths($storeIds, $p['from'], $p['to']);
        $in = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
        $reports = DB::all("SELECT * FROM oz_reports WHERE store_id IN ($in) ORDER BY created_at DESC LIMIT 50");
        $errors = [];
        foreach (DB::all("SELECT id, name, last_error, last_error_at FROM stores WHERE id IN ($in)") as $s) {
            if ($s['last_error']) {
                $errors[] = $s['name'] . ': ' . $s['last_error'];
            }
        }
        $sync = [];
        foreach (DB::all("SELECT id, name, fin_ok_at, real_ok_at, accr_ok_at, accr_state FROM stores WHERE id IN ($in)") as $s) {
            $sync[] = $s + ['accr_state' => json_decode((string) $s['accr_state'], true) ?: []];
        }
        return view('app/ozon/finance/reports', [
            'title'   => 'Отчёты Ozon',
            'user'    => $user,
            'plan'    => $plan,
            'period'  => $p,
            'months'  => $months,
            'reports' => $reports,
            'errors'  => $errors,
            'sync'    => $sync,
            'tab'     => 'reports',
            'nav'     => 'finance',
        ], 'app');
    }

    public function ads(): string
    {
        $user = Auth::require();
        [$account, $plan, $storeIds] = $this->context();
        $p = self::period('w4');
        $data = OzonFinance::ads($storeIds, $p['from'], $p['to'], 300);
        $in = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
        $stores = DB::all("SELECT id, name, perf_client_id, ads_ok_at FROM stores WHERE id IN ($in)");
        $enabled = array_filter($stores, static fn($s) => !empty($s['perf_client_id']));
        return view('app/ozon/finance/ads', [
            'title'   => 'Реклама по SKU',
            'user'    => $user,
            'plan'    => $plan,
            'period'  => $p,
            'rows'    => $data['rows'],
            'total'   => $data['total'],
            'stores'  => $stores,
            'enabled' => $enabled,
            'tab'     => 'ads',
            'canEdit' => !Auth::isMember(),
            'nav'     => 'finance',
        ], 'app');
    }

    public function expenses(): string
    {
        $user = Auth::require();
        [$account, $plan, $storeIds] = $this->context();
        $p = self::period('w4');
        $in = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
        $rows = DB::all("SELECT e.*, s.name AS store_name FROM fin_expenses e LEFT JOIN stores s ON s.id = e.store_id
            WHERE e.user_id = ? AND e.marketplace = 'ozon' AND e.day BETWEEN ? AND ? ORDER BY e.day DESC, e.id DESC LIMIT 500", [(int) $account['id'], $p['from'], $p['to']]);
        $total = (float) DB::value("SELECT COALESCE(SUM(amount),0) FROM fin_expenses WHERE user_id = ? AND marketplace = 'ozon' AND day BETWEEN ? AND ?", [(int) $account['id'], $p['from'], $p['to']]);
        return view('app/ozon/finance/expenses', [
            'title'      => 'Операционные расходы',
            'user'       => $user,
            'plan'       => $plan,
            'period'     => $p,
            'rows'       => $rows,
            'total'      => $total,
            'categories' => self::EXPENSE_CATEGORIES,
            'stores'     => DB::all("SELECT id, name FROM stores WHERE id IN ($in) ORDER BY name"),
            'canEdit'    => Auth::canEdit(),
            'tab'     => 'expenses',
            'nav'        => 'finance',
        ], 'app');
    }

    public function addExpense(): never
    {
        Auth::requireEditor();
        $account = Auth::account();
        $plan = Plans::forUser($account);
        $storeIds = StoreService::visibleIds((int) $account['id'], $plan, null, 'ozon');
        $day = (string) input('day', date('Y-m-d'));
        $amount = str_replace([' ', ','], ['', '.'], (string) input('amount', ''));
        $category = mb_substr((string) input('category', 'Прочее'), 0, 80);
        $storeId = (int) input('store_id', 0);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !is_numeric($amount) || (float) $amount <= 0) {
            flash('error', 'Укажите дату и сумму расхода больше нуля.');
            redirect('/app/finance/expenses');
        }
        DB::insert('fin_expenses', [
            'user_id' => (int) $account['id'], 'store_id' => in_array($storeId, $storeIds, true) ? $storeId : null, 'marketplace' => 'ozon',
            'day' => $day, 'category' => $category, 'nm_id' => null, 'amount' => round((float) $amount, 2),
            'note' => mb_substr((string) input('note', ''), 0, 255) ?: null, 'created_at' => now(),
        ]);
        flash('success', 'Расход добавлен — чистая прибыль пересчитана.');
        redirect('/app/finance/expenses');
    }

    public function deleteExpense(string $id): never
    {
        Auth::requireEditor();
        $account = Auth::account();
        DB::exec("DELETE FROM fin_expenses WHERE id = ? AND user_id = ? AND marketplace = 'ozon'", [(int) $id, (int) $account['id']]);
        flash('success', 'Расход удалён.');
        redirect('/app/finance/expenses');
    }

    /** Выгрузка сводки по месяцам в CSV. */
    public function export(): never
    {
        [$account, $plan, $storeIds] = $this->context();
        if (empty($plan['export'])) {
            flash('error', 'Выгрузка доступна на тарифах ' . Plans::namesWith('export') . '.');
            redirect('/app/billing');
        }
        $p = self::period('all');
        $data = OzonFinance::summary($storeIds, $p['from'], $p['to'], (int) $account['id']);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="finance_' . $p['from'] . '_' . $p['to'] . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $cols = ['Месяц', 'Выручка', 'Возвраты', 'Комиссия Ozon', 'Логистика', 'Последняя миля', 'Обработка возвратов',
            'Эквайринг', 'Продвижение', 'Услуги FBO', 'Утилизация', 'Компенсации', 'Прочие услуги', 'К оплате',
            'Себестоимость', 'Налог', 'НДС', 'Расходы', 'Чистая прибыль', 'Маржа, %', 'Продаж, шт'];
        fputcsv($out, $cols, ';');
        $fmt = static fn($v) => str_replace('.', ',', (string) round((float) $v, 2));
        foreach ($data['months'] as $ym => $m) {
            $m = OzonFinance::finalize($m);
            fputcsv($out, [$ym, $fmt($m['revenue']), $fmt($m['returns']), $fmt(-$m['commission']),
                $fmt(-($m['categories']['logistics'] ?? 0)), $fmt(-($m['categories']['last_mile'] ?? 0)),
                $fmt(-($m['categories']['returns_processing'] ?? 0)), $fmt(-($m['categories']['acquiring'] ?? 0)),
                $fmt(-($m['categories']['ads'] ?? 0)), $fmt(-($m['categories']['fbo_services'] ?? 0)),
                $fmt(-($m['categories']['utilization'] ?? 0)), $fmt($m['compensation']),
                $fmt(-($m['categories']['other_services'] ?? 0)), $fmt($m['payout']), $fmt(-$m['cost']),
                $fmt(-$m['tax']), $fmt(-$m['vat']), $fmt(-$m['expenses']), $fmt($m['profit']), $fmt($m['margin']), (int) $m['qty']], ';');
        }
        fclose($out);
        exit;
    }
}
