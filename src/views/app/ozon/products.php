<?php
use App\Core\View;
use App\Core\Csrf;

$fmt = static fn($v) => $v !== null ? num_ru((float) $v) : '—';
?>
<div class="topbar">
  <h1>Товары и цены</h1>
  <span class="muted small">Себестоимость, тарифы Ozon и маржа</span>
  <?php if (!empty($plan['export'])): ?>
    <a class="btn btn-ghost btn-sm" href="/app/ozon/products/export"><?= icon('download', 16) ?> CSV</a>
  <?php endif; ?>
  <a class="btn btn-ghost btn-sm" href="/app/prices"><?= icon('chart', 16) ?> Цены под маржу</a>
</div>

<form class="toolbar" method="get">
  <div class="search"><?= icon('search', 16) ?><input type="search" name="q" placeholder="Название, артикул, бренд, SKU" value="<?= e($q) ?>"></div>
  <label class="check"><input type="checkbox" name="empty" value="1" <?= $onlyEmpty ? 'checked' : '' ?> onchange="this.form.submit()"> только без себестоимости</label>
  <button class="btn btn-sm">Найти</button>
  <span class="muted small"><?= $total ?> <?= plural($total, 'товар', 'товара', 'товаров') ?><?= $onlyEmpty ? ' без себестоимости' : '' ?> · с себестоимостью <?= $withCost ?> из <?= $totalAll ?></span>
  <?php if ($canEdit): ?>
    <form method="post" action="/app/ozon/products/import" enctype="multipart/form-data" class="row" style="gap:6px;margin-left:auto">
      <?= csrf_field() ?><label class="file-pick"><input type="file" name="file" accept=".csv,text/csv" required><span data-empty="Выбрать файл…">Выбрать файл…</span></label>
      <button class="btn btn-sm btn-ghost">Загрузить CSV</button>
    </form>
  <?php endif; ?>
</form>
<?= View::partial('partials/currency_note', ['storeIds' => array_keys($stores), 'fxOn' => false]) ?>

<?php if (!$canEdit): ?>
  <div class="alert alert-info">Себестоимость и прибыль доступны на тарифах с юнит-экономикой — <?= e(App\Services\Plans::namesWith('profit')) ?>.
    <a href="/app/billing">Выбрать тариф</a></div>
<?php endif; ?>

<?php if ($products): ?>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table class="table fin-table">
      <thead><tr>
        <th class="sticky">Товар</th><th class="num">Цена</th><th class="num">Себест.</th><th class="num">Маржа FBO</th><th class="num">Маржа FBS</th>
        <th class="num">Остатки</th><th class="num">Продаж 30 дн</th><th>Индекс цен</th>
      </tr></thead>
      <tbody>
      <?php foreach ($products as $p): ?>
        <tr>
          <td class="sticky"><div class="sku-cell">
            <span class="p-thumb sm"><?= $p['image'] ? '<img src="' . e($p['image']) . '" alt="" loading="lazy">' : '' ?></span>
            <div style="min-width:0"><b><?= e($p['offer_id'] ?: (string) $p['sku']) ?></b>
              <div class="muted small"><?= (int) $p['sku'] ?> · <?= e(mb_substr((string) ($p['name'] ?? ''), 0, 60)) ?></div>
              <div class="muted small"><?= e($p['store_name']) ?><?= $p['brand'] ? ' · ' . e($p['brand']) : '' ?></div></div>
          </div></td>
          <td class="num"><?= $fmt($p['price']) ?></td>
          <td class="num" style="min-width:110px">
            <?php if ($canEdit): ?>
              <form method="post" action="/app/ozon/products" class="cost-form"><?= csrf_field() ?>
                <input type="hidden" name="q" value="<?= e($q) ?>"><input type="hidden" name="empty" value="<?= $onlyEmpty ? '1' : '' ?>">
                <input type="text" inputmode="decimal" name="cost[<?= (int) $p['store_id'] ?>_<?= (int) $p['sku'] ?>]" value="<?= $p['cost_price'] !== null ? e((string) (float) $p['cost_price']) : '' ?>" placeholder="—">
              </form>
            <?php else: ?><?= $fmt($p['cost_price']) ?><?php endif; ?>
          </td>
          <td class="num <?= (float) $p['margin_fbo'] < 0 ? 'neg' : '' ?>" data-m="fbo"><?= $p['margin_fbo'] !== null ? num_ru($p['margin_fbo'], 1) . '%' : '—' ?></td>
          <td class="num <?= (float) $p['margin_fbs'] < 0 ? 'neg' : '' ?>" data-m="fbs"><?= $p['margin_fbs'] !== null ? num_ru($p['margin_fbs'], 1) . '%' : '—' ?></td>
          <td class="num small">FBO <?= $fmt($p['stock_fbo']) ?><br>FBS <?= $fmt($p['stock_fbs']) ?></td>
          <td class="num"><?= (int) $p['sold30'] > 0 ? (int) $p['sold30'] : '—' ?><div class="muted small"><?= (float) $p['revenue30'] > 0 ? num_ru($p['revenue30']) : '' ?></div></td>
          <td class="small"><?php
            $colors = ['SUPER' => 'badge-accent', 'GREEN' => 'badge-buyout', 'YELLOW' => 'badge-warn', 'RED' => 'badge-cancel'];
            $ci = (string) ($p['price_index'] ?? '');
            echo $ci !== '' && $ci !== 'WITHOUT_INDEX' ? '<span class="badge ' . ($colors[$ci] ?? 'badge-scheme') . '">' . e($ci) . '</span>' : '<span class="muted">—</span>';
            if ($p['competitor_price'] !== null) {
                echo '<div class="muted small">конкурент ' . num_ru($p['competitor_price']) . '</div>';
            } ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php if ($canEdit): ?><p class="muted small">Себестоимость указывайте в валюте кабинета Ozon (сейчас <?= e(currency_sign()) ?>), как и цены Ozon. Сохраняется сразу после ввода (Enter или «Tab»). Маржа считается по тарифам Ozon из API; если тарифов ещё нет — по общим ставкам из настроек <a href="/app/prices">«Цены под маржу»</a>.</p><?php endif; ?>
