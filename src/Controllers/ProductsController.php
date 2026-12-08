<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\Plans;
use App\Services\Profit;
use App\Services\StoreService;

/** Товары: себестоимость, комиссия и настройки расчёта прибыли. */
final class ProductsController
{
    /** @return array{0: array, 1: array, 2: int[]} пользователь-кабинет, тариф, id магазинов */
    /** Себестоимость указана: у товара (для всех размеров) или у каждого его размера. */
    private const HAS_COST = '(p.cost_price IS NOT NULL OR (EXISTS (SELECT 1 FROM product_sizes s1 WHERE s1.store_id = p.store_id AND s1.nm_id = p.nm_id)
        AND NOT EXISTS (SELECT 1 FROM product_sizes s2 WHERE s2.store_id = p.store_id AND s2.nm_id = p.nm_id AND s2.cost_price IS NULL)))';

    private function context(): array
    {
        Auth::require();
        $account = Auth::account();
        $plan = Plans::forUser($account);
        return [$account, $plan, StoreService::pick(StoreService::visibleIds((int) $account['id'], $plan, null, 'wb'))];
    }

    private function storeIn(array $ids, string $alias = 'p'): string
    {
        return $ids ? "$alias.store_id IN (" . implode(',', array_map('intval', $ids)) . ')' : '1 = 0';
    }

    public function index(): string
    {
        if (StoreService::currentMarketplace() === 'ozon') {
            return (new OzonProductsController())->index();
        }
        $user = Auth::require();
        [$account, $plan, $storeIds] = $this->context();
        $q = mb_substr((string) input('q', ''), 0, 100);
        $onlyEmpty = (string) input('empty', '') === '1';

        $where = [$this->storeIn($storeIds)];
        $params = [];
        if ($q !== '') {
            $where[] = '(p.vendor_code LIKE :q1 OR p.title LIKE :q2 OR p.brand LIKE :q3 OR p.subject LIKE :q4 OR p.nm_id = :qn)';
            $like = '%' . $q . '%';
            $params += ['q1' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $like, 'qn' => ctype_digit($q) ? (int) $q : -1];
        }
        if ($onlyEmpty) {
            $where[] = 'NOT ' . self::HAS_COST;
        }
        $since = date('Y-m-d H:i:s', strtotime('today') - 29 * 86400);
        $products = DB::all('SELECT p.*, s.name AS store_name,
                (SELECT COUNT(*) FROM orders o WHERE o.store_id = p.store_id AND o.nm_id = p.nm_id AND o.order_created_at >= :since) AS orders_30,
                (SELECT AVG(o.seller_price) FROM orders o WHERE o.store_id = p.store_id AND o.nm_id = p.nm_id AND o.order_created_at >= :since2) AS avg_price,
                (SELECT o.scheme FROM orders o WHERE o.store_id = p.store_id AND o.nm_id = p.nm_id AND o.scheme IS NOT NULL
                    GROUP BY o.scheme ORDER BY COUNT(*) DESC LIMIT 1) AS main_scheme
            FROM products p JOIN stores s ON s.id = p.store_id
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY orders_30 DESC, p.nm_id DESC LIMIT 500', $params + ['since' => $since, 'since2' => $since]);

        // Расчёт на единицу по той же формуле, что и в заказах: средняя цена, основная схема продажи товара
        $settings = Profit::settings($account);
        $ctx = Profit::context($storeIds);
        foreach ($products as &$p) {
            $p['calc'] = $p['avg_price'] !== null ? Profit::breakdown([
                'seller_price' => $p['avg_price'], 'status' => 'created', 'cancel_type' => null,
                'scheme' => $p['main_scheme'] ?: 'FBO', 'is_mp' => 0, 'warehouse' => null, 'store_id' => $p['store_id'], 'nm_id' => $p['nm_id'],
                'p_cost' => $p['cost_price'], 'p_commission' => $p['commission_pct'], 'p_subject_id' => $p['subject_id'],
                'p_volume' => $p['volume_l'], 'subject' => $p['subject'],
            ], $settings, $ctx) : null;
            // Ставка категории без ручной — для подсказки в поле комиссии
            $p['auto_comm'] = $p['calc'] && $p['commission_pct'] === null ? $p['calc']['commission_pct'] : null;
        }
        unset($p);
        $in = $this->storeIn($storeIds, 's');
        $storesIn = $storeIds ? 'id IN (' . implode(',', array_map('intval', $storeIds)) . ')' : '1 = 0';
        $sources = [
            'commissions' => DB::value('SELECT MAX(updated_at) FROM wb_commissions s WHERE ' . $in),
            'comm_count'  => (int) DB::value('SELECT COUNT(*) FROM wb_commissions s WHERE ' . $in),
            'box'         => DB::setting('box_tariffs_at'),
            'box_count'   => (int) DB::value('SELECT COUNT(*) FROM wb_box_tariffs'),
            'remains'     => DB::value('SELECT MAX(remains_ok_at) FROM stores WHERE ' . $storesIn),
            'countries'   => array_values(array_filter(array_unique(array_column(DB::all('SELECT seller_country FROM stores WHERE ' . $storesIn), 'seller_country')))),
        ];

        $total = (int) DB::value('SELECT COUNT(*) FROM products p WHERE ' . $this->storeIn($storeIds));
        $withCost = (int) DB::value('SELECT COUNT(*) FROM products p WHERE ' . self::HAS_COST . ' AND ' . $this->storeIn($storeIds));

        return view('app/products', [
            'title'     => 'Товары и себестоимость',
            'user'      => $user,
            'plan'      => $plan,
            'products'  => $products,
            'settings'  => $settings,
            'sources'   => $sources,
            'sizes'     => \App\Services\Sizes::forProducts($storeIds),
            'canEdit'   => Auth::canEdit() && !empty($plan['profit']),
            'canSettings' => !Auth::isMember() && !empty($plan['profit']),
            'q'         => $q,
            'onlyEmpty' => $onlyEmpty,
            'total'     => $total,
            'withCost'  => $withCost,
            'multi'     => count($storeIds) > 1,
            'nav'       => 'products',
        ], 'app');
    }

    /** Себестоимость и комиссия: владелец или клиент с уровнем «Клиент» — только по своим магазинам. */
    private function requireEdit(): array
    {
        Auth::requireEditor();
        [$account, $plan] = $this->context();
        $storeIds = StoreService::visibleIds((int) $account['id'], $plan, null, 'wb');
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

    /** Сохранение себестоимости и комиссии из таблицы товаров. */
    public function save(): never
    {
        [, $storeIds] = $this->requireEdit();
        $costs = (array) ($_POST['cost'] ?? []);
        $comms = (array) ($_POST['comm'] ?? []);
        $updated = 0;
        foreach ($costs as $key => $cost) {
            if (!preg_match('/^(\d+)_(\d+)$/', (string) $key, $m) || !in_array((int) $m[1], $storeIds, true)) {
                continue;
            }
            $comm = self::num($comms[$key] ?? '');
            $updated += DB::exec(
                'UPDATE products SET cost_price = ?, commission_pct = ? WHERE store_id = ? AND nm_id = ?',
                [self::num($cost), $comm !== null ? min(100.0, $comm) : null, (int) $m[1], (int) $m[2]]
            );
        }
        $ns = \App\Services\Sizes::save((array) ($_POST['scost'] ?? []), $storeIds);
        flash('success', 'Сохранено. Изменено товаров: ' . $updated . ($ns ? ', размеров: ' . $ns : '') . '.');
        redirect('/app/products?' . http_build_query(['q' => input('q', ''), 'empty' => input('empty', '')]));
    }

    public function settings(): never
    {
        // Параметры расчёта общие для всего кабинета — меняет только владелец
        Auth::requireOwner();
        [$owner] = $this->requireEdit();
        Profit::save((int) $owner['id'], $_POST);
        flash('success', 'Параметры расчёта прибыли сохранены.');
        redirect('/app/products');
    }

    /** Шаблон/выгрузка себестоимости в CSV (Excel). */
    public function export(): never
    {
        [, , $storeIds] = $this->context();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sebestoimost_' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Артикул WB', 'Артикул продавца', 'Товар', 'Магазин', 'Размер', 'Баркод', 'Себестоимость, ' . currency_sign(), 'Комиссия WB, %'], ';');
        $rows = DB::all('SELECT p.*, s.name AS store_name FROM products p JOIN stores s ON s.id = p.store_id WHERE ' . $this->storeIn($storeIds) . ' ORDER BY p.vendor_code');
        $sizes = \App\Services\Sizes::forProducts($storeIds);
        $num = static fn($v) => $v !== null ? str_replace('.', ',', (string) (float) $v) : '';
        // Баркод как текст (="…"), иначе Excel превратит 13 цифр в 2,04E+12
        $bc = static fn(string $b) => $b !== '' ? '="' . $b . '"' : '';
        foreach ($rows as $p) {
            $title = $p['title'] ?: trim($p['subject'] . ' ' . $p['brand']);
            $list = $sizes[$p['store_id'] . ':' . $p['nm_id']] ?? [];
            // Строка товара — себестоимость для всех размеров; ниже — строки размеров (своя себестоимость, пусто — как у товара)
            fputcsv($out, [$p['nm_id'], $p['vendor_code'], $title, $p['store_name'], count($list) > 1 ? 'все размеры' : (string) ($list[0]['ts_name'] ?? ''),
                count($list) === 1 ? $bc($list[0]['barcode']) : '', $num($p['cost_price']), $num($p['commission_pct'])], ';');
            if (count($list) > 1) {
                foreach ($list as $sz) {
                    fputcsv($out, [$p['nm_id'], $p['vendor_code'], $title, $p['store_name'], (string) $sz['ts_name'], $bc($sz['barcode']), $num($sz['cost_price']), ''], ';');
                }
            }
        }
        fclose($out);
        exit;
    }

    /**
     * Загрузка себестоимости из CSV: первая колонка — артикул WB или артикул продавца,
     * далее — себестоимость; необязательная колонка «Комиссия WB, %». Формат совпадает с выгрузкой.
     */
    public function import(): never
    {
        [, $storeIds] = $this->requireEdit();
        $file = $_FILES['file']['tmp_name'] ?? '';
        if (!$file || !is_uploaded_file($file) || ($_FILES['file']['size'] ?? 0) > 5 * 1024 * 1024) {
            flash('error', 'Выберите CSV-файл до 5 МБ.');
            redirect('/app/products');
        }
        $content = (string) file_get_contents($file);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1251');
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($content));
        $delimiter = substr_count($lines[0] ?? '', ';') >= substr_count($lines[0] ?? '', ',') ? ';' : ',';
        $header = str_getcsv(array_shift($lines) ?? '', $delimiter);
        $costCol = 1;
        $commCol = null;
        $barcodeCol = null;
        foreach ($header as $i => $h) {
            $h = mb_strtolower((string) $h);
            if (str_contains($h, 'себест')) {
                $costCol = $i;
            }
            if (str_contains($h, 'комисс')) {
                $commCol = $i;
            }
            if (str_contains($h, 'баркод') || str_contains($h, 'штрихкод')) {
                $barcodeCol = $i;
            }
        }
        $sizesIn = $this->storeIn($storeIds, 'product_sizes');
        $sizesUpdated = 0;
        $in = $this->storeIn($storeIds, 'products');
        $updated = 0;
        $missed = 0;
        foreach ($lines as $line) {
            $row = str_getcsv($line, $delimiter);
            $key = trim((string) ($row[0] ?? ''));
            $cost = self::num($row[$costCol] ?? '');
            // Строка размера (есть баркод, а товар многоразмерный) — себестоимость этого размера
            $barcode = $barcodeCol !== null ? trim((string) preg_replace('/^="?|"$/', '', trim((string) ($row[$barcodeCol] ?? '')))) : '';
            $sz = $barcode !== '' ? DB::one("SELECT store_id, nm_id FROM product_sizes WHERE $sizesIn AND barcode = ? LIMIT 1", [$barcode]) : null;
            if ($sz && (int) DB::value('SELECT COUNT(*) FROM product_sizes WHERE store_id = ? AND nm_id = ?', [$sz['store_id'], $sz['nm_id']]) > 1) {
                DB::exec('UPDATE product_sizes SET cost_price = ?, updated_at = NOW() WHERE store_id = ? AND barcode = ?', [$cost, $sz['store_id'], $barcode]);
                $sizesUpdated++;
                continue;
            }
            if ($key === '' || $cost === null) {
                continue;
            }
            $comm = $commCol !== null ? self::num($row[$commCol] ?? '') : null;
            $set = $commCol !== null ? 'cost_price = ?, commission_pct = ?' : 'cost_price = ?';
            $vals = $commCol !== null ? [$cost, $comm !== null ? min(100.0, $comm) : null] : [$cost];
            // Считаем найденные товары, а не изменённые строки (значение могло не поменяться)
            [$match, $args] = ctype_digit($key) ? ['(nm_id = ? OR vendor_code = ?)', [(int) $key, $key]] : ['vendor_code = ?', [$key]];
            $n = (int) DB::value("SELECT COUNT(*) FROM products WHERE $in AND $match", $args);
            if ($n) {
                DB::exec("UPDATE products SET $set WHERE $in AND $match", [...$vals, ...$args]);
                $updated += $n;
            } else {
                $missed++;
            }
        }
        flash('success', "Загружено: обновлено товаров — $updated" . ($sizesUpdated ? ", размеров — $sizesUpdated" : '') . ($missed ? ", не найдено строк — $missed" : '') . '.');
        redirect('/app/products');
    }
}
