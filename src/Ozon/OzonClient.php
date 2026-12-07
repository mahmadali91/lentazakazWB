<?php
declare(strict_types=1);

namespace App\Ozon;

use App\Core\Config;

/**
 * Клиент Ozon Seller API и Ozon Performance API.
 *
 * Seller API: заголовки Client-Id + Api-Key, почти все методы — POST с JSON-телом (даже чтение).
 * Performance API: OAuth2 client_credentials (client_id/client_secret из вкладки Performance API),
 * токен передаётся заголовком Authorization: Bearer.
 *
 * Документация: docs/OZON_API.md (конспект официальных OpenAPI-спецификаций, снимок 2026-10-18).
 */
final class OzonClient
{
    private const DEFAULT_HOSTS = [
        'seller'      => 'https://api-seller.ozon.ru',
        'performance' => 'https://api-performance.ozon.ru',
    ];

    private ?string $lastRateInfo = null;

    public function __construct(
        private readonly string $clientId,
        private readonly string $apiKey,
        private readonly ?string $perfToken = null,
    ) {
    }

    public function clientId(): string
    {
        return $this->clientId;
    }

    private function host(string $service): string
    {
        $host = Config::get('ozon.hosts.' . $service) ?: (self::DEFAULT_HOSTS[$service] ?? null);
        if (!$host) {
            throw new \InvalidArgumentException("Неизвестный сервис Ozon: $service");
        }
        return rtrim((string) $host, '/');
    }

    /**
     * Запрос к API. $body — JSON-тело для POST или параметры строки запроса для GET.
     * @return array<mixed>
     */
    public function request(string $method, string $path, array $body = [], string $service = 'seller'): array
    {
        $method = strtoupper($method);
        $url = $this->host($service) . $path;
        $headers = [
            'Accept: application/json',
            'User-Agent: MarketAnalytics/' . APP_VERSION,
        ];
        if ($service === 'performance') {
            if ($this->perfToken === null || $this->perfToken === '') {
                throw new OzonException('Не подключён Ozon Performance API: нет токена. Добавьте ключи Performance API в настройках магазина.', 0);
            }
            $headers[] = 'Authorization: Bearer ' . $this->perfToken;
        } else {
            $headers[] = 'Client-Id: ' . $this->clientId;
            $headers[] = 'Api-Key: ' . $this->apiKey;
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => (int) Config::get('ozon.timeout', 40),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_ENCODING       => '',
        ];
        $rawHeaders = '';
        $opts[CURLOPT_HEADERFUNCTION] = static function ($ch, string $line) use (&$rawHeaders): int {
            $rawHeaders .= $line;
            return strlen($line);
        };
        if ($method === 'GET') {
            if ($body) {
                $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($body);
            }
            $opts[CURLOPT_HTTPGET] = true;
        } else {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_CUSTOMREQUEST] = $method;
            $opts[CURLOPT_POSTFIELDS] = json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);
        $content = curl_exec($ch);
        if ($content === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new OzonException($err !== '' ? $err : 'Нет соединения с API Ozon', 0);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $this->lastRateInfo = $rawHeaders;

        $data = $content === '' ? [] : json_decode($content, true);
        if ($status >= 400) {
            $msg = '';
            if (is_array($data)) {
                $msg = (string) ($data['message'] ?? $data['error'] ?? $data['errorText'] ?? '');
                if ($msg === '' && !empty($data['details']) && is_array($data['details'])) {
                    $first = $data['details'][0] ?? null;
                    $msg = is_array($first) ? (string) ($first['message'] ?? '') : (string) $first;
                }
            }
            if ($msg === '') {
                $msg = mb_substr(trim(strip_tags((string) $content)), 0, 300);
            }
            $retry = 0;
            if (preg_match('/^Retry-After:\s*(\d+)/mi', $rawHeaders, $m)) {
                $retry = (int) $m[1];
            }
            throw new OzonException($msg !== '' ? $msg : 'Ошибка API Ozon', $status, $retry, is_array($data) ? (int) ($data['code'] ?? 0) : 0);
        }
        if (!is_array($data)) {
            throw new OzonException('Некорректный ответ API Ozon', $status);
        }
        return $data;
    }

    /** Параметры лимитов из последнего ответа (для журнала и диагностики). */
    public function lastRateInfo(): ?string
    {
        return $this->lastRateInfo;
    }

    // ------------------------------------------------------------- кабинет

    /** Информация о кабинете: компания, валюта, налоговая система, рейтинги, Premium. */
    public function sellerInfo(): array
    {
        return $this->request('POST', '/v1/seller/info');
    }

    /** Роли и методы, доступные этому Api-Key, и срок действия ключа (expires_at). */
    public function roles(): array
    {
        return $this->request('POST', '/v1/roles');
    }

    // ------------------------------------------------------------- отправления

    /**
     * FBS-отправления: POST /v4/posting/fbs/list.
     * filter: {since, to, status?, last_changed_status_date?: {from,to}, delivery_method_ids?, provider_ids?}
     */
    public function postingFbsList(array $filter, string $cursor = '', int $limit = 1000, array $with = []): array
    {
        $body = ['filter' => $filter, 'limit' => max(1, min(1000, $limit)), 'sort_dir' => 'ASC'];
        if ($cursor !== '') {
            $body['cursor'] = $cursor;
        }
        if ($with) {
            $body['with'] = $with;
        }
        return $this->request('POST', '/v4/posting/fbs/list', $body);
    }

