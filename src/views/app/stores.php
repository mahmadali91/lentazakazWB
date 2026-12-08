<?php
use App\Services\StoreService;

$canAdd = count($stores) < (int) $plan['stores'];
?>
<div class="topbar">
  <h1>Магазины</h1>
  <span class="muted small">Подключено <?= count($stores) ?><?= (int) $plan['stores'] >= 1000 ? ', без ограничений' : ' из ' . (int) $plan['stores'] ?></span>
</div>

<div class="stack page-narrow">
  <?php foreach ($stores as $s):
      $isOz = ($s['marketplace'] ?? 'wb') === 'ozon';
      $scopes = $isOz ? App\Services\OzonStores::scopes($s) : (json_decode((string) $s['scopes'], true) ?: []);
      $scopeLabels = $isOz ? App\Services\OzonStores::SCOPE_LABELS : StoreService::SCOPE_LABELS;
      $paused = !in_array((int) $s['id'], $activeIds, true);
  ?>
    <div class="card store" id="store-<?= (int) $s['id'] ?>">
      <div class="store-head">
        <div class="logo-mark" style="width:40px;height:40px"><?= icon('store', 20) ?></div>
        <div class="grow" style="min-width:0">
          <div class="store-name"><span class="mp-badge mp-<?= $isOz ? 'ozon' : 'wb' ?>"><?= $isOz ? 'Ozon' : 'WB' ?></span> <?= e($s['name']) ?></div>
          <div class="muted small"><?= e($s['seller_name']) ?><?= $s['seller_tin'] ? ' · ИНН ' . e($s['seller_tin']) : '' ?><?= $isOz ? ' · Client-Id ' . e($s['client_id']) . ' · ключ ' : ' · токен ' ?><?= e($s['token_hint']) ?></div>
        </div>
        <?php if (!(int) $s['is_active']): ?>
          <span class="badge">Приостановлен</span>
        <?php elseif ($paused): ?>
          <span class="badge badge-return">Сверх лимита тарифа</span>
        <?php elseif ($s['last_error']): ?>
          <span class="badge badge-cancel">Ошибка</span>
        <?php elseif (!(int) $s['initial_done']): ?>
          <span class="badge badge-created">Загрузка…</span>
        <?php else: ?>
          <span class="badge badge-buyout">Работает</span>
        <?php endif; ?>
      </div>

      <?php if ($s['last_error']): ?>
        <div class="alert alert-error" style="margin:0"><?= e($s['last_error']) ?> <span class="small">(<?= date_ru($s['last_error_at']) ?>)</span></div>
      <?php endif; ?>
      <?php if ($s['token_expires_at'] && strtotime($s['token_expires_at']) < time() + 14 * 86400): ?>
        <div class="alert alert-warn" style="margin:0"><?= $isOz ? 'Api-Key Ozon' : 'Токен WB' ?> истекает <?= date_ru($s['token_expires_at'], false) ?>. Создайте новый и обновите его ниже.</div>
      <?php endif; ?>

      <div class="scopes">
        <?php foreach ($scopeLabels as $k => $label): $on = !empty($scopes[$k]); $unknown = !array_key_exists($k, $scopes); ?>
          <div class="scope <?= $on ? 'on' : 'off' ?>" <?= $unknown ? 'title="Проверим при первой загрузке финансов"' : '' ?>><span class="dot"><?= $on ? '✓' : ($unknown ? '?' : '–') ?></span><span><?= e($label) ?></span></div>
        <?php endforeach; ?>
      </div>

      <?php if (!$isOz): ?>
      <div class="row small muted">
        <span>Заказов в базе: <b><?= number_format($counts[$s['id']] ?? 0, 0, ',', ' ') ?></b></span>
        <?php if ($s['feed_ok_at']): ?><span>Лента: <?= date_ru($s['feed_ok_at']) ?></span><?php endif; ?>
        <?php if ($s['mp_ok_at']): ?><span>Сборочные задания: <?= date_ru($s['mp_ok_at']) ?></span><?php endif; ?>
        <?php if ($s['stats_ok_at']): ?><span>Статистика: <?= date_ru($s['stats_ok_at']) ?></span><?php endif; ?>
      </div>
      <?php endif; ?>

      <div class="row small muted" style="margin-top:6px">Налог <?= e(num_ru((float) $s['tax_rate'], 1)) ?>%<?= (float) $s['vat_rate'] > 0 ? ' + НДС ' . e(num_ru((float) $s['vat_rate'], 0)) . '%' : '' ?><?= (float) $s['weekly_expense'] > 0 ? ' · фиксированные расходы ' . e(money((float) $s['weekly_expense'])) . ' в неделю' : ' · фиксированные расходы не указаны' ?></div>
      <?php if ($isOz): $adsOn = !empty($s['perf_client_id']) && !empty($s['perf_secret_enc']); ?>
        <div class="store-clients" id="ads-<?= (int) $s['id'] ?>">
          <div class="store-clients-head"><?= icon('chart', 16) ?> <b>Реклама — Ozon Performance API</b>
            <span class="muted small">— отдельный ключ Ozon: расходы на продвижение по каждому SKU в «Финансах → Реклама»</span></div>
          <?php if ($adsOn): ?>
            <div class="client-row">
              <span class="grow"><span class="badge badge-buyout">подключён</span> <span class="small muted">client_id <?= e(mb_strimwidth((string) $s['perf_client_id'], 0, 34, '…')) ?>
                <?= $s['ads_ok_at'] ? ' · данные обновлялись ' . date_ru((string) $s['ads_ok_at']) : ' · первая загрузка — в течение часа' ?></span></span>
              <form method="post" action="/app/stores/<?= (int) $s['id'] ?>/ads/delete" data-confirm="Отключить Performance API и удалить данные рекламы этого магазина?"><?= csrf_field() ?><button class="link-btn" style="color:var(--bad)">отключить</button></form>
            </div>
          <?php else: ?>
            <form method="post" action="/app/stores/<?= (int) $s['id'] ?>/ads" class="row perf-form">
              <?= csrf_field() ?>
              <input type="text" name="perf_client_id" placeholder="Client ID: …@advertising.performance.ozon.ru" autocomplete="off" autocapitalize="none" spellcheck="false" data-lpignore="true" data-1p-ignore data-form-type="other" required aria-label="Client ID Performance API">
              <input type="text" name="perf_secret" class="secret-input" placeholder="Client Secret" autocomplete="off" autocapitalize="none" spellcheck="false" data-lpignore="true" data-1p-ignore data-form-type="other" required aria-label="Client Secret Performance API">
              <button class="btn btn-sm">Подключить</button>
            </form>
            <div class="hint small muted">Кабинет Ozon → Настройки → API-ключи → вкладка <b>Performance API</b> → «Создать аккаунт» (сервисный аккаунт) → скопируйте Client ID и Client Secret.
              Необязательно: без этого ключа реклама учитывается суммой из начислений Ozon, но без разбивки по SKU и кампаниям.</div>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <?php if ($canClients): $cl = $clients[(int) $s['id']] ?? []; ?>
        <div class="store-clients">
          <div class="store-clients-head"><?= icon('users', 16) ?> <b>Доступ клиенту</b>
            <span class="muted small">— клиент видит только этот магазин: ленту, товары и финансы, сам ведёт себестоимость, налог и расходы</span></div>
          <?php foreach ($cl as $c): ?>
            <div class="client-row">
              <span class="grow"><b><?= e($c['email']) ?></b> <span class="muted small">ID <?= e(client_code((int) $c['user_id'])) ?></span>
                <?php if (!$c['confirmed_at']): ?><span class="badge badge-created">ждёт подтверждения</span>
                <?php elseif (!$c['last_login_at']): ?><span class="badge badge-created">ещё не входил</span>
                <?php else: ?><span class="muted small">вход <?= date_ru($c['last_login_at']) ?></span><?php endif; ?></span>
              <?php if (!$c['confirmed_at']): ?>
                <form method="post" action="/app/stores/<?= (int) $s['id'] ?>/clients"><?= csrf_field() ?><input type="hidden" name="email" value="<?= e($c['email']) ?>"><button class="link-btn">отправить ещё раз</button></form>
              <?php endif; ?>
              <form method="post" action="/app/stores/<?= (int) $s['id'] ?>/clients/<?= (int) $c['user_id'] ?>/delete" data-confirm="Закрыть доступ <?= e($c['email']) ?> к магазину «<?= e($s['name']) ?>»?"><?= csrf_field() ?><button class="link-btn" style="color:var(--bad)">закрыть доступ</button></form>
            </div>
          <?php endforeach; ?>
          <form method="post" action="/app/stores/<?= (int) $s['id'] ?>/clients" class="row client-add">
            <?= csrf_field() ?>
            <input type="email" name="email" required placeholder="email клиента" autocapitalize="none" aria-label="Email клиента">
            <button class="btn btn-sm"><?= icon('plus', 14) ?> Открыть доступ</button>
          </form>
          <div class="hint small muted">Если аккаунта с этим email нет — он создастся, и клиенту придёт письмо с логином и паролем. Если аккаунт уже есть — придёт ссылка для подтверждения, а в его аккаунте появится кнопка «Принять». Сам клиент магазины не подключает и тариф не оплачивает — связывается с вами по контактам из ваших «Настроек».</div>
        </div>
      <?php endif; ?>
      <details class="inline">
        <summary>Управление магазином</summary>
        <div class="stack">
          <form method="post" action="/app/stores/<?= (int) $s['id'] ?>/rename" class="row">
            <?= csrf_field() ?>
            <input type="text" name="name" value="<?= e($s['name']) ?>" style="max-width:320px" aria-label="Название">
            <button class="btn btn-ghost btn-sm">Переименовать</button>
          </form>
          <form method="post" action="/app/stores/<?= (int) $s['id'] ?>/finance">
            <?= csrf_field() ?>
            <label style="font-weight:600">Налог и фиксированные расходы</label>
            <div class="row store-fin">
            <div class="field"><label>Налог, %</label><input type="text" inputmode="decimal" name="tax_rate" value="<?= e(rtrim(rtrim(number_format((float) $s['tax_rate'], 2, '.', ''), '0'), '.')) ?>" placeholder="6"><div class="hint">УСН «доходы» — 6%, без налога — 0</div></div>
            <div class="field"><label>НДС, %</label><input type="text" inputmode="decimal" name="vat_rate" value="<?= e(rtrim(rtrim(number_format((float) $s['vat_rate'], 2, '.', ''), '0'), '.')) ?>" placeholder="0"><div class="hint">0 — без НДС</div></div>
            <div class="field grow"><label>Фиксированные расходы в неделю, <?= e(currency_sign(($s ?? [])['currency'] ?? null ?: 'RUB')) ?></label><input type="text" inputmode="decimal" name="weekly_expense" value="<?= $s['weekly_expense'] !== null ? e(rtrim(rtrim(number_format((float) $s['weekly_expense'], 2, '.', ''), '0'), '.')) : '' ?>" placeholder="Например: 15 000"><div class="hint">Зарплата, аренда, фулфилмент, сервисы — вычитается из прибыли за каждую неделю в «Финансах»</div></div>
          </div>
            <button class="btn btn-sm">Сохранить</button>
          </form>
          <form method="post" action="/app/stores/<?= (int) $s['id'] ?>/token">
            <?= csrf_field() ?>
            <?php if ($isOz): ?>
              <label>Новый ключ Seller API Ozon</label>
              <div class="row" style="gap:8px;align-items:flex-start">
                <input type="text" name="client_id" value="<?= e($s['client_id']) ?>" inputmode="numeric" placeholder="Client-Id" style="max-width:160px" required autocomplete="off" autocapitalize="none" spellcheck="false" data-lpignore="true" data-1p-ignore data-form-type="other">
                <input type="text" name="api_key" class="grow secret-input" placeholder="Api-Key — если старый истёк или вы добавили роли" required autocomplete="off" autocapitalize="none" spellcheck="false" data-lpignore="true" data-1p-ignore data-form-type="other">
              </div>
              <button class="btn btn-sm" style="margin-top:8px">Проверить и сохранить ключ</button>
            <?php else: ?>
              <label>Новый токен WB</label>
              <textarea name="token" required placeholder="Вставьте новый токен, если старый истёк или вы добавили категории"></textarea>
              <button class="btn btn-sm" style="margin-top:8px">Проверить и сохранить токен</button>
            <?php endif; ?>
          </form>
          <div class="row">
            <form method="post" action="/app/stores/<?= (int) $s['id'] ?>/toggle"><?= csrf_field() ?><button class="btn btn-ghost btn-sm"><?= (int) $s['is_active'] ? 'Приостановить' : 'Возобновить' ?></button></form>
            <form method="post" action="/app/stores/<?= (int) $s['id'] ?>/resync" data-confirm="<?= $isOz ? 'Перезагрузить отправления, возвраты и товары из Ozon заново?' : 'Перезагрузить все заказы магазина из WB заново?' ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-sm"><?= icon('refresh', 14) ?> Перезагрузить заказы</button></form>
            <form method="post" action="/app/stores/<?= (int) $s['id'] ?>/delete" data-confirm="Удалить магазин, его токен и все заказы? Это необратимо."><?= csrf_field() ?><button class="btn btn-danger btn-sm">Удалить</button></form>
          </div>
        </div>
      </details>
    </div>
  <?php endforeach; ?>

  <div class="card" id="add">
    <?php $ozonOn = StoreService::ozonAllowed($user); $mpSel = old('marketplace') === 'ozon' && $ozonOn ? 'ozon' : 'wb'; ?>
    <div class="card-title"><?= icon('plus', 18) ?> Подключить магазин</div>
    <?php if (!$canAdd): ?>
      <?php $canBuy = !empty($plan['store_price']) && $plan['expires_at'] && $plan['extra_stores'] < App\Services\Plans::maxExtra($plan); ?>
      <p class="muted">На тарифе «<?= e($plan['name']) ?>» подключено максимум магазинов: <?= (int) $plan['stores'] ?>.
        <?= $canBuy ? 'Дополнительный магазин — ' . rub($plan['store_price']) . ' в месяц, оплата только за оставшийся срок подписки.' : '' ?></p>
      <a class="btn" href="/app/billing<?= $canBuy ? '#add-store' : '' ?>"><?= $canBuy ? 'Добавить магазин' : 'Увеличить лимит' ?></a>
    <?php else: ?>
      <?php if ($ozonOn): ?>
        <div class="seg mp-seg" style="margin-bottom:16px">
          <button type="button" data-mp="wb" class="<?= $mpSel === 'wb' ? 'on' : '' ?>">Wildberries</button>
          <button type="button" data-mp="ozon" class="<?= $mpSel === 'ozon' ? 'on' : '' ?>">Ozon<?= App\Core\DB::setting('ozon_public') === '1' ? '' : ' · бета' ?></button>
        </div>
      <?php endif; ?>
      <div class="mp-pane" data-pane="wb"<?= $mpSel === 'wb' ? '' : ' hidden' ?>>
      <div class="guide" style="margin-bottom:18px">
        <ol>
          <li>Откройте <a href="https://seller.wildberries.ru/supplier-settings/access-to-api" target="_blank" rel="noopener">кабинет продавца → Настройки → Доступ к API</a> и нажмите <span class="kbd">Создать новый токен</span>.</li>
          <li>Тип токена — <b>«Персональный»</b> (у «Базового» WB разрешает запрос ленты только раз в 3 часа).</li>
          <li>Отметьте категории: <b>Аналитика</b>, <b>Статистика</b>, <b>Маркетплейс</b>, <b>Контент</b>, а для раздела «Финансы» — ещё <b>Финансы</b> и <b>Продвижение</b>. Обязательна хотя бы «Аналитика» или «Статистика».</li>
          <li>Включите <b>«Только на чтение»</b> — так сервис не сможет ничего изменить в вашем кабинете.</li>
          <li>Скопируйте токен и вставьте его ниже.</li>
        </ol>
      </div>
      <form method="post" action="/app/stores">
        <?= csrf_field() ?>
        <div class="field"><label for="sname">Название (необязательно)</label><input id="sname" type="text" name="name" value="<?= e(old('name')) ?>" placeholder="Например: Основной кабинет"></div>
        <div class="field"><label for="token">Токен API WB</label><textarea id="token" name="token" required placeholder="eyJhbGciOiJFUzI1NiIsImtpZCI6…"></textarea>
          <div class="hint"><?= icon('lock', 12) ?> Токен проверяется на всех сервисах WB и хранится в зашифрованном виде.</div></div>
        <div class="row store-fin">
            <div class="field"><label>Налог, %</label><input type="text" inputmode="decimal" name="tax_rate" value="<?= e(old('tax_rate') ?: '6') ?>" placeholder="6"><div class="hint">УСН «доходы» — 6%, без налога — 0</div></div>
            <div class="field"><label>НДС, %</label><input type="text" inputmode="decimal" name="vat_rate" value="<?= e(old('vat_rate') ?: '0') ?>" placeholder="0"><div class="hint">0 — без НДС</div></div>
            <div class="field grow"><label>Фиксированные расходы в неделю, ₽</label><input type="text" inputmode="decimal" name="weekly_expense" value="<?= e(old('weekly_expense')) ?>" placeholder="Например: 15 000"><div class="hint">Зарплата, аренда, фулфилмент, сервисы — вычитается из прибыли за каждую неделю в «Финансах»</div></div>
          </div>
        <button class="btn btn-lg">Проверить токен и подключить</button>
      </form>
      </div>
      <?php if ($ozonOn): ?>
      <div class="mp-pane" data-pane="ozon"<?= $mpSel === 'ozon' ? '' : ' hidden' ?>>
        <div class="guide" style="margin-bottom:18px">
          <ol>
            <li>Откройте <a href="https://seller.ozon.ru/app/settings/api-keys" target="_blank" rel="noopener">кабинет Ozon → Настройки → Seller API</a> и нажмите <span class="kbd">Сгенерировать ключ</span>.</li>
            <li>Роли: <b>«Заказы FBS/FBO»</b>, <b>«Товары»</b>, <b>«Цены и остатки»</b>, <b>«Финансы»</b> (или <b>Admin read only</b>). Для раздела «Финансы» роль «Финансы» обязательна.</li>
            <li>Скопируйте <b>Api-Key</b> (он показывается один раз) и <b>Client-Id</b> — число рядом со списком ключей.</li>
          </ol>
        </div>
        <form method="post" action="/app/stores">
          <?= csrf_field() ?><input type="hidden" name="marketplace" value="ozon">
          <div class="field"><label for="ozname">Название (необязательно)</label><input id="ozname" type="text" name="name" value="<?= e(old('name')) ?>" placeholder="Например: Ozon основной"></div>
          <div class="row" style="align-items:flex-start">
            <div class="field" style="width:180px"><label for="ozcid">Client-Id</label><input id="ozcid" type="text" name="client_id" inputmode="numeric" value="<?= e(old('client_id')) ?>" placeholder="123456" required autocomplete="off" autocapitalize="none" spellcheck="false" data-lpignore="true" data-1p-ignore data-form-type="other"></div>
            <div class="field grow" style="min-width:220px"><label for="ozkey">Api-Key</label><input id="ozkey" type="text" name="api_key" class="secret-input" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" required autocomplete="off" autocapitalize="none" spellcheck="false" data-lpignore="true" data-1p-ignore data-form-type="other"></div>
          </div>
          <div class="hint" style="margin:-6px 0 14px"><?= icon('lock', 12) ?> Ключ проверяется в Ozon (компания, роли, срок действия) и хранится в зашифрованном виде.</div>
          <details class="perf-add" style="margin-bottom:14px">
            <summary>Реклама — Ozon Performance API <span class="muted small">(необязательно, можно добавить позже)</span></summary>
            <p class="small muted" style="margin:8px 0">Отдельный ключ для расходов на продвижение по SKU: кабинет Ozon → Настройки → API-ключи → вкладка <b>Performance API</b> → «Создать аккаунт».</p>
            <div class="row" style="align-items:flex-start">
              <div class="field grow" style="min-width:220px"><label for="ozpcid">Client ID</label><input id="ozpcid" type="text" name="perf_client_id" placeholder="…@advertising.performance.ozon.ru" autocomplete="off" autocapitalize="none" spellcheck="false" data-lpignore="true" data-1p-ignore data-form-type="other"></div>
              <div class="field grow" style="min-width:200px"><label for="ozpsec">Client Secret</label><input id="ozpsec" type="text" name="perf_secret" class="secret-input" autocomplete="off" autocapitalize="none" spellcheck="false" data-lpignore="true" data-1p-ignore data-form-type="other"></div>
            </div>
          </details>
          <div class="row store-fin">
            <div class="field"><label>Налог, %</label><input type="text" inputmode="decimal" name="tax_rate" value="<?= e(old('tax_rate') ?: '6') ?>" placeholder="6"><div class="hint">УСН «доходы» — 6%, без налога — 0</div></div>
            <div class="field"><label>НДС, %</label><input type="text" inputmode="decimal" name="vat_rate" value="<?= e(old('vat_rate') ?: '0') ?>" placeholder="0"><div class="hint">0 — без НДС</div></div>
            <div class="field grow"><label>Фиксированные расходы в неделю, ₽</label><input type="text" inputmode="decimal" name="weekly_expense" value="<?= e(old('weekly_expense')) ?>" placeholder="Например: 15 000"><div class="hint">Вычитается из прибыли за каждую неделю в «Финансах»</div></div>
          </div>
          <button class="btn btn-lg">Проверить ключ и подключить</button>
        </form>
      </div>
      <script>
        document.querySelectorAll('.mp-seg [data-mp]').forEach(function (b) {
          b.addEventListener('click', function () {
            document.querySelectorAll('.mp-seg [data-mp]').forEach(function (x) { x.classList.toggle('on', x === b); });
            document.querySelectorAll('.mp-pane').forEach(function (p) { p.hidden = p.getAttribute('data-pane') !== b.getAttribute('data-mp'); });
          });
        });
      </script>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
