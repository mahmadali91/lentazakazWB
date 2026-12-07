<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\DB;
use App\Ozon\OzonClient;
use App\Ozon\OzonException;

/**
 * Магазины Ozon (stores.marketplace = 'ozon'): проверка ключей Seller API, подключение, замена ключей.
 * Колонки общие с WB: token_enc — Api-Key (зашифрован), token_hint, token_expires_at, seller_name/tin/country;
 * свои — client_id, roles (роли ключа и доступные разделы), is_premium. Перенесено из проекта oz.linkoz.ru.
 */
final class OzonStores
{
    /** Разделы, которые проверяем у ключа. */
    public const SCOPE_LABELS = [
        'postings' => 'Отправления — FBS/FBO/rFBS',
        'products' => 'Товары — карточки, артикулы, фото',
        'prices'   => 'Цены и тарифы Ozon',
        'stocks'   => 'Остатки — FBO/FBS/rFBS',
        'returns'  => 'Возвраты — FBO/FBS',
        'finance'  => 'Финансы — отчёт о реализации, начисления Ozon',
    ];

    /**
     * Проверяет пару Client-Id + Api-Key и определяет доступные разделы.
     * @return array{client_id: string, company: array, roles: array, scopes: array, expires_at: ?string, premium: bool}
     */
    public static function inspectKeys(string $clientId, string $apiKey): array
    {
        $clientId = trim($clientId);
        $apiKey = trim($apiKey);
        if (!preg_match('/^\d{4,20}$/', $clientId)) {
            throw new \InvalidArgumentException('Client-Id — это число из кабинета Ozon (Настройки → Seller API). Скопируйте его полностью.');
        }
        if (strlen($apiKey) < 20) {
            throw new \InvalidArgumentException('Похоже, это не Api-Key. Скопируйте ключ целиком из раздела Seller API.');
        }
        $oz = new OzonClient($clientId, $apiKey);
        try {
            $info = $oz->sellerInfo();
        } catch (OzonException $e) {
            if ($e->isAuthError()) {
                throw new \InvalidArgumentException('Ozon отклонил ключ (' . $e->status . '). Проверьте Client-Id и Api-Key: ключ показывается только один раз при создании.');
            }
            throw new \InvalidArgumentException('Не удалось проверить ключи: ' . $e->humanMessage());
        }
        $company = is_array($info['company'] ?? null) ? $info['company'] : [];
        $roles = [];
        $expires = null;
        try {
            $r = $oz->roles();
            $expires = !empty($r['expires_at']) ? oz_time((string) $r['expires_at']) : null;
            foreach ((array) ($r['roles'] ?? []) as $role) {
                if (is_array($role) && !empty($role['name'])) {
                    $roles[] = ['name' => (string) $role['name'], 'methods' => count((array) ($role['methods'] ?? []))];
                }
            }
        } catch (OzonException) {
            // /v1/roles недоступен — не мешает работать, роли проверим запросами ниже
        }

        $since = gmdate('Y-m-d\TH:i:s\Z', time() - 172800);
        $to = gmdate('Y-m-d\TH:i:s\Z');
        $checks = [
            'postings' => static fn(OzonClient $c) => $c->postingFbsList(['since' => $since, 'to' => $to], '', 1),
            'products' => static fn(OzonClient $c) => $c->productList([], '', 1),
            'prices'   => static fn(OzonClient $c) => $c->productPrices([], '', 1),
            'stocks'   => static fn(OzonClient $c) => $c->productStocks([], '', 1),
            'returns'  => static fn(OzonClient $c) => $c->returnsList(['logistic_return_date' => ['time_from' => gmdate('Y-m-d\TH:i:s\Z', time() - 7 * 86400), 'time_to' => $to]], 1),
            'finance'  => static fn(OzonClient $c) => $c->accrualTypes(),
        ];
        $scopes = [];
        foreach ($checks as $name => $fn) {
            try {
                $fn($oz);
                $scopes[$name] = true;
            } catch (OzonException $e) {
                $scopes[$name] = $e->isRateLimit(); // лимит — не отказ в доступе
            } catch (\Throwable) {
                $scopes[$name] = false;
            }
        }
        // FBO-продавцу метод FBS может быть недоступен, а отправления — быть
        if (!$scopes['postings']) {
            try {
                $oz->postingFboList(['since' => $since, 'to' => $to], '', 1);
                $scopes['postings'] = true;
            } catch (OzonException $e) {
                $scopes['postings'] = $e->isRateLimit();
            }
        }
        if (empty($scopes['postings']) && empty($scopes['products'])) {
            throw new \InvalidArgumentException('Ключу не хватает прав: не удалось получить ни отправления, ни товары. '
                . 'В кабинете Ozon → Настройки → Seller API создайте ключ с ролями «Заказы FBS/FBO», «Товары», «Цены и остатки», «Финансы» (или Admin).');
        }
        return ['client_id' => $clientId, 'company' => $company, 'roles' => $roles, 'scopes' => $scopes, 'expires_at' => $expires, 'premium' => self::isPremium($info)];
    }

    /** Premium-подписка влияет на доступность части аналитики и ежедневных отчётов реализации. */
    public static function isPremium(array $sellerInfo): bool
    {
        foreach ((array) ($sellerInfo['ratings'] ?? []) as $r) {
            if (str_contains(mb_strtolower((string) ($r['name'] ?? '')), 'premium')) {
                $status = (string) ($r['current_value']['status'] ?? '');
                return $status === 'OK' || (float) ($r['current_value']['value'] ?? 0) > 0;
            }
        }
        return false;
    }