    /** FBS-отправление по номеру: POST /v3/posting/fbs/get. */
    public function postingFbsGet(string $postingNumber, array $with = []): array
    {
        $body = ['posting_number' => $postingNumber];
        if ($with) {
            $body['with'] = $with;
        }
        return $this->request('POST', '/v3/posting/fbs/get', $body);
    }

    /**
     * FBO-отправления: POST /v3/posting/fbo/list.
     * filter: {since, to, statuses?: [], order_numbers?, posting_numbers?}
     */
    public function postingFboList(array $filter, string $cursor = '', int $limit = 1000, array $with = []): array
    {
        $body = ['filter' => $filter, 'limit' => max(1, min(1000, $limit)), 'sort_dir' => 'ASC'];
        if ($cursor !== '') {
            $body['cursor'] = $cursor;
        }
        if ($with) {
            $body['with'] = $with;
        }
        return $this->request('POST', '/v3/posting/fbo/list', $body);
    }

    public function postingFboGet(string $postingNumber, array $with = []): array
    {
        $body = ['posting_number' => $postingNumber];
        if ($with) {
            $body['with'] = $with;
        }
        return $this->request('POST', '/v2/posting/fbo/get', $body);
    }

    // ------------------------------------------------------------- товары, цены, остатки

    /** Список товаров: POST /v3/product/list (курсор last_id). */
    public function productList(array $filter = [], string $lastId = '', int $limit = 1000): array
    {
        $body = ['filter' => $filter ?: ['visibility' => 'ALL'], 'limit' => max(1, min(1000, $limit))];
        if ($lastId !== '') {
            $body['last_id'] = $lastId;
        }
        return $this->request('POST', '/v3/product/list', $body);
    }

    /** Подробная информация о товарах: POST /v3/product/info/list (до 1000 идентификаторов). */
    public function productInfoList(array $ids): array
    {
        return $this->request('POST', '/v3/product/info/list', $ids);
    }

    /** Цены и тарифы Ozon по товарам: POST /v5/product/info/prices. */
    public function productPrices(array $filter = [], string $cursor = '', int $limit = 1000): array
    {
        $body = ['filter' => $filter ?: ['visibility' => 'ALL'], 'limit' => max(1, min(1000, $limit))];
        if ($cursor !== '') {
            $body['cursor'] = $cursor;
        }
        return $this->request('POST', '/v5/product/info/prices', $body);
    }

    /** Остатки: POST /v4/product/info/stocks. */
    public function productStocks(array $filter = [], string $cursor = '', int $limit = 1000): array
    {
        $body = ['filter' => $filter ?: ['visibility' => 'ALL'], 'limit' => max(1, min(1000, $limit))];
        if ($cursor !== '') {
            $body['cursor'] = $cursor;
        }
        return $this->request('POST', '/v4/product/info/stocks', $body);
    }

    /** Характеристики товара (габариты/вес): POST /v4/product/info/attributes. */
    public function productAttributes(array $filter = [], string $lastId = '', int $limit = 100): array
    {
        $body = ['filter' => $filter ?: ['visibility' => 'ALL'], 'limit' => max(1, min(1000, $limit)), 'sort_dir' => 'ASC'];
        if ($lastId !== '') {
            $body['last_id'] = $lastId;
        }
        return $this->request('POST', '/v4/product/info/attributes', $body);
    }

    // ------------------------------------------------------------- возвраты

    /** Возвраты FBO/FBS: POST /v1/returns/list. Пагинация — last_id последнего возврата (offset не поддерживается). */
    public function returnsList(array $filter, int $limit = 500, int $lastId = 0): array
    {
        $body = ['filter' => $filter, 'limit' => max(1, min(500, $limit))];
        if ($lastId > 0) {
            $body['last_id'] = $lastId;
        }
        return $this->request('POST', '/v1/returns/list', $body);
    }

    // ------------------------------------------------------------- финансы

    /** Справочник типов начислений: POST /v1/finance/accrual/types. */
    public function accrualTypes(): array
    {
        return $this->request('POST', '/v1/finance/accrual/types');
    }

    /** Начисления за день: POST /v1/finance/accrual/by-day (бета), last_id для следующей страницы. */
    public function accrualsByDay(string $date, string $lastId = ''): array
    {
        return $this->request('POST', '/v1/finance/accrual/by-day', ['date' => $date, 'last_id' => $lastId]);
    }

    /** Отчёт о реализации товаров за месяц: POST /v2/finance/realization. */
    public function realization(int $year, int $month): array
    {
        return $this->request('POST', '/v2/finance/realization', ['year' => $year, 'month' => $month]);
    }

    /** Позаказный отчёт о реализации за месяц: POST /v1/finance/realization/posting. */
    public function realizationPosting(int $year, int $month): array
    {
        return $this->request('POST', '/v1/finance/realization/posting', ['year' => $year, 'month' => $month]);
    }

