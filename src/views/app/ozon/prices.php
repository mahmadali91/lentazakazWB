<?php
use App\Core\View;
use App\Core\Csrf;

$q = $q ?? '';
?>
<div class="topbar">
  <h1>Цены под маржу</h1>
  <span class="muted small">Анализ цены и маржинальности SKU по тарифам Ozon</span>
  <?php if (!empty($plan['export'])): ?><a class="btn btn-ghost btn-sm" href="/app/ozon/products/export"><?= icon('download', 16) ?> Excel</a><?php endif; ?>
</div>
<form class="toolbar" method="get" data-auto>
  <div class="seg">
    <a href="?<?= e(http_build_query(['scheme' => 'fbo', 'q' => $q, 'sort' => $sort])) ?>" class="<?= $mode === 'fbo' ? 'on' : '' ?>">FBO · склад Ozon</a>
    <a href="?<?= e(http_build_query(['scheme' => 'fbs', 'q' => $q, 'sort' => $sort])) ?>" class="<?= $mode === 'fbs' ? 'on' : '' ?>">FBS · свой склад</a>
  </div>
  <select name="sort" aria-label="Сортировка">
    <?php foreach (['margin' => 'по марже', 'below' => 'сначала ниже порога', 'revenue' => 'по цене', 'target_price' => 'по цене под маржу'] as $k => $v): ?>
      <option value="<?= $k ?>" <?= $sort === $k ? 'selected' : '' ?>><?= e($v) ?></option>
    <?php endforeach; ?>
  </select>
  <input type="hidden" name="scheme" value="<?= e($mode) ?>">
  <div class="search"><?= icon('search', 16) ?><input type="search" name="q" placeholder="Название, артикул, SKU" value="<?= e($q) ?>"></div>
  <button class="btn btn-sm">Показать</button>
</form>

<div class="kpis">
  <div class="card kpi"><div class="k-label">Товаров в расчёте</div><div class="k-value"><?= count($rows) ?></div>
    <div class="k-sub"><?= e($mode === 'fbo' ? 'FBO' : 'FBS') ?> · цель маржи <?= num_ru($target, 1) ?>%</div></div>
  <div class="card kpi"><div class="k-label">Ниже порога маржи</div><div class="k-value <?= $below > 0 ? 'neg' : 'pos' ?>"><?= $below ?></div>
    <div class="k-sub">маржа &lt; <?= num_ru($target, 1) ?>%</div></div>
  <div class="card kpi"><div class="k-label">Без себестоимости</div><div class="k-value"><?= $noCost ?></div>
    <div class="k-sub"><a href="/app/products?empty=1">указать →</a></div></div>
  <div class="card kpi"><div class="k-label">Средняя маржа</div>
    <div class="k-value"><?php $ms = array_filter(array_map(static fn($p) => $p['m']['margin'], $rows), 'is_numeric'); ?><?= $ms ? num_ru(array_sum($ms) / count($ms), 1) . '%' : '—' ?></div>
    <div class="k-sub">по товарам с себестоимостью</div></div>
</div>

<?php if ($canEdit): ?>
<div class="card">
  <div class="card-title">Параметры расчёта</div>
  <form method="post" action="/app/ozon/prices/settings" class="grid-form">
    <?= csrf_field() ?>
    <input type="hidden" name="back" value="/app/prices">
    <label>Целевая маржа, %<input type="text" inputmode="decimal" name="margin" value="<?= e((string) $target) ?>"></label>
    <label title="Комиссия, если тариф Ozon для товара ещё не загружен">Комиссия по умолчанию, %<input type="text" inputmode="decimal" name="commission" value="<?= e((string) $settings['commission']) ?>"></label>
    <label>Эквайринг, %<input type="text" inputmode="decimal" name="acquiring" value="<?= e((string) $settings['acquiring']) ?>"></label>
    <label>Логистика по умолчанию, ₽<input type="text" inputmode="decimal" name="logistics" value="<?= e((string) $settings['logistics']) ?>"></label>
    <label>Налог, %<input type="text" inputmode="decimal" name="tax" value="<?= e((string) $settings['tax']) ?>"></label>
    <label>НДС, %<input type="text" inputmode="decimal" name="vat" value="<?= e((string) $settings['vat']) ?>"></label>
    <label>Прочие расходы, ₽/шт<input type="text" inputmode="decimal" name="other" value="<?= e((string) $settings['other']) ?>"></label>
    <button class="btn">Сохранить</button>
  </form>
  <p class="small muted">Тарифы Ozon (комиссия, магистраль, последняя миля, эквайринг) загружаются по каждому SKU из API и важнее этих значений.
    Налог и НДС берутся из настроек магазина в разделе <a href="/app/stores">«Магазины»</a>.</p>
</div>
<?php endif; ?>

<div class="card" style="padding:0">
  <div class="table-wrap">
    <table class="table fin-table">
      <thead><tr>
        <th class="sticky">Товар</th><th class="num">Цена</th><th class="num">Себест.</th><th class="num">Комиссия</th>
        <th class="num">Эквайринг</th><th class="num">Логистика</th><th class="num">Налог</th><th class="num">Прибыль</th>
        <th class="num">Маржа</th><th class="num">Цена под маржу</th><th></th>
      </tr></thead>
      <tbody>
      <?php if (!$rows): ?><tr><td colspan="11" class="muted">Товаров нет — подключите магазин, они появятся после первой синхронизации.</td></tr><?php endif; ?>
      <?php foreach ($rows as $p): $c = $p['m']; ?>
        <tr class="<?= !empty($c['below_target']) ? 'row-warn' : '' ?>">
          <td class="sticky"><div class="sku-cell">
            <span class="p-thumb sm"><?= $p['image'] ? '<img src="' . e($p['image']) . '" alt="" loading="lazy">' : '' ?></span>
            <div style="min-width:0"><b><?= e($p['offer_id'] ?: (string) $p['sku']) ?></b>
              <div class="muted small"><?= (int) $p['sku'] ?> · <?= e(mb_substr((string) ($p['name'] ?? ''), 0, 55)) ?></div></div>
          </div></td>
          <td class="num"><?= $p['price'] !== null ? num_ru($p['price']) : '—' ?></td>
          <td class="num"><?= $p['cost_price'] !== null ? num_ru($p['cost_price']) : '<a href="/app/products?q=' . (int) $p['sku'] . '">указать</a>' ?></td>
          <td class="num"><?= num_ru($c['fee_pct'], 1) ?>% / <?= num_ru($c['commission']) ?></td>
          <td class="num"><?= num_ru($c['acquiring']) ?></td>
          <td class="num"><?= num_ru($c['logistics']) ?></td>
          <td class="num"><?= num_ru($c['tax'] + $c['vat']) ?></td>
          <td class="num b <?= (float) $c['profit'] < 0 ? 'neg' : '' ?>"><?= $c['profit'] !== null ? num_ru($c['profit']) : '—' ?></td>
          <td class="num <?= (float) $c['margin'] < 0 ? 'neg' : '' ?>"><?= $c['margin'] !== null ? num_ru($c['margin'], 1) . '%' : '—' ?></td>
          <td class="num"><?= $c['target_price'] !== null ? num_ru($c['target_price']) : '—' ?></td>
          <td><?= !empty($c['below_target']) ? '<span class="badge badge-cancel">ниже порога</span>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<p class="muted small">Прибыль на единицу = цена − комиссия − эквайринг − логистика − налог − прочие − себестоимость.
  «Цена под маржу» — цена, при которой маржа равна цели <?= num_ru($target, 1) ?>%. Для FBO учитывается магистраль и последняя миля, для FBS — обработка отправления.</p>
