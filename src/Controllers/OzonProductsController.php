<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\Plans;
use App\Services\OzonProducts;
use App\Services\StoreService;
use App\Services\OzonUnitEcon;

/** Товары и цены: себестоимость, тарифы Ozon, маржа, «цена под маржу». */
/** Товары Ozon: себестоимость по SKU, тарифы Ozon, «цены под маржу» (выбран магазин Ozon). */
final class OzonProductsController
{
    /** @return array{0: array, 1: array, 2: int[]} кабинет, тариф, id магазинов */
    private function context(): array
    {
        Auth::require();
        $account = Auth::account();
        $plan = Plans::forUser($account);
        return [$account, $plan, StoreService::pick(StoreService::visibleIds((int) $account['id'], $plan, null, 'ozon'))];
    }

    public function index(): string
    {
        $user = Auth::require();
        [$account, $plan, $storeIds] = $this->context();
        $q = mb_substr((string) input('q', ''), 0, 100);
        $onlyEmpty = (string) input('empty', '') === '1';
        $page = max(1, (int) input('page', 1));
        $per = 100;

        if ($onlyEmpty) {
            $ids = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
            $where = "pr.store_id IN ($ids) AND pr.cost_price IS NULL";
            $total = (int) DB::value("SELECT COUNT(*) FROM oz_products pr WHERE $where");
            $products = DB::all("SELECT pr.*, s.name AS store_name FROM oz_products pr JOIN stores s ON s.id = pr.store_id
                WHERE $where ORDER BY pr.name LIMIT " . $per . ' OFFSET ' . (($page - 1) * $per));
        } else {
            $res = OzonProducts::page($storeIds, $q, $per, ($page - 1) * $per);
            $products = $res['rows'];
            $total = $res['total'];
        }

        $settings = OzonUnitEcon::settings($account);
        $target = (float) ($settings['margin'] ?? 10);
        $stores = [];
        foreach (DB::all('SELECT * FROM stores WHERE id IN (' . ($storeIds ? implode(',', array_map('intval', $storeIds)) : '0') . ')') as $s) {
            $stores[(int) $s['id']] = $s;
        }
        foreach ($products as &$p) {
            $p['calc'] = OzonUnitEcon::priceCases($p, $stores[(int) $p['store_id']] ?? [], $settings, $target);
            $p['sold30'] = (int) ($p['sold30'] ?? 0);
            $p['revenue30'] = (float) ($p['revenue30'] ?? 0);
            $p['margin_fbo'] = $p['calc']['fbo']['margin'];
            $p['margin_fbs'] = $p['calc']['fbs']['margin'];
        }
        unset($p);

        $in = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
        $withCost = (int) DB::value("SELECT COUNT(*) FROM oz_products WHERE store_id IN ($in) AND cost_price IS NOT NULL");
        $totalAll = (int) DB::value("SELECT COUNT(*) FROM oz_products WHERE store_id IN ($in)");

        return view('app/ozon/products', [
            'title'       => 'Товары и цены',
            'user'        => $user,
            'plan'        => $plan,
            'products'    => $products,
            'settings'    => $settings,
            'target'      => $target,
            'canEdit'     => Auth::canEdit() && !empty($plan['profit']),
            'canSettings' => !Auth::isMember() && !empty($plan['profit']),
            'q'           => $q,
            'onlyEmpty'   => $onlyEmpty,
            'page'        => $page,
            'per'         => $per,
            'total'       => $total,
            'totalAll'    => $totalAll,
            'withCost'    => $withCost,
            'multi'       => count($storeIds) > 1,
            'stores'      => $stores,
            'nav'         => 'products',
        ], 'app');
    }

    /** Отдельная страница «Цены под маржу» — расчёт цены для целевой маржи по всем товарам. */
    public function prices(): string
    {
        $user = Auth::require();
        [$account, $plan, $storeIds] = $this->context();
        if (empty($plan['profit'])) {
            flash('error', 'Анализ цен и маржи доступен на тарифах с юнит-экономикой — ' . Plans::namesWith('profit') . '.');
            redirect('/app/billing');
        }
        $q = mb_substr((string) input('q', ''), 0, 100);
        $mode = (string) input('scheme', 'fbo') === 'fbs' ? 'fbs' : 'fbo';
        $sort = (string) input('sort', 'margin');
        $settings = OzonUnitEcon::settings($account);
        $target = (float) ($settings['margin'] ?? 10);

        $in = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
        $where = "pr.store_id IN ($in)";
        $params = [];
        if ($q !== '') {
            $where .= ' AND (pr.name LIKE ? OR pr.offer_id LIKE ? OR pr.brand LIKE ? OR CAST(pr.sku AS CHAR) = ?)';
            $like = '%' . $q . '%';
            $params = [$like, $like, $like, $q];
        }
        $rows = DB::all("SELECT pr.*, s.name AS store_name, s.tax_rate, s.vat_rate FROM oz_products pr JOIN stores s ON s.id = pr.store_id
            WHERE $where ORDER BY pr.name LIMIT 1000", $params);
        $stores = [];
        foreach (DB::all("SELECT * FROM stores WHERE id IN ($in)") as $s) {
            $stores[(int) $s['id']] = $s;
        }
        $list = [];
        foreach ($rows as $p) {
            $p['calc'] = OzonUnitEcon::priceCases($p, $stores[(int) $p['store_id']] ?? [], $settings, $target);
            $c = $p['calc'][$mode];
            $list[] = $p + ['m' => $c];
        }
        usort($list, static function ($a, $b) use ($sort) {
            return match ($sort) {
                'revenue' => ($b['price'] ?? 0) <=> ($a['price'] ?? 0),
                'below' => ((int) $b['m']['below_target']) <=> ((int) $a['m']['below_target']) ?: ($b['m']['margin'] ?? -999) <=> ($a['m']['margin'] ?? -999),
                'target_price' => ($b['m']['target_price'] ?? PHP_INT_MAX) <=> ($a['m']['target_price'] ?? PHP_INT_MAX),
                default => ($b['m']['margin'] ?? -999) <=> ($a['m']['margin'] ?? -999),
            };
        });
        $below = count(array_filter($list, static fn($p) => !empty($p['m']['below_target'])));
        $noCost = count(array_filter($list, static fn($p) => $p['cost_price'] === null));
        return view('app/ozon/prices', [
            'title'    => 'Цены под маржу',
            'user'     => $user,
            'plan'     => $plan,
            'rows'     => $list,
            'target'   => $target,
            'settings' => $settings,
            'mode'     => $mode,
            'sort'     => $sort,
            'q'        => $q,
            'below'    => $below,
            'noCost'   => $noCost,
            'canEdit'  => Auth::canEdit(),
            'multi'    => count($storeIds) > 1,
            'nav'      => 'prices',
        ], 'app');
    }

    private function requireEdit(): array
    {
        Auth::requireEditor();
        [$account, $plan] = $this->context();
        $storeIds = StoreService::visibleIds((int) $account['id'], $plan, null, 'ozon');
        if (empty($plan['profit'])) {
            flash('error', 'Себестоимость и расчёт прибыли доступны на платных тарифах.');
            redirect('/app/billing');
        }
        return [$account, $storeIds];
    }

    private static function num(mixed $v): ?float
    {
        $v = str_replace([' ', ','], ['', '.'], trim((string) $v));
        return $v === '' || !is_numeric($v) ? null : max(0.0, round((float) $v, 2));
    }

    /** Сохранение себестоимости: ключи полей вида "storeId_sku". */
    public function save(): never
    {
        [, $storeIds] = $this->requireEdit();
        $costs = (array) ($_POST['cost'] ?? []);
        $updated = 0;
        foreach ($costs as $key => $cost) {
            if (!preg_match('/^(\d+)_(\d+)$/', (string) $key, $m) || !in_array((int) $m[1], $storeIds, true)) {
                continue;
            }
            $updated += DB::exec('UPDATE oz_products SET cost_price = ? WHERE store_id = ? AND sku = ?',
                [self::num($cost), (int) $m[1], (int) $m[2]]);
        }
        // Сохранение из таблицы без перезагрузки страницы: отвечаем новой маржой строки
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            $account = Auth::account();
            $settings = OzonUnitEcon::settings($account);
            $target = (float) ($settings['margin'] ?? 10);
            $out = [];
            foreach (array_keys($costs) as $key) {
                if (!preg_match('/^(\d+)_(\d+)$/', (string) $key, $m) || !in_array((int) $m[1], $storeIds, true)) {
                    continue;
                }
                $p = DB::one('SELECT * FROM oz_products WHERE store_id = ? AND sku = ?', [(int) $m[1], (int) $m[2]]);
                $store = DB::one('SELECT * FROM stores WHERE id = ?', [(int) $m[1]]) ?: [];
                if ($p) {
                    $c = OzonUnitEcon::priceCases($p, $store, $settings, $target);
                    $out[$key] = ['cost' => $p['cost_price'] !== null ? (float) $p['cost_price'] : null, 'fbo' => $c['fbo']['margin'], 'fbs' => $c['fbs']['margin']];
                }
            }
            json_response(['ok' => true, 'items' => $out]);
        }
        flash('success', 'Сохранено. Изменено товаров: ' . $updated . '.');
        redirect('/app/products?' . http_build_query(['q' => input('q', ''), 'empty' => input('empty', '')]));
    }

    /** Целевая маржа и общие ставки расчёта (владелец кабинета). */
    public function settings(): never
    {
        Auth::requireOwner();
        [$owner] = $this->requireEdit();
        OzonUnitEcon::save((int) $owner['id'], $_POST);
        flash('success', 'Параметры расчёта сохранены.');
        $back = (string) input('back', '');
        redirect(preg_match('#^/app/[a-z/]*(\?[\w=&%.\-]*)?$#', $back) ? $back : '/app/products');
    }

    /** Шаблон/выгрузка себестоимости в CSV (Excel). */
    public function export(): never
    {
        [, $plan, $storeIds] = $this->context();
        if (empty($plan['export'])) {
            flash('error', 'Выгрузка в Excel доступна на тарифах ' . Plans::namesWith('export') . '.');
            redirect('/app/billing');
        }
        $in = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sebestoimost_' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['SKU', 'Артикул продавца', 'Товар', 'Магазин', 'Цена, ' . currency_sign(), 'Себестоимость, ' . currency_sign(), 'Маржа FBO, %', 'Маржа FBS, %'], ';');
        $settings = OzonUnitEcon::settings(Auth::account());
        $target = (float) $settings['margin'];
        $stores = [];
        foreach (DB::all("SELECT * FROM stores WHERE id IN ($in)") as $s) {
            $stores[(int) $s['id']] = $s;
        }
        foreach (DB::all("SELECT pr.*, s.name AS store_name FROM oz_products pr JOIN stores s ON s.id = pr.store_id WHERE pr.store_id IN ($in) ORDER BY pr.name") as $p) {
            $c = OzonUnitEcon::priceCases($p, $stores[(int) $p['store_id']] ?? [], $settings, $target);
            fputcsv($out, [
                $p['sku'], $p['offer_id'], $p['name'], $p['store_name'],
                $p['price'] !== null ? str_replace('.', ',', (string) (float) $p['price']) : '',
                $p['cost_price'] !== null ? str_replace('.', ',', (string) (float) $p['cost_price']) : '',
                $c['fbo']['margin'] !== null ? str_replace('.', ',', (string) $c['fbo']['margin']) : '',
                $c['fbs']['margin'] !== null ? str_replace('.', ',', (string) $c['fbs']['margin']) : '',
            ], ';');
        }
        fclose($out);
        exit;
    }

    /** Загрузка себестоимости из CSV: SKU или артикул продавца + себестоимость. */
    public function import(): never
    {
        [, $storeIds] = $this->requireEdit();
        $file = $_FILES['file']['tmp_name'] ?? '';
        if (!$file || !is_uploaded_file($file) || ($_FILES['file']['size'] ?? 0) > 5 * 1024 * 1024) {
            flash('error', 'Выберите CSV-файл до 5 МБ.');
            redirect('/app/products');
        }
        $in = $storeIds ? implode(',', array_map('intval', $storeIds)) : '0';
        $content = (string) file_get_contents($file);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1251');
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($content));
        $delimiter = substr_count($lines[0] ?? '', ';') >= substr_count($lines[0] ?? '', ',') ? ';' : ',';
        $header = str_getcsv(array_shift($lines) ?? '', $delimiter);
        $costCol = 1;
        foreach ($header as $i => $h) {
            if (str_contains(mb_strtolower((string) $h), 'себест')) {
                $costCol = $i;
            }
        }
        $updated = 0;
        $missed = 0;
        foreach ($lines as $line) {
            $row = str_getcsv($line, $delimiter);
            $key = trim((string) ($row[0] ?? ''));
            $cost = self::num($row[$costCol] ?? '');
            if ($key === '' || $cost === null) {
                continue;
            }
            $n = ctype_digit($key)
                ? (int) DB::value("SELECT COUNT(*) FROM oz_products WHERE store_id IN ($in) AND sku = ?", [$key])
                : (int) DB::value("SELECT COUNT(*) FROM oz_products WHERE store_id IN ($in) AND offer_id = ?", [$key]);
            if ($n) {
                DB::exec(ctype_digit($key)
                    ? "UPDATE oz_products SET cost_price = ? WHERE store_id IN ($in) AND sku = ?"
                    : "UPDATE oz_products SET cost_price = ? WHERE store_id IN ($in) AND offer_id = ?", [$cost, $key]);
                $updated += $n;
            } else {
                $missed++;
            }
        }
        flash('success', 'Загружено: обновлено товаров — ' . $updated . ($missed ? ', не найдено строк — ' . $missed : '') . '.');
        redirect('/app/products');
    }
}
