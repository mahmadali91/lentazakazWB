<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\Plans;
use App\Services\StoreService;

/**
 * Разделы для магазинов Ozon (выбран Ozon-магазин в переключателе «Кабинет»).
 * Этап 1: заглушка с состоянием подключения; лента, товары и финансы Ozon — этапы 3–5 (docs/OZON_PLAN.md).
 */
final class OzonController
{
    /** Если сейчас выбран магазин Ozon — страница раздела Ozon вместо WB. */
    public static function maybe(string $nav): ?string
    {
        if (StoreService::currentMarketplace() !== 'ozon') {
            return null;
        }
        return (new self())->soon($nav);
    }

    public function soon(string $nav): string
    {
        $user = Auth::require();
        $account = Auth::account();
        $plan = Plans::forUser($account);
        $ids = StoreService::current(StoreService::visibleIds((int) $account['id'], $plan, null, 'ozon'));
        $titles = ['feed' => 'Лента заказов', 'products' => 'Товары и прибыль', 'finance' => 'Финансы'];
        return view('app/ozon_soon', [
            'title'  => ($titles[$nav] ?? 'Ozon') . ' — Ozon',
            'user'   => $user,
            'plan'   => $plan,
            'stores' => $ids ? DB::all('SELECT * FROM stores WHERE id IN (' . implode(',', $ids) . ') ORDER BY id') : [],
            'section'=> $titles[$nav] ?? 'Раздел',
            'nav'    => $nav,
        ], 'app');
    }
}
