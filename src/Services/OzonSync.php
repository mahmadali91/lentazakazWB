<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\DB;
use App\Ozon\OzonClient;
use App\Ozon\OzonException;

/**
 * Синхронизация магазина Ozon. Запускается из cron/sync.php каждую минуту.
 *
 * Источники (у каждого своё расписание):
 *  1. fbs / fbo — отправления (заказы) FBS и FBO со статусами и товарами;
 *  2. returns   — возвраты FBO/FBS;
 *  3. cards     — карточки товаров (SKU, название, фото, габариты);
 *  4. prices    — цены и тарифы Ozon по каждому SKU (комиссии, логистика, эквайринг, индекс цен);
 *  5. stocks    — остатки FBO/FBS/rFBS;
 *  6. fin       — справочник начислений и отчёт о реализации за месяц;
 *  7. accr      — начисления Ozon по дням (основа финансов);
 *  8. ads       — реклама Ozon Performance API (если подключены ключи).
 */
final class OzonSync
{
    private const PAGE = 100;          // Ozon отдаёт не больше 100 отправлений на страницу
    private const PAGE_BUDGET = 20;    // секунд на один проход синхронизации отправлений

    private array $store;
    private array $plan;
    private OzonClient $oz;
    private array $scopes;
    private bool $silent;

    public function __construct(array $store, array $plan)
    {
        $this->store = $store;
        $this->plan = $plan;
        $this->oz = OzonStores::client($store);
        $this->scopes = OzonStores::scopes($store);
        $this->silent = !(int) $store['initial_done'];
    }

    /** @var array<string,string> ответы Ozon по месяцам без отчёта о реализации */
    private array $realNotes = [];

    public function run(): array
    {
        $done = [];
        $now = time();
        $syncEvery = max(1, (int) ($this->plan['sync_minutes'] ?? 5)) * 60;

        if (!empty($this->scopes['postings'])) {
            if ($this->due('fbs_next_at', $now)) {
                $done['fbs'] = $this->safe('fbs', fn() => $this->syncPostings('FBS', $syncEvery));
            }
            if ($this->due('fbo_next_at', $now)) {
                $done['fbo'] = $this->safe('fbo', fn() => $this->syncPostings('FBO', $syncEvery));
            }
        }
        if (!empty($this->scopes['returns']) && $this->due('returns_next_at', $now)) {
            $done['returns'] = $this->safe('returns', fn() => $this->syncReturns());
        }
        if (!empty($this->scopes['products']) && $this->due('cards_next_at', $now)) {
            $done['cards'] = $this->safe('cards', fn() => $this->syncProducts());
        }
        if (!empty($this->scopes['prices']) && $this->due('prices_next_at', $now)) {
            $done['prices'] = $this->safe('prices', fn() => $this->syncPrices());
        }
        if (!empty($this->scopes['stocks']) && $this->due('stocks_next_at', $now)) {
            $done['stocks'] = $this->safe('stocks', fn() => $this->syncStocks());
        }

        if (Plans::finance($this->plan) && (int) $this->store['initial_done']) {
            if (!empty($this->scopes['finance']) && $this->due('fin_next_at', $now)) {
                $done['fin'] = $this->safe('fin', fn() => $this->syncFinanceMeta());
            }
            if (!empty($this->scopes['finance']) && $this->due('accr_next_at', $now)) {
                $done['accr'] = $this->safe('accr', fn() => $this->syncAccruals());
            }
            if (!empty($this->store['perf_client_id']) && $this->due('ads_next_at', $now)) {
                $done['ads'] = $this->safe('ads', function () {
                    $n = OzonAds::sync($this->store);
                    $this->setNext('ads_next_at', 6 * 3600);
                    return $n;
                });
            }
        }

        // Новые SKU из заказов и начислений — сразу в свою модель и с себестоимостью модели
        if (array_intersect(array_keys($done), ['fbs', 'fbo', 'accr', 'prices', 'stocks'])) {
            try {
                OzonProducts::refresh((int) $this->store['id']);
            } catch (\Throwable $e) {
                // не мешаем остальной синхронизации
            }
        }

        if (!(int) $this->store['initial_done'] && $this->initialComplete()) {
            DB::exec('UPDATE stores SET initial_done = 1 WHERE id = ?', [$this->store['id']]);
        }
        return $done;
    }

    private function due(string $column, int $now): bool
    {
        $v = $this->store[$column] ?? null;
        return $v === null || strtotime((string) $v) <= $now;
    }

    private function setNext(string $column, int $seconds): void
    {
        $at = date('Y-m-d H:i:s', time() + $seconds);
        $this->store[$column] = $at;
        DB::exec("UPDATE stores SET $column = ? WHERE id = ?", [$at, $this->store['id']]);
    }

    private function saveState(string $column, ?array $state): void
    {
        DB::exec("UPDATE stores SET $column = ? WHERE id = ?", [$state ? json_encode($state, JSON_UNESCAPED_UNICODE) : null, $this->store['id']]);
        $this->store[$column] = $state ? json_encode($state, JSON_UNESCAPED_UNICODE) : null;
    }

