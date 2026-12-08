<?php
/**
 * Самопроверка Ozon-части «Аналитики маркетплейсов»: запускает синхронизацию с мок-сервером Ozon и проверяет все расчёты.
 *
 * 1) поднимите мок Ozon API:
 *      php -S 127.0.0.1:8090 tools/mock-ozon.php
 * 2) в config/config.php укажите адреса мока:
 *      'ozon' => ['hosts' => ['seller' => 'http://127.0.0.1:8090', 'performance' => 'http://127.0.0.1:8090']]
 * 3) запустите:
 *      php tools/ozon-selftest.php
 *
 * Скрипт создаёт (или переиспользует) тестовый кабинет и магазин, гоняет синхронизацию,
 * проверяет ленту, юнит-экономику, финансы, ОПИУ и ABC. Магазин после проверки удаляется,
 * если не передан --keep.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Config;
use App\Core\DB;
use App\Core\Migrator;
use App\Services\OzonAds;
use App\Services\OzonFinance;
use App\Services\Plans;
use App\Services\OzonPostings;
use App\Services\OzonProducts;
use App\Services\StoreService;
use App\Services\OzonStores;
use App\Services\OzonSync;
use App\Services\OzonUnitEcon;

const OK = "\033[32m✓\033[0m";
const FAIL = "\033[31m✗\033[0m";

$pass = 0;
$fail = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) {
        $pass++;
        echo OK . ' ' . $name . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
    } else {
        $fail++;
        echo FAIL . ' ' . $name . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
    }
};

if (!Config::installed()) {
    fwrite(STDERR, "Сервис не установлен: создайте config/config.php (tools/install-cli.php) или пройдите /install\n");
    exit(2);
}
Migrator::ensure();
Config::overlayFromDb();

// Мок должен быть доступен
$host = (string) Config::get('ozon.hosts.seller', '');
if (!str_contains($host, '127.0.0.1') && !str_contains($host, 'localhost')) {
    fwrite(STDERR, "В config/config.php адрес Ozon API — не мок ($host). Для самопроверки укажите http://127.0.0.1:8090.\n");
    exit(2);
}
$health = @file_get_contents(rtrim($host, '/') . '/__health', false, stream_context_create(['http' => ['timeout' => 3]]));
if ($health === false) {
    fwrite(STDERR, "Мок Ozon API не отвечает на $host/__health. Запустите: php -S 127.0.0.1:8090 tools/mock-ozon.php\n");
    exit(2);
}
echo 'Мок Ozon API: ' . trim((string) $health) . PHP_EOL;

// Тестовый кабинет
$email = 'selftest@local.test';
$user = DB::one('SELECT * FROM users WHERE email = ?', [$email]);
if (!$user) {
    $id = DB::insert('users', [
        'email' => $email, 'password_hash' => password_hash('selftest-pass', PASSWORD_DEFAULT), 'name' => 'Selftest',
        'role' => 'admin', 'is_super' => 1, 'plan_code' => 'business', 'plan_expires_at' => date('Y-m-d H:i:s', strtotime('+30 days')),
        'created_at' => now(),
    ]);
    $user = DB::one('SELECT * FROM users WHERE id = ?', [$id]);
}
$check('тестовый кабинет', (bool) $user);

// Тестовый магазин
$clientId = '654321';
$apiKey = 'test-api-key-0123456789abcdef';
$store = DB::one('SELECT * FROM stores WHERE user_id = ? AND client_id = ?', [$user['id'], $clientId]);
if (!$store) {
    $sid = OzonStores::create((int) $user['id'], 'Selftest Ozon', $clientId, $apiKey, ['tax_rate' => 6, 'vat_rate' => 0, 'weekly_expense' => 0]);
    $store = DB::one('SELECT * FROM stores WHERE id = ?', [$sid]);
}
$check('подключение магазина по Client-Id + Api-Key', (bool) $store, $store ? 'store #' . $store['id'] : '');
if (!$store) {
    exit(1);
}
$check('ключ расшифровывается и Client-Id сохранён', OzonStores::client($store)->clientId() === $clientId);

// Полная перезагрузка, чтобы тест был повторяемым
DB::exec('DELETE FROM oz_postings WHERE store_id = ?', [$store['id']]);
DB::exec('DELETE FROM oz_returns WHERE store_id = ?', [$store['id']]);
DB::exec('DELETE FROM oz_accruals WHERE store_id = ?', [$store['id']]);
DB::exec('DELETE FROM oz_realization WHERE store_id = ?', [$store['id']]);
DB::exec('DELETE FROM oz_ads WHERE store_id = ?', [$store['id']]);
$accrFrom = json_encode(['day' => date('Y-m-d', strtotime('-45 days')), 'last_id' => '']);
DB::exec('UPDATE stores SET fbs_next_at = NULL, fbo_next_at = NULL, returns_next_at = NULL, cards_next_at = NULL, prices_next_at = NULL,
    stocks_next_at = NULL, fin_next_at = NULL, accr_next_at = NULL, ads_next_at = NULL, fbs_state = NULL, fbo_state = NULL,
    real_state = NULL, accr_state = ?, initial_done = 0, fbs_high = NULL, fbo_high = NULL, returns_high = NULL WHERE id = ?', [$accrFrom, $store['id']]);
$store = DB::one('SELECT * FROM stores WHERE id = ?', [$store['id']]);
$plan = Plans::forUser($user);

// Синхронизация: несколько проходов — отправления, товары, цены, финансы
$runs = 0;
for ($i = 0; $i < 30; $i++) {
    $plan = Plans::forUser(DB::one('SELECT * FROM users WHERE id = ?', [$user['id']]));
    $store = DB::one('SELECT * FROM stores WHERE id = ?', [$store['id']]);
    $res = (new OzonSync($store, $plan))->run();
    $runs++;
    $days = (int) DB::value('SELECT COUNT(DISTINCT day) FROM oz_accruals WHERE store_id = ?', [$store['id']]);
    $real = (int) DB::value('SELECT COUNT(*) FROM oz_realization WHERE store_id = ?', [$store['id']]);
    $postings = (int) DB::value('SELECT COUNT(*) FROM oz_postings WHERE store_id = ?', [$store['id']]);
    if ($days >= 12 && $real > 0 && $postings > 40) {
        break;
    }
    // ускоряем расписание: следующие шаги — сразу
    DB::exec('UPDATE stores SET fbs_next_at = NULL, fbo_next_at = NULL, returns_next_at = NULL, cards_next_at = NULL,
        prices_next_at = NULL, stocks_next_at = NULL, fin_next_at = NULL, accr_next_at = NULL WHERE id = ?', [$store['id']]);
}
echo 'Проходов синхронизации: ' . $runs . PHP_EOL;

$postings = (int) DB::value('SELECT COUNT(*) FROM oz_postings WHERE store_id = ?', [$store['id']]);
$items = (int) DB::value('SELECT COUNT(*) FROM oz_posting_items WHERE store_id = ?', [$store['id']]);
$products = (int) DB::value('SELECT COUNT(*) FROM oz_products WHERE store_id = ?', [$store['id']]);
$withPrice = (int) DB::value('SELECT COUNT(*) FROM oz_products WHERE store_id = ? AND price IS NOT NULL', [$store['id']]);
$withFees = (int) DB::value('SELECT COUNT(*) FROM oz_products WHERE store_id = ? AND commission_fbo IS NOT NULL', [$store['id']]);
$returns = (int) DB::value('SELECT COUNT(*) FROM oz_returns WHERE store_id = ?', [$store['id']]);
$realRows = (int) DB::value('SELECT COUNT(*) FROM oz_realization WHERE store_id = ?', [$store['id']]);
$accrRows = (int) DB::value('SELECT COUNT(*) FROM oz_accruals WHERE store_id = ?', [$store['id']]);
$accrDays = (int) DB::value('SELECT COUNT(DISTINCT day) FROM oz_accruals WHERE store_id = ?', [$store['id']]);
$realRevenue = (float) DB::value('SELECT COALESCE(SUM(sales_total),0) FROM oz_realization WHERE store_id = ?', [$store['id']]);
$accrRevenue = (float) DB::value("SELECT COALESCE(SUM(sale_amount),0) FROM oz_accruals WHERE store_id = ? AND kind = 'sale'", [$store['id']]);

$check('отправления FBS/FBO загружены', $postings > 50, $postings . ' шт');
$check('товары отправлений записаны', $items > 40, $items . ' строк');
$check('карточки товаров загружены', $products >= 10, $products . ' SKU');
$check('цены и тарифы Ozon применены', $withPrice >= 10 && $withFees >= 10, 'цена у ' . $withPrice . ', комиссия у ' . $withFees);
$check('возвраты загружены', $returns >= 3, $returns . ' шт');
$check('отчёт о реализации загружен', $realRows > 0, $realRows . ' строк, выручка ' . num_ru($realRevenue));
$check('начисления по дням загружены', $accrRows > 0 && $accrDays >= 10, $accrRows . ' строк за ' . $accrDays . ' дней');
$check('реализация в начислениях', $accrRevenue > 0, 'выручка ' . num_ru($accrRevenue));

// Лента и KPI
$f = ['period' => '30d', 'from' => date('Y-m-d H:i:s', strtotime('-30 days')), 'to' => now(), 'status' => '', 'scheme' => '', 'q' => '', 'date_by' => ''];
$kpi = OzonPostings::kpi([$store['id']], $f, OzonUnitEcon::settings($user));
$check('KPI ленты: заказы', $kpi['orders'] > 0, $kpi['orders'] . ' шт на ' . num_ru($kpi['orders_sum']));
$check('KPI: доставлено и отмены', $kpi['buyout'] >= 0 && $kpi['cancel'] > 0, 'доставлено ' . $kpi['buyout'] . ', отмен ' . $kpi['cancel']);
$list = OzonPostings::list([$store['id']], $f, 10, null, null, OzonUnitEcon::settings($user));
$check('лента отдаёт отправления с товарами и расчётом', count($list) > 0 && !empty($list[0]['items']) && $list[0]['calc'] !== null);

// Себестоимость и юнит-экономика
$sku = (int) DB::value('SELECT sku FROM oz_realization WHERE store_id = ? AND sales_qty > 0 LIMIT 1', [$store['id']]);
if (!$sku) { $sku = (int) DB::value('SELECT sku FROM oz_products WHERE store_id = ? AND price IS NOT NULL LIMIT 1', [$store['id']]); }
DB::exec('UPDATE oz_products SET cost_price = 300 WHERE store_id = ? AND sku = ?', [$store['id'], $sku]);
$prod = DB::one('SELECT * FROM oz_products WHERE store_id = ? AND sku = ?', [$store['id'], $sku]);
$storeRow = DB::one('SELECT * FROM stores WHERE id = ?', [$store['id']]);
$settings = OzonUnitEcon::settings($user);
$cases = OzonUnitEcon::priceCases($prod, $storeRow, $settings, 10.0);
$check('анализ цены: маржа FBO/FBS посчитана', $cases['fbo']['margin'] !== null && $cases['fbs']['margin'] !== null,
    'FBO ' . num_ru($cases['fbo']['margin'], 1) . '%, FBS ' . num_ru($cases['fbs']['margin'], 1) . '%');
$check('цена под целевую маржу рассчитана', $cases['fbo']['target_price'] !== null, (string) $cases['fbo']['target_price'] . ' ₽');

// Финансы
$from = date('Y-m-d', strtotime('-60 days'));
$to = date('Y-m-d');
$summary = OzonFinance::summary([$store['id']], $from, $to, (int) $user['id']);
$check('финансы: источник данных', in_array($summary['source'], ['accruals', 'realization'], true), $summary['source']);
$check('финансы: выручка и к оплате', (float) $summary['totals']['revenue'] > 0 && (float) $summary['totals']['payout'] !== 0.0,
    'выручка ' . num_ru($summary['totals']['revenue']) . ', к оплате ' . num_ru($summary['totals']['payout']));
$check('финансы: себестоимость и прибыль посчитаны', (float) $summary['totals']['cost'] > 0 && isset($summary['totals']['profit']),
    'себестоимость ' . num_ru($summary['totals']['cost']) . ', прибыль ' . num_ru($summary['totals']['profit']));
$check('финансы: статьи услуг разложены', !empty($summary['totals']['categories']), count($summary['totals']['categories']) . ' статей');
$opiu = OzonFinance::opiu([$store['id']], $from, $to, 'month');
$check('ОПИУ по месяцам', !empty($opiu['rows']), count($opiu['rows']) . ' мес.');
$skuRows = OzonFinance::sku([$store['id']], $from, $to, 'profit', 100);
$check('прибыль по SKU с ABC', !empty($skuRows['rows']) && !empty($skuRows['abc_revenue']), count($skuRows['rows']) . ' SKU');
$postRows = OzonFinance::postings([$store['id']], $from, $to, 50);
$check('детализация по отправлениям', !empty($postRows['rows']), count($postRows['rows']) . ' отправлений');

// Реклама (Performance API): Ozon отдаёт статистику по SKU только за вчера и сегодня
OzonAds::connect($store, 'selftest@advertising.performance.ozon.ru', 'selftest-secret');
$store = DB::one('SELECT * FROM stores WHERE id = ?', [$store['id']]);
try {
    $adsRows = OzonAds::sync($store);
    $adsDays = DB::all('SELECT DISTINCT day FROM oz_ads WHERE store_id = ? ORDER BY day', [$store['id']]);
    $okDays = array_diff(array_column($adsDays, 'day'), [date('Y-m-d', strtotime('yesterday')), date('Y-m-d')]) === [];
    $check('реклама: строки по SKU за вчера и сегодня', $adsRows > 0 && $okDays, $adsRows . ' строк, дни ' . implode(', ', array_column($adsDays, 'day')));
} catch (\Throwable $e) {
    $check('реклама: строки по SKU за вчера и сегодня', false, $e->getMessage());
}

// Товары и прибыль: модели с размерами, себестоимость модели и размера, уценённые SKU, факт за 30 дней
$sid = (int) $store['id'];
$offer = (string) DB::value('SELECT offer_id FROM oz_products WHERE store_id = ? AND model_id IS NOT NULL ORDER BY sku LIMIT 1', [$sid]);
DB::exec('DELETE FROM oz_products WHERE store_id = ? AND sku = 999000001', [$sid]);
DB::exec('INSERT INTO oz_products (store_id, sku, offer_id, name, updated_at) VALUES (?, 999000001, ?, ?, NOW())', [$sid, $offer, 'Тест Уценённый товар']);
App\Services\OzonProducts::refresh($sid);
$cat = App\Services\OzonCatalog::build([$sid], $settings);
$groups = $cat['groups'];
$multi = array_filter($groups, static fn($g) => $g['multi']);
$check('товары: размеры одного цвета объединены', count($groups) === 4 && count($multi) === 4, count($groups) . ' товаров, по ' . count($groups[0]['variants'] ?? []) . ' размера');
$colorsOk = count(array_filter($groups, static fn($g) => count(array_unique(array_filter(array_column($g['variants'], 'color')))) === 1)) === count($groups);
$models = count(array_unique(array_map(static fn($g) => explode(':', $g['grp'])[1] ?? '', $groups)));
$check('товары: каждый цвет — отдельный товар', $colorsOk && $models === 2, $models . ' модели, ' . count($groups) . ' цветов');
$sizes = array_column($groups[0]['variants'] ?? [], 'size');
$check('товары: размеры из характеристик Ozon по порядку', $sizes === ['44', '46', '48'], implode(', ', $sizes));
$withDisc = array_values(array_filter($groups, static fn($g) => $g['discounted'] > 0));
$check('товары: уценённый SKU — в товаре с тем же артикулом', count($withDisc) === 1 && $withDisc[0]['skus'] === 4 && (string) $withDisc[0]['image'] !== '',
    ($withDisc[0]['skus'] ?? 0) . ' SKU в товаре');
$g0 = $withDisc[0] ?? $groups[0];
App\Services\OzonProducts::saveGroupCost($sid, $g0['grp'], 250.0);
$costs = DB::all('SELECT sku, cost_price FROM oz_products WHERE store_id = ? AND grp = ?', [$sid, $g0['grp']]);
$check('товары: себестоимость товара — всем размерам и уценённым', count($costs) === 4 && count(array_filter($costs, static fn($c) => (float) $c['cost_price'] === 250.0)) === 4,
    implode(', ', array_map(static fn($c) => $c['sku'] . '=' . $c['cost_price'], $costs)));
App\Services\OzonProducts::saveVariantCost($sid, 'o:' . $offer, 280.0);
$c1 = DB::all('SELECT DISTINCT cost_price FROM oz_products WHERE store_id = ? AND offer_id = ?', [$sid, $offer]);
$c2 = (float) DB::value('SELECT cost_price FROM oz_products WHERE store_id = ? AND grp = ? AND offer_id <> ? LIMIT 1', [$sid, $g0['grp'], $offer]);
$check('товары: своя себестоимость размера', count($c1) === 1 && (float) $c1[0]['cost_price'] === 280.0 && $c2 === 250.0, '280 у размера, ' . $c2 . ' у остальных');
App\Services\OzonProducts::saveVariantCost($sid, 'o:' . $offer, null);
$check('товары: очистка своей — снова как у товара', (float) DB::value('SELECT cost_price FROM oz_products WHERE store_id = ? AND offer_id = ? LIMIT 1', [$sid, $offer]) === 250.0);
$cat = App\Services\OzonCatalog::build([$sid], $settings);
$gc = array_values(array_filter($cat['groups'], static fn($g) => $g['grp'] === $g0['grp']))[0];
$check('товары: расчёт на 1 шт с себестоимостью', $gc['calc'] !== null && $gc['calc']['profit'] !== null && (float) $gc['calc']['cost'] === 250.0,
    'прибыль ' . num_ru($gc['calc']['profit'] ?? 0) . ' на шт');
$withFact = array_filter($cat['groups'], static fn($g) => $g['fact']['has'] && $g['fact']['qty'] > 0);
$check('товары: факт за 30 дней по начислениям', count($withFact) > 0, count($withFact) . ' товаров с продажами');

// Очистка
if (!in_array('--keep', $argv, true)) {
    DB::exec('DELETE FROM stores WHERE id = ?', [$store['id']]);
    echo 'Тестовый магазин удалён. Пользователь selftest@local.test оставлен (можно удалить в админке).' . PHP_EOL;
}
echo PHP_EOL . ($fail === 0 ? "\033[32mВсё хорошо: $pass проверок пройдено\033[0m" : "\033[31mПровалено проверок: $fail из " . ($pass + $fail) . "\033[0m") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
