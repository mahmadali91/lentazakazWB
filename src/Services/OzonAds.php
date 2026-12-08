<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\DB;
use App\Ozon\OzonClient;
use App\Ozon\OzonException;

/**
 * Реклама Ozon через Performance API (api-performance.ozon.ru).
 *
 * Ключи выдаются в кабинете Ozon → Настройки → API-ключи → вкладка Performance API:
 * создаётся сервисный аккаунт, у него client_id (похож на адрес почты) и client_secret.
 * Токен живёт ~30 минут — обмениваем его по client_credentials и кэшируем в stores.perf_token.
 *
 * Берём статистику по товарам «Оплата за клик» (/api/client/statistics/products/sku) за вчера и сегодня
 * (Ozon не отдаёт по этому методу более ранние дни):
 * расход, клики, заказы, выручку — по каждому SKU. Эти данные нужны для строки «Реклама на SKU» в финансах.
 */
final class OzonAds
{
    public static function enabled(array $store): bool
    {
        return !empty($store['perf_client_id']) && !empty($store['perf_secret_enc']);
    }

    /** Токен Performance API (из кэша или новый). */
    public static function token(array $store): string
    {
        $exp = !empty($store['perf_token_exp']) ? strtotime((string) $store['perf_token_exp']) : 0;
        if (!empty($store['perf_token']) && $exp > time() + 120) {
            return (string) $store['perf_token'];
        }
        $r = OzonClient::performanceToken((string) $store['perf_client_id'], Crypto::decrypt((string) $store['perf_secret_enc']));
        $token = (string) $r['access_token'];
        $expAt = date('Y-m-d H:i:s', time() + max(60, (int) $r['expires_in'] - 60));
        DB::exec('UPDATE stores SET perf_token = ?, perf_token_exp = ? WHERE id = ?', [$token, $expAt, $store['id']]);
        return $token;
    }

    /** Подключение ключей Performance API: проверяем обмен токена и сохраняем его зашифрованным. */
    public static function connect(array $store, string $clientId, string $secret): void
    {
        $clientId = trim($clientId);
        $secret = trim($secret);
        if ($clientId === '' || $secret === '') {
            throw new \InvalidArgumentException('Укажите client_id и client_secret из вкладки Performance API.');
        }
        try {
            $r = OzonClient::performanceToken($clientId, $secret);
        } catch (OzonException $e) {
            throw new \InvalidArgumentException('Performance API не принял ключи: ' . $e->getMessage());
        }
        DB::exec('UPDATE stores SET perf_client_id = ?, perf_secret_enc = ?, perf_token = ?, perf_token_exp = ?, ads_next_at = NULL WHERE id = ?', [
            mb_substr($clientId, 0, 190), Crypto::encrypt($secret), (string) $r['access_token'],
            date('Y-m-d H:i:s', time() + max(60, (int) $r['expires_in'] - 60)), $store['id'],
        ]);
    }

    public static function disconnect(int $storeId): void
    {
        DB::exec('UPDATE stores SET perf_client_id = NULL, perf_secret_enc = NULL, perf_token = NULL, perf_token_exp = NULL WHERE id = ?', [$storeId]);
        DB::exec('DELETE FROM oz_ads WHERE store_id = ?', [$storeId]);
    }

    /**
     * Синхронизация рекламы: вчера и сегодня, по кампаниям и SKU.
     * @return int число строк
     */
    public static function sync(array $store): int
    {
        if (!self::enabled($store)) {
            return 0;
        }
        $token = self::token($store);
        $oz = new OzonClient((string) $store['client_id'], Crypto::decrypt((string) $store['token_enc']), $token);

        $campaigns = [];
        try {
            $resp = $oz->perfCampaigns();
            $list = $resp['list'] ?? $resp['campaigns'] ?? $resp;
            foreach ((array) $list as $c) {
                if (is_array($c) && isset($c['id'])) {
                    $campaigns[(string) $c['id']] = (string) ($c['title'] ?? $c['name'] ?? '');
                }
            }
        } catch (OzonException $e) {
            if ($e->isAuthError()) {
                DB::exec('UPDATE stores SET perf_token = NULL, perf_token_exp = NULL WHERE id = ?', [$store['id']]);
            }
            throw $e;
        }

        // Ozon отдаёт статистику по SKU только за вчера и сегодня (dateFrom не раньше вчерашнего дня),
        // поэтому каждый день запрашиваем эти два дня по отдельности — история копится с момента подключения.
        $rows = [];
        $ids = array_keys($campaigns);
        foreach ([date('Y-m-d', strtotime('yesterday')), date('Y-m-d')] as $day) {
            foreach (array_chunk($ids, 50) as $chunk) {
                try {
                    $resp = $oz->perfProductsSku(array_values($chunk), $day, $day);
                    foreach ((array) ($resp['rows'] ?? []) as $r) {
                        if (empty($r['date'])) {
                            $r['date'] = $day;
                        }
                        $rows[] = $r;
                    }
                } catch (OzonException $e) {
                    if ($e->isRateLimit()) {
                        break 2;
                    }
                    throw $e;
                }
                usleep(200000);
            }
        }

        $count = 0;
        $pdo = DB::pdo();
        $stmt = $pdo->prepare('INSERT INTO oz_ads (store_id, day, campaign_id, campaign_name, sku, spend, views, clicks, orders, revenue, updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE campaign_name = VALUES(campaign_name), spend = VALUES(spend), views = VALUES(views),
                clicks = VALUES(clicks), orders = VALUES(orders), revenue = VALUES(revenue), updated_at = VALUES(updated_at)');
        $pdo->beginTransaction();
        try {
            foreach ($rows as $r) {
                $day = substr((string) ($r['date'] ?? ''), 0, 10);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                    continue;
                }
                $cid = (string) ($r['campaignId'] ?? '');
                $sku = (int) ($r['sku'] ?? 0);
                $spend = is_numeric($r['expense'] ?? null) ? (float) $r['expense'] : 0.0;
                $stmt->execute([
                    $store['id'], $day, mb_substr($cid, 0, 32), mb_substr($campaigns[$cid] ?? '', 0, 255), $sku,
                    round($spend, 2), (int) ($r['views'] ?? $r['shows'] ?? 0), (int) ($r['clicks'] ?? 0),
                    (int) ($r['orders'] ?? 0), round((float) ($r['modelSales'] ?? $r['revenue'] ?? 0), 2), now(),
                ]);
                $count++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        DB::exec('UPDATE stores SET ads_ok_at = ? WHERE id = ?', [now(), $store['id']]);
        return $count;
    }
}