<?php else: ?>
  <div class="card empty">
    <div class="ico"><?= icon('box', 30) ?></div>
    <h3><?= $q !== '' ? 'Ничего не найдено' : 'Товаров пока нет' ?></h3>
    <p><?= $q !== '' ? 'Измените запрос.' : 'Товары появятся после первой синхронизации: подключите магазин Ozon с ролью «Товары» и «Цены».' ?></p>
    <a class="btn" href="/app/stores">Магазины</a>
  </div>
<?php endif; ?>

<?php if ($canEdit && $products): ?>
  <p class="muted small">Себестоимость указывайте в валюте кабинета Ozon (сейчас <?= e(currency_sign()) ?>), как и цены Ozon.
    Значение сохраняется сразу после ввода (Enter или «Tab»); маржа считается по тарифам Ozon из API.</p>
<?php endif; ?>

<?php if ($total > $per): ?>
  <div class="row" style="justify-content:center;margin-top:14px;gap:10px">
    <?php if ($page > 1): ?><a class="btn btn-sm" href="?<?= e(http_build_query(['q' => $q, 'empty' => $onlyEmpty ? '1' : null, 'page' => $page - 1])) ?>">← Назад</a><?php endif; ?>
    <span class="muted small">Стр. <?= $page ?> из <?= (int) ceil($total / $per) ?></span>
    <?php if ($page * $per < $total): ?><a class="btn btn-sm" href="?<?= e(http_build_query(['q' => $q, 'empty' => $onlyEmpty ? '1' : null, 'page' => $page + 1])) ?>">Вперёд →</a><?php endif; ?>
  </div>
<?php endif; ?>
<script>
  // Себестоимость сохраняется без перезагрузки (Enter или уход из поля) — страница не прыгает наверх, маржа строки пересчитывается
  (function () {
    function fmt(v) { return v === null || v === undefined ? '—' : (Math.round(v * 10) / 10).toLocaleString('ru-RU') + '%'; }
    function save(form) {
      var input = form.querySelector('input[name^="cost["]');
      if (!input || input.value === input.dataset.saved) return;
      var row = form.closest('tr'), key = input.name.slice(5, -1);
      input.classList.remove('cost-ok', 'cost-err'); input.classList.add('cost-saving');
      fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
        .then(function (j) {
          var it = (j.items || {})[key];
          input.dataset.saved = input.value;
          input.classList.remove('cost-saving'); input.classList.add('cost-ok');
          setTimeout(function () { input.classList.remove('cost-ok'); }, 1500);
          if (it && row) {
            ['fbo', 'fbs'].forEach(function (k) {
              var td = row.querySelector('[data-m="' + k + '"]'); if (!td) return;
              td.textContent = fmt(it[k]); td.classList.toggle('neg', it[k] !== null && it[k] < 0);
            });
          }
        })
        .catch(function () { input.classList.remove('cost-saving'); input.classList.add('cost-err'); if (window.lzToast) window.lzToast('Не удалось сохранить себестоимость — проверьте связь и попробуйте ещё раз'); });
    }
    document.querySelectorAll('form.cost-form').forEach(function (form) {
      var input = form.querySelector('input[name^="cost["]');
      if (input) input.dataset.saved = input.value;
      form.addEventListener('submit', function (e) { e.preventDefault(); save(form); });
      if (input) input.addEventListener('change', function () { save(form); });
    });
  })();
</script>
