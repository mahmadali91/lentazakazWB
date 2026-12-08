<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\Plans;
use App\Services\OzonPostings;
use App\Services\StoreService;
use App\Services\OzonUnitEcon;

/** Лента отправлений Ozon (выбран магазин Ozon в переключателе «Кабинет»). */
final class OzonFeedController
{
    /**
     * Фильтры ленты: период, статус, схема, магазин, поиск.
     * @return array{0: int[], 1: array}
     */
    public static function filters(array $account, array $plan): array
    {
        $activeIds = StoreService::visibleIds((int) $account['id'], $plan, null, 'ozon');
        $storeIds = StoreService::pick($activeIds);
        $storeId = count($storeIds) === 1 && count($activeIds) > 1 ? $storeIds[0] : 0;

        $period = (string) input('period', 'today');
        $minFrom = strtotime('today') - ((int) $plan['history_days'] - 1) * 86400;
        switch ($period) {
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
                $from = strtotime((string) input('from', date('Y-m-d'))) ?: strtotime('today');
                $to = (strtotime((string) input('to', date('Y-m-d'))) ?: time()) + 86399;
                break;
            default:
                $period = 'today';
                $from = strtotime('today');
                $to = time();
        }
        $from = max($from, $minFrom);
        $f = [
            'period'  => $period,
            'from'    => date('Y-m-d H:i:s', $from),
            'to'      => date('Y-m-d H:i:s', max($from, $to)),
            'status'  => (string) input('status', ''),
            'scheme'  => (string) input('scheme', ''),
            'q'       => mb_substr((string) input('q', ''), 0, 100),
            'date_by' => in_array((string) input('status', ''), ['delivered', 'cancelled', 'returned'], true) ? 'status' : '',
            'store'   => $storeId,
        ];
        return [$storeIds, $f];
    }

    public static function profitSettings(array $account, array $plan): ?array
    {
        return !empty($plan['profit']) ? OzonUnitEcon::settings($account) : null;
    }

    public function index(): string
    {
        $user = Auth::require();
        $account = Auth::account();
        $plan = Plans::forUser($account);
        [$storeIds, $f] = self::filters($account, $plan);
        $activeIds = StoreService::visibleIds((int) $account['id'], $plan, null, 'ozon');
        $access = StoreService::memberAccess($user);
        $stores = array_values(array_filter(StoreService::forUser((int) $account['id']), static fn($s) => $access === null || in_array((int) $s['id'], $access, true)));
        $fxOn = fx_feed($account, $activeIds);
        return view('app/ozon/feed', [
            'fxOn'      => $fxOn,
            'title'     => 'Лента заказов Ozon',
            'user'      => $user,
            'plan'      => $plan,
            'stores'    => $stores,
            'activeIds' => $activeIds,
            'filters'   => $f,
            'cronLast'  => DB::setting('cron_last_run'),
            'nav'       => 'feed',
        ], 'app');
    }

    /** Выгрузка в CSV (открывается в Excel). */
    public function export(): never
    {
        Auth::require();
        $account = Auth::account();
        $plan = Plans::forUser($account);
        if (empty($plan['export'])) {
            flash('error', 'Выгрузка в Excel доступна на ' . (str_contains(Plans::namesWith('export'), ' и ') ? 'тарифах ' : 'тарифе ') . Plans::namesWith('export') . '.');
            redirect('/app/billing');
        }
        [$storeIds, $f] = self::filters($account, $plan);
        $profit = self::profitSettings($account, $plan);
        $name = 'postings_' . date('Y-m-d_H-i') . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Дата заказа', 'Статус', 'Дата статуса', 'Магазин', 'Схема', 'Номер отправления', 'Номер заказа',
            'Артикул продавца', 'SKU', 'Товар', 'Количество', 'Цена, ' . currency_sign(), 'Склад отправки', 'Город доставки', 'Регион',
            'B2B', 'Premium', 'Себестоимость, ' . currency_sign(), 'Прибыль (оценка), ' . currency_sign()], ';');
        foreach (OzonPostings::all($storeIds, $f, 50000, $profit) as $p) {
            $items = $p['items'] ?: [['offer' => '', 'sku' => '', 'name' => $p['title'], 'qty' => '', 'price' => $p['price'], 'cost' => null, 'profit' => $p['profit']]];
            foreach ($items as $i => $it) {
                fputcsv($out, [
                    $i === 0 ? date_ru($p['created_at']) : '',
                    $i === 0 ? $p['status_label'] . ($p['cancel_type'] ? " ({$p['cancel_type']})" : '') : '',
                    $i === 0 ? date_ru($p['status_at']) : '',
                    $p['store'],
                    $p['scheme_label'],
                    $p['posting_number'],
                    $p['order_number'],
                    $it['offer'] ?? '',
                    $it['sku'] ?? '',
                    $it['name'] ?? '',
                    $it['qty'] ?? '',
                    isset($it['price']) && $it['price'] !== null ? str_replace('.', ',', (string) $it['price']) : '',
                    $p['warehouse'],
                    $p['city'],
                    $p['district'],
                    $p['is_b2b'] ? 'да' : '',
                    $p['is_premium'] ? 'да' : '',
                    isset($it['cost']) && $it['cost'] !== null ? str_replace('.', ',', (string) $it['cost']) : '',
                    isset($it['profit']) && $it['profit'] !== null ? str_replace('.', ',', (string) $it['profit']) : '',
                ], ';');
            }
        }
        fclose($out);
        exit;
    }
}
