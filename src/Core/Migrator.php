<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Автоматические миграции схемы БД для уже установленного сервиса.
 * Запускается из index.php и cron; версия кэшируется в storage/cache, чтобы не обращаться к БД на каждый запрос.
 */
final class Migrator
{
    public const VERSION = 30;

    private const AD_PAYMENTS_DDL = "CREATE TABLE IF NOT EXISTS wb_ad_payments (
        store_id    INT UNSIGNED NOT NULL,
        payment_id  BIGINT NOT NULL,
        day         DATE NOT NULL,
        paid_at     DATETIME NULL,
        amount      DECIMAL(12,2) NOT NULL DEFAULT 0,
        type        TINYINT NOT NULL,
        status_id   TINYINT NULL,
        card_status VARCHAR(20) NULL,
        PRIMARY KEY (store_id, payment_id),
        KEY idx_adpay_day (store_id, day),
        CONSTRAINT fk_adpay_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    /** Таблицы Ozon (stores.marketplace = 'ozon'), из проекта oz.linkoz.ru с префиксом oz_. */
    private const OZON_DDL = [
        'oz_postings' => "CREATE TABLE IF NOT EXISTS oz_postings (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  store_id        INT UNSIGNED NOT NULL,
  posting_number  VARCHAR(64) NOT NULL,
  order_number    VARCHAR(64) NULL,
  order_id        BIGINT NULL,
  scheme          VARCHAR(16) NOT NULL DEFAULT 'FBS',
  status          VARCHAR(24) NOT NULL DEFAULT 'awaiting_packaging',
  substatus       VARCHAR(48) NULL,
  cancel_reason   VARCHAR(255) NULL,
  currency        VARCHAR(8) NULL,
  created_at      DATETIME NOT NULL,
  in_process_at   DATETIME NULL,
  shipment_date   DATETIME NULL,
  delivering_date DATETIME NULL,
  status_at       DATETIME NULL,
  warehouse       VARCHAR(160) NULL,
  delivery_type   VARCHAR(64) NULL,
  city            VARCHAR(160) NULL,
  region          VARCHAR(160) NULL,
  is_b2b          TINYINT(1) NOT NULL DEFAULT 0,
  is_premium      TINYINT(1) NOT NULL DEFAULT 0,
  is_express      TINYINT(1) NOT NULL DEFAULT 0,
  total_price     DECIMAL(12,2) NULL,
  items_count     INT NOT NULL DEFAULT 0,
  first_seen_at   DATETIME NOT NULL,
  notified_status VARCHAR(24) NULL,
  row_updated_at  TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_oz_postings_number (store_id, posting_number),
  KEY idx_oz_postings_created (store_id, created_at),
  KEY idx_oz_postings_status_at (store_id, status_at),
  KEY idx_oz_postings_updated (store_id, row_updated_at),
  KEY idx_oz_postings_status (status, first_seen_at),
  CONSTRAINT oz_fk_postings_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'oz_posting_items' => "CREATE TABLE IF NOT EXISTS oz_posting_items (
  store_id    INT UNSIGNED NOT NULL,
  posting_id  BIGINT UNSIGNED NOT NULL,
  sku         BIGINT NOT NULL,
  offer_id    VARCHAR(120) NULL,
  name        VARCHAR(255) NULL,
  quantity    INT NOT NULL DEFAULT 1,
  price       DECIMAL(12,2) NULL,
  currency    VARCHAR(8) NULL,
  PRIMARY KEY (store_id, posting_id, sku),
  KEY idx_oz_pi_sku (store_id, sku),
  CONSTRAINT oz_fk_pi_posting FOREIGN KEY (posting_id) REFERENCES oz_postings (id) ON DELETE CASCADE,
  CONSTRAINT oz_fk_pi_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'oz_products' => "CREATE TABLE IF NOT EXISTS oz_products (
  store_id           INT UNSIGNED NOT NULL,
  sku                BIGINT NOT NULL,
  product_id         BIGINT NULL,
  offer_id           VARCHAR(120) NULL,
  name               VARCHAR(255) NULL,
  category           VARCHAR(255) NULL,
  brand              VARCHAR(160) NULL,
  image              VARCHAR(500) NULL,
  volume_l           DECIMAL(10,3) NULL,
  dims               VARCHAR(40) NULL,
  weight_g           INT NULL,
  cost_price         DECIMAL(12,2) NULL,
  price              DECIMAL(12,2) NULL,
  old_price          DECIMAL(12,2) NULL,
  min_price          DECIMAL(12,2) NULL,
  marketing_price    DECIMAL(12,2) NULL,
  net_price          DECIMAL(12,2) NULL,
  vat                DECIMAL(5,2) NULL,
  commission_fbo     DECIMAL(6,2) NULL,
  commission_fbs     DECIMAL(6,2) NULL,
  commission_rfbs    DECIMAL(6,2) NULL,
  commission_fbp     DECIMAL(6,2) NULL,
  acquiring          DECIMAL(6,2) NULL,
  last_mile_fbo      DECIMAL(10,2) NULL,
  last_mile_fbs      DECIMAL(10,2) NULL,
  direct_flow_fbo    DECIMAL(10,2) NULL,
  direct_flow_fbs    DECIMAL(10,2) NULL,
  return_flow_fbo    DECIMAL(10,2) NULL,
  return_flow_fbs    DECIMAL(10,2) NULL,
  first_mile_fbs     DECIMAL(10,2) NULL,
  price_index        VARCHAR(16) NULL,
  competitor_price   DECIMAL(12,2) NULL,
  stock_fbo          INT NULL,
  stock_fbs          INT NULL,
  stock_rfbs         INT NULL,
  stock_total        INT NULL,
  stock_at           DATETIME NULL,
  updated_at         DATETIME NOT NULL,
  PRIMARY KEY (store_id, sku),
  KEY idx_oz_products_offer (store_id, offer_id),
  CONSTRAINT oz_fk_products_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'oz_returns' => "CREATE TABLE IF NOT EXISTS oz_returns (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  store_id       INT UNSIGNED NOT NULL,
  return_id      VARCHAR(64) NOT NULL,
  posting_number VARCHAR(64) NULL,
  order_number   VARCHAR(64) NULL,
  sku            BIGINT NULL,
  offer_id       VARCHAR(120) NULL,
  name           VARCHAR(255) NULL,
  quantity       INT NOT NULL DEFAULT 1,
  price          DECIMAL(12,2) NULL,
  status         VARCHAR(32) NULL,
  return_type    VARCHAR(32) NULL,
  scheme         VARCHAR(16) NULL,
  created_at     DATETIME NULL,
  status_at      DATETIME NULL,
  updated_at     DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_oz_returns_id (store_id, return_id),
  KEY idx_oz_returns_created (store_id, created_at),
  CONSTRAINT oz_fk_returns_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'oz_accrual_types' => "CREATE TABLE IF NOT EXISTS oz_accrual_types (
  store_id    INT UNSIGNED NOT NULL,
  type_id     INT NOT NULL,
  name        VARCHAR(160) NOT NULL,
  description VARCHAR(500) NULL,
  updated_at  DATETIME NOT NULL,
  PRIMARY KEY (store_id, type_id),
  CONSTRAINT oz_fk_fat_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'oz_accruals' => "CREATE TABLE IF NOT EXISTS oz_accruals (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  store_id       INT UNSIGNED NOT NULL,
  accrual_id     BIGINT NOT NULL DEFAULT 0,
  day            DATE NOT NULL,
  kind           VARCHAR(16) NOT NULL DEFAULT 'fee',
  posting_number VARCHAR(64) NULL,
  sku            BIGINT NULL,
  type_id        INT NULL,
  type_name      VARCHAR(160) NULL,
  amount         DECIMAL(14,2) NOT NULL DEFAULT 0,
  currency       VARCHAR(8) NULL,
  sale_amount    DECIMAL(14,2) NOT NULL DEFAULT 0,
  sale_price     DECIMAL(14,2) NOT NULL DEFAULT 0,
  seller_price   DECIMAL(14,2) NOT NULL DEFAULT 0,
  commission     DECIMAL(14,2) NOT NULL DEFAULT 0,
  sale_commission DECIMAL(14,2) NOT NULL DEFAULT 0,
  bonus          DECIMAL(14,2) NOT NULL DEFAULT 0,
  coinvestment   DECIMAL(14,2) NOT NULL DEFAULT 0,
  delivery       DECIMAL(14,2) NOT NULL DEFAULT 0,
  qty            INT NOT NULL DEFAULT 0,
  delivery_schema VARCHAR(16) NULL,
  source         VARCHAR(12) NOT NULL DEFAULT 'accrual',
  accr_key       CHAR(32) NOT NULL,
  created_at     DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_oz_accr (store_id, accr_key),
  KEY idx_oz_accr_day (store_id, day),
  KEY idx_oz_accr_sku (store_id, sku),
  KEY idx_oz_accr_type (store_id, type_id),
  KEY idx_oz_accr_posting (store_id, posting_number),
  CONSTRAINT oz_fk_accr_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'oz_realization' => "CREATE TABLE IF NOT EXISTS oz_realization (
  store_id         INT UNSIGNED NOT NULL,
  month            CHAR(7) NOT NULL,
  row_no       INT NOT NULL DEFAULT 0,
  posting_number   VARCHAR(64) NOT NULL DEFAULT '',
  sku              BIGINT NOT NULL DEFAULT 0,
  offer_id         VARCHAR(120) NULL,
  name             VARCHAR(255) NULL,
  barcode          VARCHAR(64) NULL,
  order_date       DATE NULL,
  seller_price     DECIMAL(12,2) NULL,
  commission_ratio DECIMAL(8,4) NULL,
  sales_qty        INT NOT NULL DEFAULT 0,
  sales_price      DECIMAL(14,2) NOT NULL DEFAULT 0,
  sales_total      DECIMAL(14,2) NOT NULL DEFAULT 0,
  sales_commission DECIMAL(14,2) NOT NULL DEFAULT 0,
  sales_bonus      DECIMAL(14,2) NOT NULL DEFAULT 0,
  sales_stars      DECIMAL(14,2) NOT NULL DEFAULT 0,
  sales_comp       DECIMAL(14,2) NOT NULL DEFAULT 0,
  delivery_qty     INT NOT NULL DEFAULT 0,
  delivery_total   DECIMAL(14,2) NOT NULL DEFAULT 0,
  delivery_comm    DECIMAL(14,2) NOT NULL DEFAULT 0,
  return_qty       INT NOT NULL DEFAULT 0,
  return_total     DECIMAL(14,2) NOT NULL DEFAULT 0,
  return_comm      DECIMAL(14,2) NOT NULL DEFAULT 0,
  return_bonus     DECIMAL(14,2) NOT NULL DEFAULT 0,
  raw              JSON NULL,
  updated_at       DATETIME NOT NULL,
  PRIMARY KEY (store_id, month, posting_number, sku, row_no),
  KEY idx_oz_real_month (store_id, month),
  KEY idx_oz_real_sku (store_id, sku),
  CONSTRAINT oz_fk_real_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'oz_transactions' => "CREATE TABLE IF NOT EXISTS oz_transactions (
  store_id            INT UNSIGNED NOT NULL,
  operation_id        BIGINT NOT NULL,
  operation_date      DATE NOT NULL,
  operation_type      VARCHAR(80) NULL,
  operation_type_name VARCHAR(160) NULL,
  type                VARCHAR(20) NULL,
  amount              DECIMAL(14,2) NOT NULL DEFAULT 0,
  accruals_for_sale   DECIMAL(14,2) NOT NULL DEFAULT 0,
  sale_commission     DECIMAL(14,2) NOT NULL DEFAULT 0,
  delivery_charge     DECIMAL(14,2) NOT NULL DEFAULT 0,
  return_delivery     DECIMAL(14,2) NOT NULL DEFAULT 0,
  posting_number      VARCHAR(64) NULL,
  scheme              VARCHAR(16) NULL,
  items               JSON NULL,
  services            JSON NULL,
  updated_at          DATETIME NOT NULL,
  PRIMARY KEY (store_id, operation_id),
  KEY idx_oz_ft_date (store_id, operation_date),
  CONSTRAINT oz_fk_ft_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'oz_ads' => "CREATE TABLE IF NOT EXISTS oz_ads (
  store_id      INT UNSIGNED NOT NULL,
  day           DATE NOT NULL,
  campaign_id   VARCHAR(32) NOT NULL DEFAULT '',
  campaign_name VARCHAR(255) NULL,
  sku           BIGINT NOT NULL DEFAULT 0,
  spend         DECIMAL(12,2) NOT NULL DEFAULT 0,
  views         INT NOT NULL DEFAULT 0,
  clicks        INT NOT NULL DEFAULT 0,
  orders        INT NOT NULL DEFAULT 0,
  revenue       DECIMAL(12,2) NOT NULL DEFAULT 0,
  updated_at    DATETIME NOT NULL,
  PRIMARY KEY (store_id, day, campaign_id, sku),
  KEY idx_oz_ads_day (store_id, day),
  KEY idx_oz_ads_sku (store_id, sku),
  CONSTRAINT oz_fk_ads_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'oz_reports' => "CREATE TABLE IF NOT EXISTS oz_reports (
  store_id    INT UNSIGNED NOT NULL,
  code        VARCHAR(120) NOT NULL,
  report_type VARCHAR(64) NOT NULL,
  period_from DATE NULL,
  period_to   DATE NULL,
  state       VARCHAR(20) NOT NULL DEFAULT 'new',
  file_url    VARCHAR(1000) NULL,
  rows_count  INT NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL,
  updated_at  DATETIME NOT NULL,
  PRIMARY KEY (store_id, code),
  KEY idx_oz_frep_type (store_id, report_type),
  CONSTRAINT oz_fk_frep_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    private const SIZES_DDL = "CREATE TABLE IF NOT EXISTS product_sizes (
        store_id   INT UNSIGNED NOT NULL,
        barcode    VARCHAR(64) NOT NULL,
        nm_id      BIGINT NOT NULL,
        ts_name    VARCHAR(60) NULL,
        cost_price DECIMAL(12,2) NULL,
        updated_at DATETIME NOT NULL,
        PRIMARY KEY (store_id, barcode),
        KEY idx_ps_nm (store_id, nm_id),
        CONSTRAINT fk_ps_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    private const STORE_CLIENTS_DDL = "CREATE TABLE IF NOT EXISTS store_clients (
        id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
        store_id     INT UNSIGNED NOT NULL,
        owner_id     INT UNSIGNED NOT NULL,
        user_id      INT UNSIGNED NOT NULL,
        token_hash   CHAR(64) NULL,
        created_at   DATETIME NOT NULL,
        confirmed_at DATETIME NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_store_client (store_id, user_id),
        KEY idx_sc_user (user_id, confirmed_at),
        KEY idx_sc_owner (owner_id),
        CONSTRAINT fk_sc_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE,
        CONSTRAINT fk_sc_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE,
        CONSTRAINT fk_sc_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    private const REQUESTS_DDL = "CREATE TABLE IF NOT EXISTS member_requests (
        id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
        owner_id   INT UNSIGNED NOT NULL,
        member_id  INT UNSIGNED NOT NULL,
        kind       VARCHAR(16) NOT NULL DEFAULT 'store',
        message    VARCHAR(500) NULL,
        created_at DATETIME NOT NULL,
        done_at    DATETIME NULL,
        PRIMARY KEY (id),
        KEY idx_req_owner (owner_id, done_at),
        CONSTRAINT fk_req_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE,
        CONSTRAINT fk_req_member FOREIGN KEY (member_id) REFERENCES users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    private const LOAD_DDL = "CREATE TABLE IF NOT EXISTS store_load (
        store_id INT UNSIGNED NOT NULL,
        day      DATE NOT NULL,
        runs     INT UNSIGNED NOT NULL DEFAULT 0,
        ms       INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (store_id, day)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    private const GRANTS_DDL = "CREATE TABLE IF NOT EXISTS account_grants (
        id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
        owner_id   INT UNSIGNED NOT NULL,
        agency_id  INT UNSIGNED NOT NULL,
        expires_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_grant (owner_id, agency_id),
        KEY idx_grant_agency (agency_id),
        CONSTRAINT fk_grant_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE,
        CONSTRAINT fk_grant_agency FOREIGN KEY (agency_id) REFERENCES users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    public static function ensure(): void
    {
        $cache = BASE_PATH . '/storage/cache/schema_version';
        if (is_file($cache) && (int) file_get_contents($cache) >= self::VERSION) {
            return;
        }
        $lock = fopen(BASE_PATH . '/storage/migrate.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            $version = (int) DB::setting('schema_version', '1');
            if ($version < 2) {
                self::v2();
            }
            if ($version < 3) {
                self::v3();
            }
            if ($version < 4) {
                self::v4();
            }
            if ($version < 5) {
                self::run(self::API_KEYS_DDL);
            }
            if ($version < 6) {
                self::v6();
            }
            if ($version < 13) {
                self::v13();
            }
            if ($version < 14) {
                // Пересчёт сумм в рубли по курсу ЦБ: настройка кабинета и кэш курсов
                self::addColumn('users', 'show_rub', 'TINYINT(1) NOT NULL DEFAULT 0');
                self::run(self::FX_DDL);
            }
            if ($version < 30) {
                // Товары Ozon: один цвет модели — отдельный товар (размеры внутри), а не вся модель целиком.
                // Себестоимость прежних групп переносится в новые; уценённые SKU остаются с основным товаром.
                if ($version >= 29) {
                    foreach (DB::all("SELECT id FROM stores WHERE marketplace = 'ozon'") as $st) {
                        \App\Services\OzonProducts::rebuildGroups((int) $st['id']);
                    }
                }
            }
            if ($version < 29) {
                // Товары Ozon как в WB: модель (карточка с размерами) → варианты (артикул) → SKU (в т. ч. уценённые).
                // Себестоимость: на модель (для всех размеров) и своя у варианта; в cost_price — итоговая для каждого SKU.
                self::addColumn('oz_products', 'model_id', 'BIGINT NULL');
                self::addColumn('oz_products', 'size_name', 'VARCHAR(80) NULL');
                self::addColumn('oz_products', 'color_name', 'VARCHAR(120) NULL');
                self::addColumn('oz_products', 'own_cost', 'DECIMAL(12,2) NULL');
                self::addColumn('oz_products', 'grp', 'VARCHAR(140) NULL');
                self::run('ALTER TABLE oz_products ADD KEY idx_oz_products_grp (store_id, grp)');
                self::run(self::OZ_GROUP_COSTS_DDL);
                foreach (DB::all("SELECT id FROM stores WHERE marketplace = 'ozon'") as $st) {
                    \App\Services\OzonProducts::seedGroupCosts((int) $st['id']);
                }
                // Перечитать карточки: модель, размер и цвет приходят из характеристик товара
                DB::exec("UPDATE stores SET cards_next_at = NULL WHERE marketplace = 'ozon'");
            }
            if ($version < 28) {
                // Начисления Ozon: строки, дописанные задним числом, раньше не догружались — один раз перечитываем
                // последние 14 дней (дальше синхронизация сама перечитывает 7 последних дней).
                $back = date('Y-m-d', strtotime('today') - 14 * 86400);
                foreach (DB::all("SELECT id, accr_state FROM stores WHERE marketplace = 'ozon' AND accr_state IS NOT NULL") as $st) {
                    $state = json_decode((string) $st['accr_state'], true);
                    if (is_array($state) && !empty($state['day']) && (string) $state['day'] > $back) {
                        $state['day'] = $back;
                        $state['last_id'] = '';
                        DB::exec('UPDATE stores SET accr_state = ?, accr_next_at = NULL WHERE id = ?',
                            [json_encode($state, JSON_UNESCAPED_UNICODE), (int) $st['id']]);
                    }
                }
            }
            if ($version < 27) {
                // Отчёт о реализации Ozon: месяц без строк раньше считался загруженным и больше не запрашивался
                // (так пропал ноябрь 2026) — перезапрашиваем отчёты за прошлые месяцы.
                DB::exec("UPDATE stores SET real_state = NULL, fin_next_at = NULL WHERE marketplace = 'ozon'");
            }
            if ($version < 26) {
                // Реклама Ozon: статистика по SKU — только за вчера и сегодня. Сбрасываем отложенный повтор
                // и убираем ошибку «date range must contain only today or yesterday» с карточки магазина.
                DB::exec("UPDATE stores SET ads_next_at = NULL WHERE marketplace = 'ozon'");
                DB::exec("UPDATE stores SET last_error = NULL, last_error_at = NULL WHERE marketplace = 'ozon' AND last_error LIKE '%today or yesterday%'");
            }
            if ($version < 25) {
                // Прочие расходы — по площадке: общие расходы без магазина не считаются дважды в финансах WB и Ozon
                self::addColumn('fin_expenses', 'marketplace', "VARCHAR(8) NOT NULL DEFAULT 'wb' AFTER store_id");
            }
            if ($version < 24) {
                // Ozon: площадка магазина, ключи и курсоры синхронизации Ozon, таблицы oz_*; название сервиса
                self::addColumn('stores', 'marketplace', "VARCHAR(8) NOT NULL DEFAULT 'wb' AFTER user_id");
                self::addColumn('stores', 'client_id', "VARCHAR(32) NOT NULL DEFAULT '' AFTER marketplace");
                self::addColumn('stores', 'roles', "TEXT NULL AFTER scopes");
                self::addColumn('stores', 'is_premium', "TINYINT(1) NOT NULL DEFAULT 0 AFTER roles");
                self::addColumn('stores', 'fin_currency', "VARCHAR(8) NULL AFTER currency");
                self::addColumn('stores', 'fbs_next_at', "DATETIME NULL");
                self::addColumn('stores', 'fbs_ok_at', "DATETIME NULL");
                self::addColumn('stores', 'fbs_high', "DATETIME NULL");
                self::addColumn('stores', 'fbs_state', "TEXT NULL");
                self::addColumn('stores', 'fbo_next_at', "DATETIME NULL");
                self::addColumn('stores', 'fbo_ok_at', "DATETIME NULL");
                self::addColumn('stores', 'fbo_high', "DATETIME NULL");
                self::addColumn('stores', 'fbo_state', "TEXT NULL");
                self::addColumn('stores', 'returns_next_at', "DATETIME NULL");
                self::addColumn('stores', 'returns_ok_at', "DATETIME NULL");
                self::addColumn('stores', 'returns_high', "DATETIME NULL");
                self::addColumn('stores', 'cards_ok_at', "DATETIME NULL");
                self::addColumn('stores', 'prices_next_at', "DATETIME NULL");
                self::addColumn('stores', 'prices_ok_at', "DATETIME NULL");
                self::addColumn('stores', 'stocks_next_at', "DATETIME NULL");
                self::addColumn('stores', 'stocks_ok_at', "DATETIME NULL");
                self::addColumn('stores', 'real_next_at', "DATETIME NULL");
                self::addColumn('stores', 'real_ok_at', "DATETIME NULL");
                self::addColumn('stores', 'real_state', "TEXT NULL");
                self::addColumn('stores', 'accr_next_at', "DATETIME NULL");
                self::addColumn('stores', 'accr_ok_at', "DATETIME NULL");
                self::addColumn('stores', 'accr_state', "TEXT NULL");
                self::addColumn('stores', 'perf_client_id', "VARCHAR(190) NULL");
                self::addColumn('stores', 'perf_secret_enc', "TEXT NULL");
                self::addColumn('stores', 'perf_token', "TEXT NULL");
                self::addColumn('stores', 'perf_token_exp', "DATETIME NULL");
                self::run('ALTER TABLE stores ADD KEY idx_stores_mp (user_id, marketplace)');
                foreach (self::OZON_DDL as $ddl) {
                    self::run($ddl);
                }
                DB::exec("INSERT IGNORE INTO settings (name, value) VALUES ('cfg.app.name', 'Аналитика маркетплейсов'), ('cfg.mail.from_name', 'Аналитика маркетплейсов')");
            }
            if ($version < 23) {
                // Себестоимость по размерам (баркодам): у разных размеров одного товара она бывает разной
                self::run(self::SIZES_DDL);
                self::run("INSERT IGNORE INTO product_sizes (store_id, barcode, nm_id, ts_name, updated_at)
                    SELECT store_id, barcode, MAX(nm_id), LEFT(MAX(ts_name), 60), NOW() FROM wb_report_rows
                    WHERE barcode IS NOT NULL AND barcode <> '' AND nm_id IS NOT NULL GROUP BY store_id, barcode");
                self::run("INSERT IGNORE INTO product_sizes (store_id, barcode, nm_id, ts_name, updated_at)
                    SELECT store_id, LEFT(barcode, 64), MAX(nm_id), LEFT(MAX(tech_size), 60), NOW() FROM orders
                    WHERE barcode IS NOT NULL AND barcode <> '' AND nm_id IS NOT NULL GROUP BY store_id, barcode");
            }
            if ($version < 22) {
                // Доступ клиента к отдельному магазину кабинета (агентства) по email: приглашение, подтверждение письмом
                self::addColumn('users', 'invited_by', 'INT UNSIGNED NULL AFTER owner_id');
                self::run(self::STORE_CLIENTS_DDL);
            }
            if ($version < 21) {
                // Клиенты агентства: уровень доступа (просмотр / ведёт себестоимость и расходы своих магазинов),
                // контакты владельца кабинета для его клиентов и запросы клиентов («подключить ещё магазин», продление)
                self::addColumn('users', 'member_role', "VARCHAR(16) NOT NULL DEFAULT 'viewer' AFTER store_access");
                self::addColumn('users', 'contacts', 'TEXT NULL AFTER note');
                self::run(self::REQUESTS_DDL);
            }
            if ($version < 20) {
                // История платежей в кабинете: способ оплаты (карта) и период, за который оплачено
                self::addColumn('payments', 'card', 'VARCHAR(80) NULL AFTER provider_id');
                self::addColumn('payments', 'period_from', 'DATETIME NULL AFTER paid_at');
                self::addColumn('payments', 'period_to', 'DATETIME NULL AFTER period_from');
            }
            if ($version < 19) {
                // Пополнения рекламного счёта (картой / по счёту / с баланса) — реклама считается по деньгам, а не по затратам кабинета
                self::run(self::AD_PAYMENTS_DDL);
                // Перечитать историю рекламы, чтобы загрузить пополнения
                DB::exec('UPDATE stores SET ads_state = NULL, ads_next_at = NULL');
            }
            if ($version < 18) {
                // Супер-админ (владелец сервиса, ID 000001): всё бесплатно и без ограничений
                self::addColumn('users', 'is_super', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER role');
                DB::exec("UPDATE users SET is_super = 1 WHERE id = 1 AND role = 'admin'");
                // Нагрузка магазинов на сервер: время синхронизации и число запросов к WB по дням
                self::run(self::LOAD_DDL);
                // Временный доступ агентства к кабинету клиента (как WB Partners)
                self::run(self::GRANTS_DDL);
                // Платёж за передачу аккаунта: id сотрудника, которому передаётся кабинет
                self::addColumn('payments', 'ref_id', 'INT UNSIGNED NULL AFTER extra_stores');
            }
            if ($version < 17) {
                // Уведомления в мессенджер MAX (Telegram в России работает со сбоями)
                self::addColumn('users', 'max_user_id', 'BIGINT NULL AFTER tg_link_code');
                self::addColumn('users', 'max_link_code', 'VARCHAR(32) NULL AFTER max_user_id');
            }
            if ($version < 16) {
                // Тариф для менеджеров: клиенту-сотруднику — доступ только к своим магазинам; уведомления Telegram по выбранным магазинам
                self::addColumn('users', 'store_access', 'TEXT NULL AFTER owner_id');
                self::addColumn('users', 'tg_stores', 'TEXT NULL AFTER tg_events');
                self::run('ALTER TABLE stores ADD KEY idx_stores_seller_sid (seller_sid)');
                // Тариф «Агентство» — магазинов без ограничений
                self::run('ALTER TABLE users MODIFY extra_stores SMALLINT UNSIGNED NOT NULL DEFAULT 0');
                self::run('ALTER TABLE payments MODIFY extra_stores SMALLINT UNSIGNED NOT NULL DEFAULT 0');
                // Уже подключённые магазины сверх включённых в тариф остаются работать до конца оплаченного срока (как доп. магазины)
                foreach (\App\Services\Plans::all() as $code => $p) {
                    if (empty($p['store_price'])) {
                        continue;
                    }
                    $max = \App\Services\Plans::maxExtra($p + ['code' => $code]);
                    DB::exec("UPDATE users u SET u.extra_stores = LEAST(?, GREATEST(u.extra_stores,
                            (SELECT COUNT(*) FROM stores s WHERE s.user_id = u.id AND s.is_active = 1) - ?))
                        WHERE u.plan_code = ? AND u.owner_id IS NULL", [$max, (int) $p['stores'], $code]);
                }
            }
            if ($version < 15) {
                // Дополнительные магазины к тарифу (покупаются отдельно до конца подписки)
                self::addColumn('users', 'extra_stores', 'TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER plan_expires_at');
                self::addColumn('payments', 'kind', "VARCHAR(16) NOT NULL DEFAULT 'plan' AFTER plan_code");
                self::addColumn('payments', 'extra_stores', 'TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER months');
            }
            if ($version < 12 && DB::setting('cfg.app.support_telegram') === null) {
                // Telegram-канал с новостями и поддержкой
                DB::setSetting('cfg.app.support_telegram', 'wblinkoz');
            }
            if ($version < 11) {
                // Валюты источников WB различаются: Лента заказов — в валюте кабинета (как отчёты и кабинет),
                // Статистика (заказы, продажи) — в рублях. Храним обе цены и курс между ними для магазина.
                self::addColumn('orders', 'feed_price', 'DECIMAL(12,2) NULL AFTER seller_price');
                self::addColumn('orders', 'stats_price', 'DECIMAL(12,2) NULL AFTER feed_price');
                self::addColumn('stores', 'stats_rate', 'DECIMAL(10,4) NULL AFTER currency');
                DB::exec('UPDATE orders SET stats_price = seller_price WHERE finished_price IS NOT NULL AND stats_price IS NULL');
                // Перезагрузить Ленту за 30 дней, чтобы вернуть цены в валюте кабинета (уведомления не отправляются — статусы не меняются)
                DB::exec('UPDATE stores SET feed_state = NULL, feed_next_at = NULL');
            }
            if ($version < 10) {
                // Продажи и возвраты из Статистики WB (supplier/sales): выкуп и возврат — отдельные события со своей датой, как в кабинете
                self::addColumn('stores', 'sales_cursor', 'VARCHAR(40) NULL AFTER stats_ok_at');
                self::addColumn('stores', 'sales_next_at', 'DATETIME NULL AFTER sales_cursor');
                self::addColumn('stores', 'sales_ok_at', 'DATETIME NULL AFTER sales_next_at');
                self::run(self::SALES_DDL);
            }
            if ($version < 9) {
                // Признак «заказ есть в Ленте заказов WB»: кабинет WB не считает заказы, которые есть только в Статистике (неоплаченные)
                self::addColumn('orders', 'in_feed', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER is_b2b');
                DB::exec('UPDATE orders SET in_feed = 1 WHERE warehouse_region IS NOT NULL OR dest_city IS NOT NULL OR chrt_id IS NOT NULL');
            }
            if ($version < 8) {
                // Валюта кабинета продавца (RUB, KGS, KZT…) — WB отдаёт суммы в ней
                self::addColumn('stores', 'currency', 'VARCHAR(8) NULL AFTER seller_country');
                DB::exec('UPDATE stores s SET currency = (SELECT r.currency FROM wb_reports r WHERE r.store_id = s.id AND r.currency <> \'\' ORDER BY r.date_from DESC LIMIT 1) WHERE currency IS NULL');
            }
            if ($version < 7) {
                // Перезагрузить Статистику за историю тарифа: цены заказов берутся из priceWithDisc (как в кабинете WB)
                DB::exec('UPDATE stores SET stats_cursor = NULL, stats_next_at = NULL');
            }
            DB::setSetting('schema_version', (string) self::VERSION);
            @file_put_contents($cache, (string) self::VERSION);
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** v2: сотрудники, заметки о клиентах, себестоимость и настройки прибыли, напоминания о сроке. */
    private static function v2(): void
    {
        self::addColumn('users', 'owner_id', 'INT UNSIGNED NULL AFTER tg_events');
        self::addColumn('users', 'note', 'VARCHAR(500) NULL AFTER owner_id');
        self::addColumn('users', 'profit_settings', 'TEXT NULL AFTER note');
        self::addColumn('users', 'remind_sent_for', 'DATETIME NULL AFTER profit_settings');
        self::run('ALTER TABLE users ADD KEY idx_users_owner (owner_id)');
        self::run('ALTER TABLE users ADD CONSTRAINT fk_users_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE');
        self::addColumn('products', 'cost_price', 'DECIMAL(12,2) NULL AFTER photo');
        self::addColumn('products', 'commission_pct', 'DECIMAL(5,2) NULL AFTER cost_price');
        // Карточки для всех товаров, которые уже есть в заказах (чтобы им можно было указать себестоимость)
        DB::exec('INSERT IGNORE INTO products (store_id, nm_id, vendor_code, brand, subject, updated_at)
            SELECT store_id, nm_id, MAX(article), MAX(brand), MAX(subject), NOW() FROM orders WHERE nm_id IS NOT NULL GROUP BY store_id, nm_id');
    }

    /** v3: комиссии WB по категориям, тарифы складов, объём и остатки товаров. */
    private static function v3(): void
    {
        self::addColumn('products', 'subject_id', 'INT NULL AFTER subject');
        self::addColumn('products', 'volume_l', 'DECIMAL(10,3) NULL AFTER photo');
        self::addColumn('products', 'volume_src', 'VARCHAR(16) NULL AFTER volume_l');
        self::addColumn('products', 'dims', 'VARCHAR(40) NULL AFTER volume_src');
        self::addColumn('products', 'stock_wb', 'INT NULL AFTER dims');
        self::addColumn('products', 'stock_to_client', 'INT NULL AFTER stock_wb');
        self::addColumn('products', 'stock_from_client', 'INT NULL AFTER stock_to_client');
        self::addColumn('products', 'stock_at', 'DATETIME NULL AFTER stock_from_client');
        self::addColumn('stores', 'seller_country', "VARCHAR(8) NOT NULL DEFAULT '' AFTER seller_tin");
        self::addColumn('stores', 'remains_state', 'TEXT NULL AFTER cards_next_at');
        self::addColumn('stores', 'remains_next_at', 'DATETIME NULL AFTER remains_state');
        self::addColumn('stores', 'remains_ok_at', 'DATETIME NULL AFTER remains_next_at');
        self::addColumn('stores', 'tariffs_next_at', 'DATETIME NULL AFTER remains_ok_at');
        self::addColumn('stores', 'tariffs_ok_at', 'DATETIME NULL AFTER tariffs_next_at');
        self::run(self::COMMISSIONS_DDL);
        self::run(self::BOX_TARIFFS_DDL);
    }

    /** v4: финансы — отчёты реализации WB, платное хранение, реклама, прочие расходы, самовыкупы. */
    private static function v4(): void
    {
        self::addColumn('stores', 'fin_state', 'TEXT NULL AFTER tariffs_ok_at');
        self::addColumn('stores', 'fin_next_at', 'DATETIME NULL AFTER fin_state');
        self::addColumn('stores', 'fin_ok_at', 'DATETIME NULL AFTER fin_next_at');
        self::addColumn('stores', 'storage_state', 'TEXT NULL AFTER fin_ok_at');
        self::addColumn('stores', 'storage_next_at', 'DATETIME NULL AFTER storage_state');
        self::addColumn('stores', 'storage_ok_at', 'DATETIME NULL AFTER storage_next_at');
        self::addColumn('stores', 'ads_state', 'TEXT NULL AFTER storage_ok_at');
        self::addColumn('stores', 'ads_next_at', 'DATETIME NULL AFTER ads_state');
        self::addColumn('stores', 'ads_ok_at', 'DATETIME NULL AFTER ads_next_at');
        foreach (self::FINANCE_DDL as $sql) {
            self::run($sql);
        }
    }

    public const FINANCE_DDL = [
        'CREATE TABLE IF NOT EXISTS wb_reports (
            store_id      INT UNSIGNED NOT NULL,
            report_id     BIGINT NOT NULL,
            date_from     DATE NOT NULL,
            date_to       DATE NOT NULL,
            create_date   DATE NULL,
            report_type   TINYINT NOT NULL DEFAULT 1,
            currency      VARCHAR(8) NULL,
            retail_amount DECIMAL(14,2) NULL,
            for_pay       DECIMAL(14,2) NULL,
            delivery      DECIMAL(14,2) NULL,
            storage       DECIMAL(14,2) NULL,
            acceptance    DECIMAL(14,2) NULL,
            deduction     DECIMAL(14,2) NULL,
            penalty       DECIMAL(14,2) NULL,
            additional    DECIMAL(14,2) NULL,
            cashback      DECIMAL(14,2) NULL,
            bank_payment  DECIMAL(14,2) NULL,
            rows_loaded   INT NOT NULL DEFAULT 0,
            rrd_cursor    BIGINT NOT NULL DEFAULT 0,
            detail_done   TINYINT(1) NOT NULL DEFAULT 0,
            loaded_at     DATETIME NULL,
            updated_at    DATETIME NOT NULL,
            PRIMARY KEY (store_id, report_id),
            KEY idx_rep_period (store_id, date_from),
            CONSTRAINT fk_rep_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS wb_report_rows (
            store_id          INT UNSIGNED NOT NULL,
            rrd_id            BIGINT NOT NULL,
            report_id         BIGINT NOT NULL,
            date_from         DATE NOT NULL,
            date_to           DATE NOT NULL,
            gi_id             BIGINT NULL,
            subject           VARCHAR(160) NULL,
            nm_id             BIGINT NULL,
            brand             VARCHAR(160) NULL,
            vendor_code       VARCHAR(120) NULL,
            title             VARCHAR(255) NULL,
            ts_name           VARCHAR(60) NULL,
            barcode           VARCHAR(40) NULL,
            doc_type          VARCHAR(40) NULL,
            oper              VARCHAR(160) NULL,
            quantity          INT NOT NULL DEFAULT 0,
            retail_price      DECIMAL(12,2) NOT NULL DEFAULT 0,
            retail_amount     DECIMAL(12,2) NOT NULL DEFAULT 0,
            retail_price_disc DECIMAL(12,2) NOT NULL DEFAULT 0,
            sale_percent      DECIMAL(6,2) NULL,
            commission_pct    DECIMAL(8,4) NULL,
            spp               DECIMAL(6,2) NULL,
            for_pay           DECIMAL(12,2) NOT NULL DEFAULT 0,
            acquiring_fee     DECIMAL(12,2) NOT NULL DEFAULT 0,
            delivery_amount   INT NOT NULL DEFAULT 0,
            return_amount     INT NOT NULL DEFAULT 0,
            delivery_service  DECIMAL(12,2) NOT NULL DEFAULT 0,
            bonus_type        VARCHAR(255) NULL,
            penalty           DECIMAL(12,2) NOT NULL DEFAULT 0,
            additional        DECIMAL(12,2) NOT NULL DEFAULT 0,
            paid_storage      DECIMAL(12,2) NOT NULL DEFAULT 0,
            deduction         DECIMAL(12,2) NOT NULL DEFAULT 0,
            paid_acceptance   DECIMAL(12,2) NOT NULL DEFAULT 0,
            cashback_amount   DECIMAL(12,2) NOT NULL DEFAULT 0,
            cashback_discount DECIMAL(12,2) NOT NULL DEFAULT 0,
            cashback_comm     DECIMAL(12,2) NOT NULL DEFAULT 0,
            office_name       VARCHAR(160) NULL,
            pvz_name          VARCHAR(255) NULL,
            order_dt          DATETIME NULL,
            sale_dt           DATETIME NULL,
            shk_id            BIGINT NULL,
            srid              VARCHAR(80) NULL,
            delivery_method   VARCHAR(80) NULL,
            is_b2b            TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (store_id, rrd_id),
            KEY idx_rr_report (store_id, report_id),
            KEY idx_rr_period (store_id, date_from),
            KEY idx_rr_srid (store_id, srid),
            KEY idx_rr_nm (store_id, nm_id),
            CONSTRAINT fk_rr_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS wb_storage (
            store_id    INT UNSIGNED NOT NULL,
            day         DATE NOT NULL,
            nm_id       BIGINT NOT NULL,
            vendor_code VARCHAR(120) NULL,
            subject     VARCHAR(160) NULL,
            volume      DECIMAL(12,3) NULL,
            qty         INT NOT NULL DEFAULT 0,
            amount      DECIMAL(12,4) NOT NULL DEFAULT 0,
            PRIMARY KEY (store_id, day, nm_id),
            CONSTRAINT fk_stor_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS wb_ad_costs (
            store_id     INT UNSIGNED NOT NULL,
            uid          CHAR(32) NOT NULL,
            advert_id    BIGINT NOT NULL,
            camp_name    VARCHAR(255) NULL,
            advert_type  INT NULL,
            payment_type VARCHAR(40) NULL,
            upd_num      BIGINT NULL,
            upd_time     DATETIME NULL,
            day          DATE NOT NULL,
            amount       DECIMAL(12,2) NOT NULL DEFAULT 0,
            PRIMARY KEY (store_id, uid),
            KEY idx_ad_day (store_id, day),
            CONSTRAINT fk_ad_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS wb_ad_nms (
            store_id  INT UNSIGNED NOT NULL,
            advert_id BIGINT NOT NULL,
            nm_id     BIGINT NOT NULL,
            manual    TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (store_id, advert_id, nm_id),
            CONSTRAINT fk_adnm_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS fin_expenses (
            id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id     INT UNSIGNED NOT NULL,
            store_id    INT UNSIGNED NULL,
            day         DATE NOT NULL,
            category    VARCHAR(80) NOT NULL,
            nm_id       BIGINT NULL,
            amount      DECIMAL(12,2) NOT NULL,
            note        VARCHAR(255) NULL,
            created_at  DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY idx_exp_user (user_id, day),
            CONSTRAINT fk_exp_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS fin_selfbuys (
            user_id    INT UNSIGNED NOT NULL,
            srid       VARCHAR(80) NOT NULL,
            extra_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
            note       VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (user_id, srid),
            CONSTRAINT fk_sb_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ];

    public const FX_DDL = 'CREATE TABLE IF NOT EXISTS fx_rates (
        code  CHAR(3) NOT NULL,
        day   DATE NOT NULL,
        rate  DECIMAL(16,8) NOT NULL,
        PRIMARY KEY (code, day)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    /** v13: налог, НДС и фиксированные расходы в неделю — у каждого магазина (раньше налог был общим на аккаунт). */
    private static function v13(): void
    {
        self::addColumn('stores', 'tax_rate', 'DECIMAL(5,2) NULL AFTER stats_rate');
        self::addColumn('stores', 'vat_rate', 'DECIMAL(5,2) NULL AFTER tax_rate');
        self::addColumn('stores', 'weekly_expense', 'DECIMAL(12,2) NULL AFTER vat_rate');
        foreach (DB::all('SELECT id, profit_settings FROM users WHERE profit_settings IS NOT NULL') as $u) {
            $s = json_decode((string) $u['profit_settings'], true);
            if (is_array($s)) {
                DB::exec('UPDATE stores SET tax_rate = ?, vat_rate = ? WHERE user_id = ? AND tax_rate IS NULL',
                    [is_numeric($s['tax'] ?? null) ? (float) $s['tax'] : 6.0, is_numeric($s['vat'] ?? null) ? (float) $s['vat'] : 0.0, (int) $u['id']]);
            }
        }
        DB::exec('UPDATE stores SET tax_rate = 6 WHERE tax_rate IS NULL');
        DB::exec('UPDATE stores SET vat_rate = 0 WHERE vat_rate IS NULL');
    }

    /** v6: телефон клиента, индекс по дате статуса (выкупы за период), контакты поддержки и бот по умолчанию. */
    private static function v6(): void
    {
        self::addColumn('users', 'phone', 'VARCHAR(20) NULL AFTER name');
        self::run('ALTER TABLE orders ADD KEY idx_orders_store_status_at (store_id, status_at)');
        foreach (['cfg.app.support_phone' => '+79913004737', 'cfg.app.support_email' => 'admin@linkoz.ru', 'cfg.telegram.bot_username' => 'WBLinkoz_bot'] as $k => $v) {
            if (DB::setting($k) === null) {
                DB::setSetting($k, $v);
            }
        }
    }

    /** v5: ключи API (REST и MCP-сервер для подключения к Claude). В базе — только SHA-256 ключа. */
    public const API_KEYS_DDL = 'CREATE TABLE IF NOT EXISTS api_keys (
        id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id      INT UNSIGNED NOT NULL,
        name         VARCHAR(80) NOT NULL,
        token_hash   CHAR(64) NOT NULL,
        token_hint   VARCHAR(16) NOT NULL,
        requests     INT UNSIGNED NOT NULL DEFAULT 0,
        last_used_at DATETIME NULL,
        last_ip      VARCHAR(45) NULL,
        created_at   DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_api_token (token_hash),
        KEY idx_api_user (user_id),
        CONSTRAINT fk_api_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const SALES_DDL = 'CREATE TABLE IF NOT EXISTS wb_sales (
        store_id       INT UNSIGNED NOT NULL,
        sale_id        VARCHAR(40) NOT NULL,
        srid           VARCHAR(80) NULL,
        nm_id          BIGINT NULL,
        is_return      TINYINT(1) NOT NULL DEFAULT 0,
        sale_dt        DATETIME NOT NULL,
        last_change    DATETIME NULL,
        price_with_disc DECIMAL(12,2) NULL,
        finished_price DECIMAL(12,2) NULL,
        for_pay        DECIMAL(12,2) NULL,
        is_mp          TINYINT(1) NOT NULL DEFAULT 0,
        PRIMARY KEY (store_id, sale_id),
        KEY idx_sales_dt (store_id, sale_dt),
        KEY idx_sales_srid (store_id, srid),
        CONSTRAINT fk_sales_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const COMMISSIONS_DDL = 'CREATE TABLE IF NOT EXISTS wb_commissions (
        store_id     INT UNSIGNED NOT NULL,
        subject_id   INT NOT NULL,
        subject_name VARCHAR(160) NOT NULL,
        parent_name  VARCHAR(160) NULL,
        fbo          DECIMAL(5,2) NULL,
        fbs          DECIMAL(5,2) NULL,
        dbs          DECIMAL(5,2) NULL,
        edbs         DECIMAL(5,2) NULL,
        pickup       DECIMAL(5,2) NULL,
        booking      DECIMAL(5,2) NULL,
        updated_at   DATETIME NOT NULL,
        PRIMARY KEY (store_id, subject_id),
        KEY idx_comm_name (store_id, subject_name),
        CONSTRAINT fk_comm_store FOREIGN KEY (store_id) REFERENCES stores (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const BOX_TARIFFS_DDL = 'CREATE TABLE IF NOT EXISTS wb_box_tariffs (
        warehouse_name VARCHAR(160) NOT NULL,
        geo_name       VARCHAR(160) NULL,
        delivery_base  DECIMAL(10,2) NULL,
        delivery_liter DECIMAL(10,2) NULL,
        delivery_coef  DECIMAL(7,2) NULL,
        mp_base        DECIMAL(10,2) NULL,
        mp_liter       DECIMAL(10,2) NULL,
        mp_coef        DECIMAL(7,2) NULL,
        updated_at     DATETIME NOT NULL,
        PRIMARY KEY (warehouse_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    private const OZ_GROUP_COSTS_DDL = 'CREATE TABLE IF NOT EXISTS oz_group_costs (
        store_id    INT UNSIGNED NOT NULL,
        grp         VARCHAR(140) NOT NULL,
        cost_price  DECIMAL(12,2) NULL,
        updated_at  DATETIME NOT NULL,
        PRIMARY KEY (store_id, grp)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    private static function addColumn(string $table, string $column, string $definition): void
    {
        $exists = DB::value(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );
        if (!(int) $exists) {
            self::run("ALTER TABLE $table ADD COLUMN $column $definition");
        }
    }

    /** Выполняет DDL, игнорируя «уже существует» (повторный запуск, параллельные запросы). */
    private static function run(string $sql): void
    {
        try {
            DB::pdo()->exec($sql);
        } catch (\PDOException $e) {
            $code = (int) ($e->errorInfo[1] ?? 0);
            // 1060 — колонка уже есть, 1061 — индекс уже есть, 1826/121 — внешний ключ уже есть
            // (MariaDB сообщает о повторном внешнем ключе как 1005 с errno 121)
            if (!in_array($code, [1060, 1061, 1826, 121], true) && !($code === 1005 && str_contains($e->getMessage(), 'errno: 121'))) {
                throw $e;
            }
        }
    }
}