    /** Транзакции: POST /v3/finance/transaction/list (страницы по page_size до 1000). */
    public function transactions(array $filter, int $page = 1, int $pageSize = 1000): array
    {
        return $this->request('POST', '/v3/finance/transaction/list', [
            'filter' => $filter, 'page' => max(1, $page), 'page_size' => max(1, min(1000, $pageSize)),
            'transaction_type' => 'all',
        ]);
    }

    /** Финансовый отчёт (доходы и расходы за половину месяца): POST /v1/finance/cash-flow-statement/list. */
    public function cashFlow(string $from, string $to, int $page = 1, int $pageSize = 100): array
    {
        return $this->request('POST', '/v1/finance/cash-flow-statement/list', [
            'date' => ['from' => $from, 'to' => $to], 'page' => max(1, $page), 'page_size' => max(1, min(1000, $pageSize)),
            'with_details' => true,
        ]);
    }

    /** Отчёт о взаиморасчётах за месяц: POST /v1/finance/mutual-settlement (код отчёта для /v1/report/info). */
    public function mutualSettlement(string $month): array
    {
        return $this->request('POST', '/v1/finance/mutual-settlement', ['date' => $month]);
    }

    /** Список сгенерированных отчётов: POST /v1/report/list. */
    public function reportList(int $page = 1, int $pageSize = 100, string $type = 'ALL'): array
    {
        return $this->request('POST', '/v1/report/list', ['page' => max(1, $page), 'page_size' => max(1, min(1000, $pageSize)), 'report_type' => $type]);
    }

    /** Отчёт по коду: POST /v1/report/info (ссылка на XLSX). */
    public function reportInfo(string $code): array
    {
        return $this->request('POST', '/v1/report/info', ['code' => $code]);
    }

    /** Отчёт о выкупленных Ozon товарах: POST /v1/finance/products/buyout. */
    public function buyoutReport(string $dateFrom, string $dateTo): array
    {
        return $this->request('POST', '/v1/finance/products/buyout', ['date_from' => $dateFrom, 'date_to' => $dateTo]);
    }

    /** Отчёт о компенсациях: POST /v1/finance/compensation. */
    public function compensationReport(string $dateFrom, string $dateTo): array
    {
        return $this->request('POST', '/v1/finance/compensation', ['date_from' => $dateFrom, 'date_to' => $dateTo]);
    }

    /** Отчёт о декомпенсациях: POST /v1/finance/decompensation. */
    public function decompensationReport(string $dateFrom, string $dateTo): array
    {
        return $this->request('POST', '/v1/finance/decompensation', ['date_from' => $dateFrom, 'date_to' => $dateTo]);
    }

    // ------------------------------------------------------------- аналитика (Premium)

    /** Данные аналитики по SKU/дням: POST /v1/analytics/data (Premium, 1 запрос в минуту). */
    public function analyticsData(array $body): array
    {
        return $this->request('POST', '/v1/analytics/data', $body);
    }

    // ------------------------------------------------------------- Performance API

    /** Токен Performance API по client_id/client_secret. @return array{access_token:string, expires_in:int} */
    public static function performanceToken(string $clientId, string $clientSecret): array
    {
        $url = rtrim((string) (Config::get('ozon.hosts.performance') ?: self::DEFAULT_HOSTS['performance']), '/') . '/api/client/token';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(['client_id' => $clientId, 'client_secret' => $clientSecret, 'grant_type' => 'client_credentials']),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_TIMEOUT        => 30,
        ]);
        $content = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $data = is_string($content) ? json_decode($content, true) : null;
        if ($status >= 400 || !is_array($data) || empty($data['access_token'])) {
            $msg = is_array($data) ? (string) ($data['message'] ?? $data['error_description'] ?? $data['error'] ?? '') : '';
            throw new OzonException($msg !== '' ? $msg : 'Performance API не принял ключи', $status);
        }
        return ['access_token' => (string) $data['access_token'], 'expires_in' => (int) ($data['expires_in'] ?? 1800)];
    }

    /** Кампании Performance API: GET /api/client/campaign. */
    public function perfCampaigns(): array
    {
        return $this->request('GET', '/api/client/campaign', [], 'performance');
    }

    /** Дневная статистика по кампаниям: GET /api/client/statistics/daily. */
    public function perfDaily(string $dateFrom, string $dateTo, array $campaignIds = []): array
    {
        $q = ['dateFrom' => $dateFrom, 'dateTo' => $dateTo];
        if ($campaignIds) {
            $q['campaignIds'] = implode(',', array_map('strval', $campaignIds));
        }
        return $this->request('GET', '/api/client/statistics/daily', $q, 'performance');
    }

    /** Статистика по товарам «Оплата за клик»: POST /api/client/statistics/products/sku. */
    public function perfProductsSku(array $campaignIds, string $dateFrom, string $dateTo): array
    {
        return $this->request('POST', '/api/client/statistics/products/sku', [
            'campaignIds' => array_map('strval', $campaignIds), 'dateFrom' => $dateFrom, 'dateTo' => $dateTo,
        ], 'performance');
    }
}