    private function state(string $column): array
    {
        return json_decode((string) ($this->store[$column] ?? ''), true) ?: [];
    }

    /** Выполняет шаг синхронизации, ловит ошибки Ozon и откладывает следующий запрос. */
    private function safe(string $source, callable $fn): string
    {
        $column = ['fbs' => 'fbs_next_at', 'fbo' => 'fbo_next_at', 'returns' => 'returns_next_at', 'cards' => 'cards_next_at',
            'prices' => 'prices_next_at', 'stocks' => 'stocks_next_at', 'fin' => 'fin_next_at', 'accr' => 'accr_next_at', 'ads' => 'ads_next_at'][$source] ?? 'fbs_next_at';
        $auxiliary = in_array($source, ['fin', 'accr', 'ads', 'prices', 'stocks'], true);
        try {
            $rows = (int) $fn();
            $this->log($source, true, $rows, null);
            if (!$auxiliary && !empty($this->store['last_error'])) {
                DB::exec('UPDATE stores SET last_error = NULL, last_error_at = NULL WHERE id = ?', [$this->store['id']]);
                $this->store['last_error'] = null;
            }
            return 'ok:' . $rows;
        } catch (OzonException $e) {
            $delay = match (true) {
                $e->isRateLimit() => max(61, $e->retryAfter + 1),
                $e->isAuthError() => 3600,
                $e->status >= 500 => 120,
                default => 300,
            };
            if ($auxiliary) {
                $delay = match (true) {
                    $e->isRateLimit() => max(61, $e->retryAfter + 1),
                    $e->status >= 500 || $e->status === 0 => 600,
                    default => 6 * 3600,
                };
            }
            $this->setNext($column, $delay);
            if ($auxiliary && $e->isAuthError()) {
                $this->disableScope($source, $e);
            }
            if ($e->isAuthError() && !$auxiliary) {
                $this->disableScope($source, $e);
            }
            if (!$e->isRateLimit()) {
                $msg = mb_substr($e->humanMessage(), 0, 480);
                DB::exec('UPDATE stores SET last_error = ?, last_error_at = ? WHERE id = ?', [$msg, now(), $this->store['id']]);
                $this->store['last_error'] = $msg;
            }
            $this->log($source, false, 0, $e->status . ' ' . $e->getMessage());
            return 'error:' . $e->status;
        } catch (\Throwable $e) {
            $this->setNext($column, 300);
            $this->log($source, false, 0, $e->getMessage());
            log_message('sync', "store {$this->store['id']} $source: " . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return 'error';
        }
    }

    /** Ключ потерял доступ к разделу: сохраняем признак, чтобы страницы показали подсказку. */
    private function disableScope(string $source, OzonException $e): void
    {
        $scope = ['fbs' => 'postings', 'fbo' => 'postings', 'returns' => 'returns', 'cards' => 'products', 'prices' => 'prices',
            'stocks' => 'stocks', 'fin' => 'finance', 'accr' => 'finance', 'ads' => null][$source] ?? null;
        if ($scope === null) {
            return;
        }
        $this->scopes[$scope] = false;
        $this->scopes[$scope . '_error'] = mb_substr($e->status . ' ' . $e->getMessage(), 0, 300);
        $j = json_decode((string) ($this->store['roles'] ?? ''), true) ?: [];
        $j['scopes'] = $this->scopes;
        DB::exec('UPDATE stores SET roles = ? WHERE id = ?', [json_encode($j, JSON_UNESCAPED_UNICODE), $this->store['id']]);
        $this->store['roles'] = json_encode($j, JSON_UNESCAPED_UNICODE);
    }

    private function log(string $source, bool $ok, int $rows, ?string $message): void
    {
        DB::insert('sync_log', [
            'store_id' => $this->store['id'], 'source' => $source, 'ok' => $ok ? 1 : 0, 'rows_count' => $rows,
            'message' => $message !== null ? mb_substr($message, 0, 490) : null, 'created_at' => now(),
        ]);
    }

    private function historyStart(): int
    {
        $days = min(31, max(1, (int) ($this->plan['history_days'] ?? 3)));
        return strtotime('today') - ($days - 1) * 86400;
    }

    private static function iso(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    // ------------------------------------------------------------------ 1. Отправления

    private function syncPostings(string $scheme, int $syncEvery): int
    {
        $fbs = $scheme === 'FBS';
        $col = $fbs ? 'fbs' : 'fbo';
        $state = $this->state($col . '_state');
        $now = time();
        $highTs = !empty($this->store[$col . '_high']) ? strtotime((string) $this->store[$col . '_high']) : false;
        $maxWindow = strtotime('today') - 31 * 86400;

        if (empty($state['paging'])) {
            $lastFull = (int) ($state['last_full'] ?? 0);
            $changed = null;
            if (!$highTs) {
                // Первая загрузка — история тарифа
                $sinceTs = $this->historyStart();
                $mode = 'init';
            } elseif ($fbs) {
                // FBS: меняются статусы старых отправлений — берём окно 31 день и фильтр по дате смены статуса
                $sinceTs = $maxWindow;
                $changed = ['from' => self::iso($highTs - 10 * 60), 'to' => self::iso($now)];
                $mode = 'inc';
            } elseif (time() - $lastFull > 86400) {
                // FBO: раз в сутки обновляем все отправления за 31 день, иначе — последнюю неделю
                $sinceTs = $maxWindow;
                $mode = 'full';
            } else {
                $sinceTs = max($maxWindow, $highTs - 7 * 86400);
                $mode = 'inc';
            }
            $sinceTs = min($sinceTs, $now - 60);
            $state = [
                'filter' => ['since' => self::iso($sinceTs), 'to' => self::iso($now)],
                'since_ts' => $sinceTs,
                'to_ts' => $now,
                'high' => $highTs ?: 0,
                'cursor' => '',
                'mode' => $mode,
                'changed' => $changed,
                'last_full' => $lastFull,
            ];
        }
        $filter = $state['filter'];
        if (!empty($state['changed'])) {
            $filter['last_changed_status_date'] = $state['changed'];
        }

        $count = 0;
        $started = microtime(true);
        do {
            $resp = $fbs
                ? $this->oz->postingFbsList($filter, (string) $state['cursor'], self::PAGE, ['analytics_data' => true])
                : $this->oz->postingFboList($filter, (string) $state['cursor'], self::PAGE, ['analytics_data' => true]);
            $postings = (array) ($resp['postings'] ?? []);
            foreach ($postings as $p) {
                if (empty($p['posting_number'])) {
                    continue;
                }
                OzonPostings::upsert((int) $this->store['id'], $p, $scheme, $this->silent);
                $count++;
            }
            $hasNext = !empty($resp['has_next']);
            $state['cursor'] = (string) ($resp['cursor'] ?? '');
            if ($hasNext && $state['cursor'] === '') {
                $hasNext = false;
            }
            if ($hasNext && (microtime(true) - $started) < self::PAGE_BUDGET) {
                usleep(120000);
            } else {
                break;
            }
        } while (true);

        if ($hasNext) {
            $state['paging'] = true;
            $this->saveState($col . '_state', $state);
            DB::exec("UPDATE stores SET {$col}_ok_at = ? WHERE id = ?", [now(), $this->store['id']]);
            $this->setNext($col . '_next_at', 15);
            return $count;
        }

        $this->saveState($col . '_state', ['last_full' => in_array($state['mode'] ?? '', ['init', 'full'], true) ? time() : (int) ($state['last_full'] ?? 0)]);
        $highAt = date('Y-m-d H:i:s', (int) $state['to_ts']);
        DB::exec("UPDATE stores SET {$col}_high = ?, {$col}_ok_at = ? WHERE id = ?", [$highAt, now(), $this->store['id']]);
        $this->store[$col . '_high'] = $highAt;
        $this->setNext($col . '_next_at', $syncEvery);
        return $count;
    }

    // ------------------------------------------------------------------ 2. Возвраты

    private function syncReturns(): int
    {
        $highTs = !empty($this->store['returns_high']) ? strtotime((string) $this->store['returns_high']) : false;
        $sinceTs = $highTs ? $highTs - 3 * 86400 : $this->historyStart() - 7 * 86400;
        $sinceTs = max($sinceTs, strtotime('today') - 90 * 86400);
        $to = time();
        $filter = ['logistic_return_date' => ['time_from' => self::iso($sinceTs), 'time_to' => self::iso($to)]];
        $lastId = 0;
        $count = 0;
        $pages = 0;
        do {
            // Ozon пагинирует возвраты по last_id (offset игнорируется — иначе бесконечно одна страница)
            $resp = $this->oz->returnsList($filter, 500, $lastId);
            $rows = (array) ($resp['returns'] ?? []);
            foreach ($rows as $r) {
                if (empty($r['id'])) {
                    continue;
                }
                $postingNumber = (string) ($r['posting_number'] ?? '');
                $product = is_array($r['product'] ?? null) ? $r['product'] : [];
                $sku = isset($product['sku']) ? (int) $product['sku'] : null;
                $name = isset($product['name']) ? mb_substr((string) $product['name'], 0, 255) : null;
                $offer = isset($product['offer_id']) ? mb_substr((string) $product['offer_id'], 0, 120) : null;
                $price = isset($product['price']) && is_numeric($product['price']) ? (float) $product['price'] : null;
                $qty = isset($product['quantity']) ? max(1, (int) $product['quantity']) : 1;
                $when = oz_time((string) ($r['logistic']['return_date'] ?? $r['visual']['visual_status_change_moment'] ?? $r['created_at'] ?? '')) ?? now();
                $status = (string) ($r['visual']['visual_status_name'] ?? '');
                DB::exec('INSERT INTO oz_returns (store_id, return_id, posting_number, order_number, sku, offer_id, name, quantity, price, status, return_type, scheme, created_at, status_at, updated_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE posting_number = VALUES(posting_number), sku = VALUES(sku), offer_id = VALUES(offer_id), name = VALUES(name),
                      quantity = VALUES(quantity), price = VALUES(price), status = VALUES(status), return_type = VALUES(return_type),
                      scheme = VALUES(scheme), status_at = VALUES(status_at), updated_at = VALUES(updated_at)', [
                    $this->store['id'], mb_substr((string) $r['id'], 0, 64), $postingNumber !== '' ? mb_substr($postingNumber, 0, 64) : null,
                    isset($r['order_number']) ? mb_substr((string) $r['order_number'], 0, 64) : null, $sku, $offer, $name, $qty, $price,
                    mb_substr($status, 0, 32) ?: null, mb_substr((string) ($r['type'] ?? ''), 0, 32) ?: null,
                    mb_substr((string) ($r['schema'] ?? ''), 0, 16) ?: null, $when, $when, now(),
                ]);
                if ($postingNumber !== '' && in_array((string) ($r['type'] ?? ''), ['FullReturn', 'ClientReturn', 'PartialReturn'], true)) {
                    OzonPostings::markReturned((int) $this->store['id'], $postingNumber, $when);
                }
                if ($sku) {
                    OzonProducts::remember((int) $this->store['id'], $sku, $offer, $name);
                }
                $count++;
            }
            $ids = array_map(static fn($r) => (int) ($r['id'] ?? 0), $rows);
            $lastId = $ids ? max($ids) : 0;
            $pages++;
        } while (!empty($resp['has_next']) && $lastId > 0 && $pages < 40);

        DB::exec('UPDATE stores SET returns_high = ?, returns_ok_at = ? WHERE id = ?', [date('Y-m-d H:i:s', $to), now(), $this->store['id']]);
        $this->store['returns_high'] = date('Y-m-d H:i:s', $to);
        $this->setNext('returns_next_at', 30 * 60);
        return $count;
    }

    // ------------------------------------------------------------------ 3. Товары

    private function syncProducts(): int
    {
        $count = 0;
        $lastId = '';
        for ($page = 0; $page < 30; $page++) {
            $resp = $this->oz->productList([], $lastId, 1000);
            $items = (array) ($resp['result']['items'] ?? []);
            $skus = [];
            foreach ($items as $it) {
                if (!empty($it['sku'])) {
                    $skus[] = (int) $it['sku'];
                }
            }
            foreach (array_chunk($skus, 1000) as $chunk) {
                $info = $this->oz->productInfoList(['sku' => array_map('strval', $chunk)]);
                foreach ((array) ($info['items'] ?? []) as $item) {
                    if (!empty($item['sku'])) {
                        OzonProducts::upsertInfo((int) $this->store['id'], $item);
                        $count++;
                    }
                }
            }
            $lastId = (string) ($resp['result']['last_id'] ?? '');
            $total = (int) ($resp['result']['total_items'] ?? $resp['result']['total'] ?? 0);
            if (count($items) < 1000 || $lastId === '' || ($total > 0 && $count >= $total)) {
                break;
            }
            usleep(150000);
        }
        $storeId = (int) $this->store['id'];
        // SKU, которых нет в списке товаров (уценённые копии, архив), — карточка и картинка по SKU
        $noInfo = array_map('intval', array_column(DB::all('SELECT sku FROM oz_products WHERE store_id = ? AND image IS NULL LIMIT 1000', [$storeId]), 'sku'));
        if ($noInfo) {
            try {
                $info = $this->oz->productInfoList(['sku' => array_map('strval', $noInfo)]);
                foreach ((array) ($info['items'] ?? []) as $item) {
                    if (!empty($item['sku'])) {
                        OzonProducts::upsertInfo($storeId, $item);
                    }
                }
            } catch (\Throwable $e) {
                // не критично: такие SKU покажутся с картинкой основного товара
            }
        }
        // Модель (карточка с размерами), размер и цвет — из характеристик товара
        try {
            $lastId = '';
            for ($page = 0; $page < 30; $page++) {
                $resp = $this->oz->productAttributes(['visibility' => 'ALL'], $lastId, 1000);
                $items = (array) ($resp['result'] ?? []);
                foreach ($items as $item) {
                    OzonProducts::applyAttributes($storeId, (array) $item);
                }
                $lastId = (string) ($resp['last_id'] ?? '');
                if (count($items) < 1000 || $lastId === '') {
                    break;
                }
                usleep(150000);
            }
        } catch (\Throwable $e) {
            // без характеристик товары группируются по артикулу продавца
        }
        OzonProducts::refresh($storeId);
        DB::exec('UPDATE stores SET cards_ok_at = ? WHERE id = ?', [now(), $storeId]);
        $this->setNext('cards_next_at', 6 * 3600);
        return $count;
    }

    // ------------------------------------------------------------------ 4. Цены и тарифы

    private function syncPrices(): int
    {
        $count = 0;
        $cursor = '';
        for ($page = 0; $page < 30; $page++) {
            $resp = $this->oz->productPrices([], $cursor, 1000);
            $items = (array) ($resp['items'] ?? []);
            foreach ($items as $item) {
                // В /v5/product/info/prices нет поля sku — товар определяется по product_id/offer_id
                if (!empty($item['product_id']) || !empty($item['offer_id'])) {
                    OzonProducts::applyPrice((int) $this->store['id'], $item);
                    $count++;
                }
            }
            $cursor = (string) ($resp['cursor'] ?? '');
            if (count($items) < 1000 || $cursor === '') {
                break;
            }
            usleep(150000);
        }
        DB::exec('UPDATE stores SET prices_ok_at = ? WHERE id = ?', [now(), $this->store['id']]);
        $this->setNext('prices_next_at', 6 * 3600);
        return $count;
    }

    // ------------------------------------------------------------------ 5. Остатки

    private function syncStocks(): int
    {
        $count = 0;
        $cursor = '';
        for ($page = 0; $page < 30; $page++) {
            $resp = $this->oz->productStocks([], $cursor, 1000);
            $items = (array) ($resp['items'] ?? []);
            foreach ($items as $item) {
                OzonProducts::applyStock((int) $this->store['id'], $item);
                $count++;
            }
            $cursor = (string) ($resp['cursor'] ?? '');
            if (count($items) < 1000 || $cursor === '') {
                break;
            }
            usleep(150000);
        }
        DB::exec('UPDATE stores SET stocks_ok_at = ? WHERE id = ?', [now(), $this->store['id']]);
        $this->setNext('stocks_next_at', 3600);
        return $count;
    }

    // ------------------------------------------------------------------ 6. Финансы: справочник и реализация

    private function syncFinanceMeta(): int
    {
        $storeId = (int) $this->store['id'];
        $count = 0;
        // Справочник начислений — один раз в сутки
        $types = $this->oz->accrualTypes();
        $rows = (array) ($types['accrual_types'] ?? []);
        $pdo = DB::pdo();
        $stmt = $pdo->prepare('INSERT INTO oz_accrual_types (store_id, type_id, name, description, updated_at) VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), updated_at = VALUES(updated_at)');
        $pdo->beginTransaction();
        try {
            foreach ($rows as $t) {
                if (!isset($t['id'])) {
                    continue;
                }
                $stmt->execute([$storeId, (int) $t['id'], mb_substr((string) ($t['name'] ?? ''), 0, 160),
                    isset($t['description']) ? mb_substr((string) $t['description'], 0, 500) : null, now()]);
                $count++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        // Отчёт о реализации. Ozon формирует отчёт за месяц до 5-го числа следующего месяца.
        // Месяц считаем загруженным, только когда отчёт пришёл со строками; прошлый месяц перезапрашиваем
        // до 10-го числа (Ozon может уточнить отчёт), текущий месяц не запрашиваем — отчёта за него ещё нет.
        $state = $this->state('real_state') ?: ['months' => []];
        $done = is_array($state['months'] ?? null) ? $state['months'] : [];
        $maxMonths = (int) ($this->plan['trial'] ?? 0) ? max(1, (int) config('app.trial_reports', 3)) : 6;
        $months = [];
        for ($i = 1; $i <= $maxMonths; $i++) {
            $months[] = date('Y-m', strtotime(date('Y-m-01') . " -$i month"));
        }
        $prev = $months[0];
        $want = array_values(array_filter($months, static fn($ym) => !in_array($ym, $done, true) || ($ym === $prev && (int) date('j') <= 10)));
        $loaded = [];
        $count += $this->syncRealization($want, $loaded);
        $state['months'] = array_values(array_unique(array_merge(array_values(array_intersect($done, $months)), $loaded)));
        // В журнал — только прошлый месяц: более ранние пустые месяцы обычно означают, что продаж ещё не было
        $missing = in_array($prev, $want, true) && !in_array($prev, $loaded, true) ? [$prev] : [];
        if ($missing) {
            $notes = array_map(fn($ym) => $ym . (isset($this->realNotes[$ym]) ? ' (' . $this->realNotes[$ym] . ')' : ' (пустой отчёт)'), $missing);
            $this->log('real', true, 0, mb_substr('Ozon ещё не отдал отчёт о реализации: ' . implode(', ', $notes) . ' — повторим через 6 часов', 0, 480));
        }
        $this->saveState('real_state', $state);

        DB::exec('UPDATE stores SET fin_ok_at = ?, real_ok_at = ? WHERE id = ?', [now(), now(), $storeId]);
        $this->setNext('fin_next_at', 6 * 3600);
        return $count;
    }

    /**
     * Отчёт о реализации за месяцы (полная замена строк месяца).
     * @param array $loaded сюда пишутся месяцы, по которым отчёт пришёл со строками
     */
    private function syncRealization(array $months, array &$loaded = []): int
    {
        $storeId = (int) $this->store['id'];
        $count = 0;
        foreach ($months as $ym) {
            if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
                continue;
            }
            try {
                $resp = $this->oz->realization((int) $m[1], (int) $m[2]);
            } catch (OzonException $e) {
                // Отчёта за месяц может ещё не быть — не считаем ошибкой, но запоминаем ответ Ozon для журнала
                if (in_array($e->status, [400, 404], true)) {
                    $this->realNotes[$ym] = $e->status . ' ' . mb_substr($e->getMessage(), 0, 120);
                    continue;
                }
                throw $e;
            }
            $rows = (array) ($resp['result']['rows'] ?? $resp['rows'] ?? []);
            if (!$rows) {
                // Отчёт за месяц ещё не сформирован — не стираем то, что уже загружено
                continue;
            }
            $loaded[] = $ym;
            DB::exec('DELETE FROM oz_realization WHERE store_id = ? AND month = ?', [$storeId, $ym]);
            $pdo = DB::pdo();
            $stmt = $pdo->prepare('INSERT INTO oz_realization (store_id, month, row_no, posting_number, sku, offer_id, name, barcode, order_date,
                    seller_price, commission_ratio, sales_qty, sales_price, sales_total, sales_commission, sales_bonus, sales_stars, sales_comp,
                    delivery_qty, delivery_total, delivery_comm, return_qty, return_total, return_comm, return_bonus, raw, updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE seller_price = VALUES(seller_price), sales_qty = VALUES(sales_qty), sales_total = VALUES(sales_total),
                    sales_commission = VALUES(sales_commission), delivery_qty = VALUES(delivery_qty), delivery_total = VALUES(delivery_total),
                    return_qty = VALUES(return_qty), return_total = VALUES(return_total), return_comm = VALUES(return_comm), updated_at = VALUES(updated_at)');
            $num = static fn($v) => is_numeric($v) ? (float) $v : 0.0;
            $pdo->beginTransaction();
            try {
                foreach ($rows as $i => $r) {
                    $item = is_array($r['item'] ?? null) ? $r['item'] : [];
                    $order = is_array($r['order'] ?? null) ? $r['order'] : [];
                    $dc = is_array($r['delivery_commission'] ?? null) ? $r['delivery_commission'] : [];
                    $rc = is_array($r['return_commission'] ?? null) ? $r['return_commission'] : [];
                    $price = $num($r['seller_price_per_instance'] ?? $item['seller_price_per_instance'] ?? 0);
                    $ratio = $num($r['commission_ratio'] ?? 0);
                    $qty = (int) ($dc['quantity'] ?? $item['quantity'] ?? 0);
                    $salesTotal = round($price * ($qty > 0 ? $qty : 0), 2);
                    // posting_number и sku входят в первичный ключ — только не-null значения
                    $postingNo = mb_substr((string) ($order['posting_number'] ?? ''), 0, 64);
                    $skuVal = isset($item['sku']) ? (int) $item['sku'] : 0;
                    $stmt->execute([
                        $storeId, $ym, (int) ($r['row_no'] ?? $i + 1), $postingNo,
                        $skuVal, mb_substr((string) ($item['offer_id'] ?? ''), 0, 120) ?: null,
                        mb_substr((string) ($item['name'] ?? ''), 0, 255) ?: null, mb_substr((string) ($item['barcode'] ?? ''), 0, 64) ?: null,
                        isset($order['created_date']) && $order['created_date'] ? substr((string) $order['created_date'], 0, 10) : null,
                        $price, $ratio, $qty, $price, $salesTotal, round($salesTotal * $ratio, 2), $num($dc['bonus'] ?? 0), $num($dc['stars'] ?? 0),
                        $num($dc['compensation'] ?? 0),
                        (int) ($dc['quantity'] ?? 0), $num($dc['total'] ?? $dc['amount'] ?? 0), $num($dc['commission'] ?? 0),
                        (int) ($rc['quantity'] ?? 0), $num($rc['total'] ?? $rc['amount'] ?? 0), $num($rc['commission'] ?? 0), $num($rc['bonus'] ?? 0),
                        json_encode($r, JSON_UNESCAPED_UNICODE), now(),
                    ]);
                    if (!empty($item['sku'])) {
                        OzonProducts::remember($storeId, (int) $item['sku'], $item['offer_id'] ?? null, $item['name'] ?? null);
                    }
                    $count++;
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        }
        return $count;
    }

    // ------------------------------------------------------------------ 7. Финансы: начисления по дням

    private function syncAccruals(): int
    {
        $storeId = (int) $this->store['id'];
        $state = $this->state('accr_state') ?: [];
        $trial = (bool) ($this->plan['trial'] ?? false);
        // Пробный период закончился оплатой — догружаем начисления за всю историю (12 месяцев)
        if (!$trial && !empty($state['trial'])) {
            $state = [];
        }
        $day = $state['day'] ?? null;
        if ($day === null) {
            $months = $trial ? max(1, (int) config('app.trial_reports', 3)) : 12;
            $day = date('Y-m-01', strtotime('first day of this month') - ($months - 1) * 32 * 86400);
            // Начинаем с месяца, за который уже есть отчёт о реализации: не тратим сотни пустых запросов
            $firstReal = (string) (DB::value('SELECT MIN(month) FROM oz_realization WHERE store_id = ?', [$storeId]) ?: '');
            if ($firstReal !== '') {
                $cand = $firstReal . '-01';
                if ($cand > $day) {
                    $day = $cand;
                }
            }
        }
        $lastId = (string) ($state['last_id'] ?? '');
        $yesterday = date('Y-m-d', strtotime('yesterday'));
        $processed = 0;
        $count = 0;
        $started = microtime(true);
        while ($day <= $yesterday && microtime(true) - $started < 20) {
            $resp = $this->oz->accrualsByDay($day, $lastId);
            $rows = (array) ($resp['accruals'] ?? []);
            $count += $this->storeAccruals($storeId, $rows);
            $lastId = (string) ($resp['last_id'] ?? '');
            if ($lastId !== '' && $rows) {
                // Есть следующие страницы этого дня — продолжим в следующем проходе
                $this->saveState('accr_state', ['day' => $day, 'last_id' => $lastId, 'trial' => $trial]);
                $this->setNext('accr_next_at', 10);
                DB::exec('UPDATE stores SET accr_ok_at = ? WHERE id = ?', [now(), $storeId]);
                return $count;
            }
            $processed++;
            $day = date('Y-m-d', strtotime($day) + 86400);
            $lastId = '';
            // По 30 дней за проход: история за 12 месяцев догружается за ~13 запусков cron
            if ($processed >= 30) {
                break;
            }
        }
        $more = $day <= $yesterday;
        if (!$more) {
            // История догружена. Ozon дописывает начисления задним числом (например, «Доставка до СЦ партнёрами»),
            // поэтому следующий проход снова перечитывает последние 7 дней — повторные строки просто обновятся.
            $back = date('Y-m-d', strtotime($yesterday) - 6 * 86400);
            if ($back < $day) {
                $day = $back;
            }
        }
        $this->saveState('accr_state', ['day' => $day, 'last_id' => '', 'trial' => $trial]);
        DB::exec('UPDATE stores SET accr_ok_at = ? WHERE id = ?', [now(), $storeId]);
        $this->setNext('accr_next_at', $more ? 5 : 6 * 3600);
        return $count;
    }

    /** Записывает начисления одного дня (по одной строке на каждую компоненту). */
    private function storeAccruals(int $storeId, array $rows): int
    {
        $pdo = DB::pdo();
        $stmt = $pdo->prepare('INSERT INTO oz_accruals (store_id, accrual_id, day, kind, posting_number, sku, type_id, type_name, amount, currency,
                sale_amount, sale_price, seller_price, commission, sale_commission, bonus, coinvestment, delivery, qty, delivery_schema, source, accr_key, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE amount = VALUES(amount), type_name = VALUES(type_name), sale_amount = VALUES(sale_amount),
                commission = VALUES(commission), sale_commission = VALUES(sale_commission), bonus = VALUES(bonus),
                coinvestment = VALUES(coinvestment), delivery = VALUES(delivery), qty = VALUES(qty), created_at = VALUES(created_at)');
        $types = [];
        foreach (DB::all('SELECT type_id, name FROM oz_accrual_types WHERE store_id = ?', [$storeId]) as $t) {
            $types[(int) $t['type_id']] = (string) $t['name'];
        }
        $num = static function ($v): float {
            if (is_array($v)) {
                $v = $v['amount'] ?? 0;
            }
            return is_numeric($v) ? round((float) $v, 2) : (is_numeric(str_replace([' ', ','], ['', '.'], (string) $v)) ? round((float) str_replace([' ', ','], ['', '.'], (string) $v), 2) : 0.0);
        };
        $cur = static function ($v): ?string {
            $c = is_array($v) ? ($v['currency'] ?? null) : null;
            return $c !== null ? strtoupper((string) $c) : null;
        };
        $n = 0;
        $pdo->beginTransaction();
        try {
            foreach ($rows as $a) {
                $accrualId = (int) ($a['accrual_id'] ?? 0);
                $date = substr((string) ($a['date'] ?? ''), 0, 10);
                if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    continue;
                }
                $cat = (string) ($a['accrued_category'] ?? 'UNSPECIFIED');
                $posting = is_array($a['posting'] ?? null) ? $a['posting'] : [];
                $postingNumber = (string) ($posting['posting_number'] ?? $a['unit_number'] ?? '');
                $schema = isset($posting['delivery_schema']) ? mb_substr((string) $posting['delivery_schema'], 0, 16) : null;
                $currency = $cur($a['total_amount'] ?? null);
                // Валюта начислений (у продавцов из КГ/РБ бывает не равна валюте цен кабинета)
                if ($currency !== null && $currency !== '' && $currency !== ($this->store['fin_currency'] ?? null)) {
                    DB::exec('UPDATE stores SET fin_currency = ? WHERE id = ?', [$currency, $storeId]);
                    $this->store['fin_currency'] = $currency;
                }
                $put = static function (string $kind, ?int $sku, ?int $typeId, string $typeName, float $amount, array $extra = []) use (
                    $stmt, $storeId, $accrualId, $date, $postingNumber, $schema, $currency, $types, &$n
                ): void {
                    $key = md5($accrualId . '|' . $kind . '|' . ($sku ?? 0) . '|' . ($typeId ?? 0) . '|' . $date);
                    $stmt->execute([
                        $storeId, $accrualId, $date, $kind, $postingNumber !== '' ? mb_substr($postingNumber, 0, 64) : null, $sku, $typeId,
                        $typeName !== '' ? mb_substr($typeName, 0, 160) : ($typeId !== null ? ($types[$typeId] ?? null) : null), $amount, $currency,
                        $extra['sale_amount'] ?? 0, $extra['sale_price'] ?? 0, $extra['seller_price'] ?? 0, $extra['commission'] ?? 0,
                        $extra['sale_commission'] ?? 0, $extra['bonus'] ?? 0, $extra['coinvestment'] ?? 0, $extra['delivery'] ?? 0,
                        (int) ($extra['qty'] ?? 0), $extra['schema'] ?? $schema, 'accrual', $key, now(),
                    ]);
                    $n++;
                };
                foreach ((array) ($posting['products'] ?? []) as $pr) {
                    $sku = isset($pr['sku']) ? (int) $pr['sku'] : null;
                    $comm = is_array($pr['commission'] ?? null) ? $pr['commission'] : [];
                    $delivery = is_array($pr['delivery'] ?? null) ? $pr['delivery'] : [];
                    $saleAmount = $num($comm['sale_amount'] ?? 0);
                    $salePrice = $num($comm['sale_price'] ?? 0);
                    $sellerPrice = $num($comm['seller_price'] ?? 0);
                    $commission = $num($comm['commission'] ?? 0);
                    $saleCommission = $num($comm['sale_commission'] ?? 0);
                    $bonus = $num($comm['bonus'] ?? 0);
                    $coinvest = $num($comm['coinvestment'] ?? 0);
                    $deliveryTotal = $num($delivery['total_accrued'] ?? 0);
                    if ($saleAmount !== 0.0 || $commission !== 0.0 || $sellerPrice !== 0.0) {
                        // Количество берём из ответа Ozon (quantity); если его нет — оцениваем по сумме и цене
                        $qtySale = (int) ($pr['quantity'] ?? 0);
                        if ($qtySale <= 0 && $salePrice > 0) {
                            $qtySale = max(1, (int) round($saleAmount / $salePrice));
                        }
                        $put('sale', $sku, null, 'Реализация', $saleAmount, [
                            'sale_amount' => $saleAmount, 'sale_price' => $salePrice, 'seller_price' => $sellerPrice,
                            'commission' => $commission, 'sale_commission' => $saleCommission, 'bonus' => $bonus, 'coinvestment' => $coinvest,
                            'qty' => $qtySale,
                        ]);
                    }
                    foreach ((array) ($delivery['services'] ?? []) as $sv) {
                        $tid = isset($sv['type_id']) ? (int) $sv['type_id'] : null;
                        $put('delivery', $sku, $tid, '', $num($sv['accrued'] ?? 0), ['delivery' => $num($sv['accrued'] ?? 0)]);
                    }
                    if (!$delivery['services'] && $deliveryTotal !== 0.0) {
                        $put('delivery', $sku, null, 'Доставка', $deliveryTotal, ['delivery' => $deliveryTotal]);
                    }
                    if ($sku) {
                        OzonProducts::remember($storeId, $sku, null);
                    }
                }
                foreach ((array) ($a['item_fees']['fees'] ?? []) as $block) {
                    $sku = isset($block['sku']) ? (int) $block['sku'] : null;
                    foreach ((array) ($block['fees'] ?? []) as $fee) {
                        $tid = isset($fee['type_id']) ? (int) $fee['type_id'] : null;
                        $put('fee', $sku, $tid, '', $num($fee['accrued'] ?? 0));
                    }
                    if ($sku) {
                        OzonProducts::remember($storeId, $sku, null);
                    }
                }
                if (is_array($a['non_item_fee'] ?? null)) {
                    $fee = $a['non_item_fee'];
                    $tid = isset($fee['type_id']) ? (int) $fee['type_id'] : null;
                    $put('non_item', null, $tid, '', $num($fee['accrued'] ?? 0));
                }
                foreach ((array) ($a['container_fees']['fees'] ?? []) as $fee) {
                    $tid = isset($fee['type_id']) ? (int) $fee['type_id'] : null;
                    $put('container', null, $tid, '', $num($fee['accrued'] ?? 0));
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $n;
    }

    /** Первичная загрузка отправлений завершена (FBS или FBO) — после этого включаются финансы. */
    private function initialComplete(): bool
    {
        return !empty($this->store['fbs_ok_at']) || !empty($this->store['fbo_ok_at']);
    }
}