    /** Один кабинет Ozon подключается в сервис только один раз. */
    private static function ensureUnique(int $userId, string $clientId, ?int $exceptStoreId = null): void
    {
        $dup = DB::one("SELECT s.id, s.name, s.user_id, u.tg_chat_id FROM stores s JOIN users u ON u.id = s.user_id
            WHERE s.marketplace = 'ozon' AND s.client_id = ? AND s.id <> ? LIMIT 1", [$clientId, (int) $exceptStoreId]);
        if (!$dup) {
            return;
        }
        if ((int) $dup['user_id'] === $userId) {
            if ($exceptStoreId !== null) {
                return;
            }
            throw new \InvalidArgumentException('Этот кабинет Ozon уже подключён в вашем кабинете — магазин «' . $dup['name'] . '».');
        }
        log_message('stores', 'повторное подключение кабинета Ozon ' . $clientId . ': клиент ' . client_code($userId)
            . ', уже подключён у клиента ' . client_code((int) $dup['user_id']) . ', магазин ' . $dup['id']);
        if ($dup['tg_chat_id'] && Telegram::enabled()) {
            Telegram::send($dup['tg_chat_id'], '⚠️ Кто-то попытался подключить ваш кабинет Ozon в другой аккаунт сервиса (ID клиента '
                . client_code($userId) . '). Подключение отклонено. Если это не вы — перевыпустите Api-Key в кабинете Ozon.');
        }
        throw new \InvalidArgumentException('Этот кабинет Ozon уже подключён в сервисе к кабинету клиента ID ' . client_code((int) $dup['user_id'])
            . '. Один кабинет Ozon можно подключить только один раз. Если это ваш кабинет — напишите в поддержку.');
    }

    private static function rolesJson(array $info): string
    {
        return (string) json_encode(['key_roles' => $info['roles'], 'scopes' => $info['scopes']], JSON_UNESCAPED_UNICODE);
    }

    public static function create(int $userId, string $name, string $clientId, string $apiKey, array $finance = []): int
    {
        $info = self::inspectKeys($clientId, $apiKey);
        self::ensureUnique($userId, $info['client_id']);
        $company = $info['company'];
        $companyName = trim((string) ($company['name'] ?? $company['legal_name'] ?? ''));
        $currency = strtoupper((string) ($company['currency'] ?? 'RUB'));
        return DB::insert('stores', [
            'user_id'          => $userId,
            'marketplace'      => 'ozon',
            'name'             => $name !== '' ? mb_substr($name, 0, 120) : mb_substr($companyName !== '' ? $companyName : 'Магазин Ozon', 0, 120),
            'client_id'        => $info['client_id'],
            'seller_name'      => mb_substr($companyName, 0, 255),
            'seller_tin'       => mb_substr((string) ($company['inn'] ?? ''), 0, 20),
            'seller_country'   => mb_substr((string) ($company['country'] ?? ''), 0, 8),
            'currency'         => $currency !== '' ? $currency : 'RUB',
            'token_enc'        => Crypto::encrypt(trim($apiKey)),
            'token_hint'       => '…' . substr(trim($apiKey), -6),
            'token_expires_at' => $info['expires_at'],
            'roles'            => self::rolesJson($info),
            'is_premium'       => $info['premium'] ? 1 : 0,
            'created_at'       => now(),
        ] + ($finance ?: StoreService::financeInput([])));
    }

    public static function updateKeys(array $store, string $clientId, string $apiKey): void
    {
        $info = self::inspectKeys($clientId, $apiKey);
        self::ensureUnique((int) $store['user_id'], $info['client_id'], (int) $store['id']);
        $company = $info['company'];
        DB::update('stores', [
            'client_id'        => $info['client_id'],
            'token_enc'        => Crypto::encrypt(trim($apiKey)),
            'token_hint'       => '…' . substr(trim($apiKey), -6),
            'token_expires_at' => $info['expires_at'],
            'roles'            => self::rolesJson($info),
            'is_premium'       => $info['premium'] ? 1 : 0,
            'seller_name'      => mb_substr((string) ($company['name'] ?? $store['seller_name']), 0, 255),
            'seller_tin'       => mb_substr((string) ($company['inn'] ?? $store['seller_tin']), 0, 20),
            'last_error'       => null,
            'last_error_at'    => null,
            // Ключ заменён — все источники проверим заново
            'fbs_next_at' => null, 'fbo_next_at' => null, 'cards_next_at' => null, 'prices_next_at' => null,
            'stocks_next_at' => null, 'returns_next_at' => null, 'fin_next_at' => null, 'real_next_at' => null,
            'accr_next_at' => null, 'ads_next_at' => null, 'fin_state' => null, 'real_state' => null, 'accr_state' => null,
        ], 'id = :id', ['id' => $store['id']]);
    }

    /** Доступные разделы ключа из сохранённого JSON ролей. */
    public static function scopes(array $store): array
    {
        $j = json_decode((string) ($store['roles'] ?? ''), true) ?: [];
        return is_array($j['scopes'] ?? null) ? $j['scopes'] : array_fill_keys(array_keys(self::SCOPE_LABELS), true);
    }

    public static function keyRoles(array $store): array
    {
        $j = json_decode((string) ($store['roles'] ?? ''), true) ?: [];
        return is_array($j['key_roles'] ?? null) ? $j['key_roles'] : [];
    }

    /** Клиент API для магазина. */
    public static function client(array $store): OzonClient
    {
        return new OzonClient((string) $store['client_id'], Crypto::decrypt((string) $store['token_enc']));
    }
}
