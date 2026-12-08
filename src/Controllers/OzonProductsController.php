<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\Plans;
use App\Services\OzonProducts;
use App\Services\StoreService;
use App\Services\OzonUnitEcon;
use App\Services\OzonCatalog;

/** Товары Ozon: модели с размерами, себестоимость, юнит-экономика и факт по начислениям, «цены под маржу». */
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
        $settings = OzonUnitEcon::settings($account);
        $cat = OzonCatalog::build($storeIds, $settings, $q, $onlyEmpty);
        $stores = [];
        foreach (DB::all('SELECT * FROM stores WHERE id IN (' . ($storeIds ? implode(',', array_map('intval', $storeIds)) : '0') . ')') as $s) {
            $stores[(int) $s['id']] = $s;
        }
        return view('app/ozon/products', [
            'title'       => 'Товары и прибыль',
            'user'        => $user,
            'plan'        => $plan,
            'groups'      => $cat['groups'],
            'total'       => $cat['total'],
            'withCost'    => $cat['with_cost'],
            'factFrom'    => $cat['fact_from'],
            'factTo'      => $cat['fact_to'],
            'settings'    => $settings,
            'canEdit'     => Auth::canEdit() && !empty($plan['profit']),
            'canSettings' => !Auth::isMember() && !empty($plan['profit']),
            'q'           => $q,
            'onlyEmpty'   => $onlyEmpty,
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

    /** Ключ поля формы: магазин и шестнадцатеричная запись группы/артикула (в имени поля нельзя скобки и точки). */
    public static function fieldKey(int $storeId, string $key): string
    {
        return $storeId . '_' . bin2hex($key);
    }

    /** @return array{0: int, 1: string}|null */
    private static function parseKey(string $key, array $storeIds): ?array
    {
        if (!preg_match('/^(\d+)_([0-9a-f]+)$/', $key, $m) || !in_array((int) $m[1], $storeIds, true) || strlen($m[2]) % 2) {
            return null;
        }
        $v = (string) hex2bin($m[2]);
        return $v !== '' && preg_match('/^[mos]:/', $v) ? [(int) $m[1], $v] : null;
    }

    /**
     * Сохранение себестоимости: g[ключ] — модель (для всех размеров), v[ключ] — свой размер/вариант
     * (пусто — как у модели). Старые поля cost[магазин_SKU] тоже принимаются.
     */
    public function save(): never
    {
        [, $storeIds] = $this->requireEdit();
        $updated = 0;
        foreach ((array) ($_POST['g'] ?? []) as $key => $cost) {
            if ($k = self::parseKey((string) $key, $storeIds)) {
                $updated += OzonProducts::saveGroupCost($k[0], $k[1], self::num($cost));
            }
        }
        foreach ((array) ($_POST['v'] ?? []) as $key => $cost) {
            if ($k = self::parseKey((string) $key, $storeIds)) {
                $updated += OzonProducts::saveVariantCost($k[0], $k[1], self::num($cost));
            }
        }
        foreach ((array) ($_POST['cost'] ?? []) as $key => $cost) {
            if (preg_match('/^(\d+)_(\d+)$/', (string) $key, $m) && in_array((int) $m[1], $storeIds, true)) {
                $row = DB::one('SELECT sku, offer_id FROM oz_products WHERE store_id = ? AND sku = ?', [(int) $m[1], (int) $m[2]]);
                if ($row) {
                    $updated += OzonProducts::saveVariantCost((int) $m[1], OzonProducts::variantKey($row), self::num($cost));
                }
            }
        }
        flash('success', 'Себестоимость сохранена. Обновлено SKU: ' . $updated . '.');
        redirect('/app/products?' . http_build_query(array_filter(['q' => input('q', ''), 'empty' => input('empty', '')])));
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

    /** Выгрузка себестоимости в CSV (Excel): строка товара (все размеры) и строки размеров. */
    public function export(): never
    {
        [$account, $plan, $storeIds] = $this->context();
        if (empty($plan['export'])) {
            flash('error', 'Выгрузка в Excel доступна на тарифах ' . Plans::namesWith('export') . '.');
            redirect('/app/billing');
        }
        $cat = OzonCatalog::build($storeIds, OzonUnitEcon::settings($account));
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sebestoimost_ozon_' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $cs = currency_sign();
        fputcsv($out, ['Ключ', 'Артикул продавца', 'SKU', 'Товар', 'Магазин', 'Размер', 'Цвет', 'Себестоимость, ' . $cs,
            'Прибыль на 1 шт (расчёт), ' . $cs, 'Чистая прибыль за 30 дн, ' . $cs], ';');
        $num = static fn($v) => $v !== null ? str_replace('.', ',', (string) (float) $v) : '';
        foreach ($cat['groups'] as $g) {
            // Строка товара — себестоимость для всех размеров; ниже — размеры (пусто — как у товара)
            fputcsv($out, [$g['grp'], $g['multi'] ? '' : $g['offer_id'], $g['multi'] ? '' : implode(' ', array_column($g['variants'][0]['skus'], 'sku')),
                $g['name'], $g['store_name'], $g['multi'] ? 'все размеры' : (string) $g['variants'][0]['size'], $g['multi'] ? '' : (string) $g['variants'][0]['color'],
                $num($g['multi'] ? $g['group_cost'] : ($g['variants'][0]['own_cost'] ?? $g['group_cost'])),
                $num($g['calc']['profit'] ?? null), $g['fact']['has'] ? $num($g['fact']['profit']) : ''], ';');
            if ($g['multi']) {
                foreach ($g['variants'] as $v) {
                    fputcsv($out, [$v['key'], $v['offer_id'], implode(' ', array_column($v['skus'], 'sku')), $v['name'], $g['store_name'],
                        (string) $v['size'], (string) $v['color'], $num($v['own_cost']), $num($v['calc']['profit'] ?? null),
                        $v['fact']['has'] ? $num($v['fact']['profit']) : ''], ';');
                }
            }
        }
        fclose($out);
        exit;
    }

    /**
     * Загрузка себестоимости из CSV. Первая колонка — ключ из выгрузки (товар «m:…»/«o:…» — для всех размеров,
     * размер — его артикул), SKU или артикул продавца. Если у товара один размер — себестоимость ставится товару.
     */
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
                break;
            }
        }
        $updated = 0;
        $missed = 0;
        foreach ($lines as $line) {
            $row = str_getcsv($line, $delimiter);
            $key = trim((string) ($row[0] ?? ''));
            $raw = trim((string) ($row[$costCol] ?? ''));
            if ($key === '') {
                continue;
            }
            $cost = self::num($raw);
            // Пустая себестоимость в файле — не трогаем (как в выгрузке: пусто у размера — «как у товара»)
            if ($cost === null) {
                continue;
            }
            if (preg_match('/^m:\d+$|^o:.+|^s:\d+$/u', $key) && DB::value("SELECT 1 FROM oz_products WHERE store_id IN ($in) AND grp = ? LIMIT 1", [$key])) {
                foreach (DB::all("SELECT DISTINCT store_id FROM oz_products WHERE store_id IN ($in) AND grp = ?", [$key]) as $st) {
                    $updated += OzonProducts::saveGroupCost((int) $st['store_id'], $key, $cost);
                }
                continue;
            }
            if (str_starts_with($key, 'o:')) {
                $key = substr($key, 2);
            }
            $found = ctype_digit($key)
                ? DB::all("SELECT store_id, sku, offer_id, grp FROM oz_products WHERE store_id IN ($in) AND (sku = ? OR offer_id = ?)", [$key, $key])
                : DB::all("SELECT store_id, sku, offer_id, grp FROM oz_products WHERE store_id IN ($in) AND offer_id = ?", [$key]);
            if (!$found) {
                $missed++;
                continue;
            }
            $done = [];
            foreach ($found as $p) {
                $vk = OzonProducts::variantKey($p);
                if (isset($done[$p['store_id'] . $vk])) {
                    continue;
                }
                $done[$p['store_id'] . $vk] = true;
                // Один размер у товара — себестоимость товара; несколько — своя у этого размера
                $variants = (int) DB::value("SELECT COUNT(DISTINCT COALESCE(NULLIF(offer_id, ''), sku)) FROM oz_products WHERE store_id = ? AND grp = ?",
                    [$p['store_id'], $p['grp']]);
                $updated += $variants <= 1 && (string) $p['grp'] !== ''
                    ? OzonProducts::saveGroupCost((int) $p['store_id'], (string) $p['grp'], $cost)
                    : OzonProducts::saveVariantCost((int) $p['store_id'], $vk, $cost);
            }
        }
        flash('success', 'Загружено: обновлено SKU — ' . $updated . ($missed ? ', не найдено строк — ' . $missed : '') . '.');
        redirect('/app/products');
    }
}
