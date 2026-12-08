<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Services\Plans;
use App\Services\OzonPostings;

/** JSON для живой ленты (опрашивается браузером). */
/** JSON для живой ленты Ozon (опрашивается браузером). */
final class OzonApiController
{
    public function feed(): never
    {
        Auth::require();
        $account = Auth::account();
        $plan = Plans::forUser($account);
        [$storeIds, $f] = OzonFeedController::filters($account, $plan);
        $profit = OzonFeedController::profitSettings($account, $plan);
        fx_feed($account, $storeIds);
        session_write_close();

        $beforeId = input('before_id') !== null ? (int) input('before_id') : null;
        $beforeDate = input('before_date') !== null ? (string) input('before_date') : null;
        $postings = OzonPostings::list($storeIds, $f, 50, $beforeId, $beforeDate, $profit);

        $payload = [
            'orders'      => $postings,
            'has_more'    => count($postings) === 50,
            'server_time' => $this->serverMark(),
        ];
        if ($beforeId === null) {
            $payload['kpi'] = OzonPostings::kpi($storeIds, $f, $profit);
            $payload['chart'] = OzonPostings::chart($storeIds, $f);
            $payload['top'] = OzonPostings::topProducts($storeIds, $f);
            $payload['sync'] = $this->syncInfo($storeIds);
        }
        json_response($payload);
    }

    public function updates(): never
    {
        Auth::require();
        $account = Auth::account();
        $plan = Plans::forUser($account);
        [$storeIds, $f] = OzonFeedController::filters($account, $plan);
        $profit = OzonFeedController::profitSettings($account, $plan);
        fx_feed($account, $storeIds);
        session_write_close();
        $since = (string) input('since', '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d+)?$/', $since)) {
            $since = date('Y-m-d H:i:s', time() - 60);
        }
        $changed = OzonPostings::changedSince($storeIds, $f, $since, $profit);
        json_response([
            'orders'      => $changed,
            'kpi'         => $changed ? OzonPostings::kpi($storeIds, $f, $profit) : null,
            'server_time' => $this->serverMark(),
            'sync'        => $this->syncInfo($storeIds),
        ]);
    }

    /** Метка времени БД с миллисекундами — от неё считаем «что изменилось». */
    private function serverMark(): string
    {
        return (string) DB::value("SELECT DATE_FORMAT(NOW(3) - INTERVAL 2 SECOND, '%Y-%m-%d %H:%i:%s.%f')");
    }

    private function syncInfo(array $storeIds): array
    {
        if (!$storeIds) {
            return ['last' => null, 'errors' => []];
        }
        $in = implode(',', array_map('intval', $storeIds));
        $rows = DB::all("SELECT id, name, fbs_ok_at, fbo_ok_at, returns_ok_at, cards_ok_at, last_error, initial_done FROM stores WHERE id IN ($in)");
        $last = null;
        $errors = [];
        $loading = false;
        foreach ($rows as $r) {
            foreach (['fbs_ok_at', 'fbo_ok_at', 'returns_ok_at'] as $c) {
                if ($r[$c] && (!$last || $r[$c] > $last)) {
                    $last = $r[$c];
                }
            }
            if ($r['last_error']) {
                $errors[] = $r['name'] . ': ' . $r['last_error'];
            }
            if (!(int) $r['initial_done']) {
                $loading = true;
            }
        }
        return ['last' => $last ? date('c', strtotime($last)) : null, 'errors' => $errors, 'loading' => $loading];
    }
}
