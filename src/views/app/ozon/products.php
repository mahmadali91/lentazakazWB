<?php
use App\Core\View;
use App\Controllers\OzonProductsController;
use App\Services\OzonFinance;

$fmt = static fn($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
$signed = static fn(?float $v): string => $v === null ? '—' : ($v < 0 ? '−' : '+') . money(abs($v));
$minus = static fn(?float $v): string => $v === null ? '—' : ((float) $v != 0.0 ? '−' . money(abs((float) $v)) : '0');
$cats = OzonFinance::CATEGORIES;
// Размер: «р. 44»; если у артикула сразу несколько размеров (размерная сетка) — «размеры 42, 44, 46»
$sizeText = static fn(?string $s): ?string => $s ? (str_contains($s, ',') ? 'размеры ' : 'р. ') . $s : null;
// Строка размера: цвет у товара общий, поэтому здесь только размер (иначе — артикул)
$sizeLabel = static function (array $v) use ($sizeText): string {
    return $sizeText($v['size']) ?? ((string) $v['offer_id'] !== '' ? (string) $v['offer_id'] : 'SKU ' . $v['skus'][0]['sku']);
};
// Расшифровка: расчёт на 1 шт по тарифам и факт по начислениям за 30 дней
$breakdown = static function (?array $c, array $f) use ($cats, $minus, $signed): string {
    $q = (int) $f['qty'];
    $per = static fn($v) => $q > 0 ? money(abs((float) $v) / $q) : '—';
    $rows = [];
    $rows[] = ['Выручка (цена продавца)', $c ? money($c['price']) : '—', $f['has'] ? money($f['revenue']) : '—', $f['has'] && $q > 0 ? money($f['revenue'] / $q) : '—', 'b'];
    $rows[] = ['Комиссия Ozon' . ($c ? ' · ' . num_ru($c['fee_pct'], 1) . '%' : ''), $c ? $minus($c['commission']) : '—', $f['has'] ? $minus($f['commission']) : '—', $f['has'] ? '−' . $per($f['commission']) : '—', ''];
    $fc = $f['categories'];
    $est = ['acquiring' => $c['acquiring'] ?? null, 'logistics' => $c['logistics'] ?? null];
    foreach ($cats as $k => $label) {
        if ($k === 'commission' || (!isset($fc[$k]) && !isset($est[$k]))) {
            continue;
        }
        $fv = (float) ($fc[$k] ?? 0);
        $rows[] = [$label . ($k === 'logistics' ? ' (расчёт: магистраль + последняя миля)' : ''), isset($est[$k]) && $c ? $minus($est[$k]) : '—',
            $f['has'] ? $signed($fv) : '—', $f['has'] && $q > 0 ? $signed($fv / $q) : '—', ''];
    }
    if ($c && (float) $c['other'] > 0) {
        $rows[] = ['Прочие расходы (из настроек)', $minus($c['other']), '—', '—', ''];
    }
    $rows[] = ['Налог' . ($c ? ' · ' . num_ru($c['tax_pct'], 1) . '%' : ''), $c ? $minus($c['tax'] + $c['vat']) : '—', $f['has'] ? $minus($f['tax'] + $f['vat']) : '—', $f['has'] ? '−' . $per($f['tax'] + $f['vat']) : '—', ''];
    $rows[] = ['Себестоимость' . ($f['disposed_qty'] ? ' (в т. ч. утилизация ' . (int) $f['disposed_qty'] . ' шт)' : ''), $c && $c['cost'] !== null ? $minus($c['cost']) : 'не указана',
        $f['has'] ? $minus($f['cost']) : '—', $f['has'] ? '−' . $per($f['cost']) : '—', ''];
    $rows[] = ['Чистая прибыль', $c && $c['profit'] !== null ? $signed($c['profit']) : '—', $f['has'] ? $signed($f['profit']) : '—', $f['has'] && $f['per_unit'] !== null ? $signed($f['per_unit']) : '—', 'total'];
    $rows[] = ['Маржа', $c && $c['margin'] !== null ? num_ru($c['margin'], 1) . '%' : '—', $f['has'] && $f['margin'] !== null ? num_ru($f['margin'], 1) . '%' : '—', '', 'muted'];
    $h = '<table class="table ue-table"><thead><tr><th>Статья</th><th class="num">На 1 шт по тарифам</th><th class="num">Факт 30 дн, всего</th><th class="num">Факт на 1 продажу</th></tr></thead><tbody>';
    foreach ($rows as [$name, $a, $b, $d, $cls]) {
        $h .= '<tr class="' . $cls . '"><td>' . e($name) . '</td><td class="num">' . $a . '</td><td class="num">' . $b . '</td><td class="num">' . $d . '</td></tr>';
    }
    $h .= '</tbody></table>';
    $h .= '<div class="small muted" style="margin-top:6px">Факт: продано ' . $q . ' шт (продажи − возвраты) по начислениям Ozon. '
        . 'Он уже включает логистику невыкупов и возвратов, рекламу за заказ и утилизацию — поэтому может отличаться от расчёта по тарифам. '
        . 'Реклама и услуги без привязки к товару сюда не входят — они в разделе «Финансы».</div>';
    return $h;
};
?>
<div class="topbar">
  <h1>Товары и прибыль</h1>
  <a class="btn btn-ghost btn-sm" href="/app/prices"><?= icon('chart', 16) ?> Цены под маржу</a>
</div>

<?= View::partial('partials/currency_note', ['storeIds' => array_keys($stores), 'fxOn' => false]) ?>
<?php if (empty($plan['profit'])): ?>
  <div class="alert alert-warn">Себестоимость и прибыль доступны на тарифах с юнит-экономикой — <?= e(App\Services\Plans::namesWith('profit')) ?>. <a href="/app/billing">Выбрать тариф</a></div>
<?php elseif ($total && $withCost < $total): ?>
  <div class="alert alert-info">Себестоимость указана у <?= $withCost ?> из <?= $total ?> <?= plural($total, 'товара', 'товаров', 'товаров') ?>. Без неё прибыль не считается.</div>
<?php endif; ?>

<div class="products-grid">
  <div class="card orders">
    <form class="orders-head row" method="get" action="/app/products" style="gap:8px">
      <div class="search grow" style="position:relative;min-width:200px">
        <span style="position:absolute;left:11px;top:50%;transform:translateY(-50%);color:var(--muted)"><?= icon('search', 16) ?></span>
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Название, артикул, SKU" style="padding-left:36px">
      </div>
      <label class="check small" style="margin:0"><input type="checkbox" name="empty" value="1" <?= $onlyEmpty ? 'checked' : '' ?> onchange="this.form.submit()"> без себестоимости</label>
      <button class="btn btn-ghost btn-sm">Найти</button>
    </form>

    <?php if (!$groups): ?>
      <div class="empty"><div class="ico"><?= icon('box', 28) ?></div>
        <h3><?= $q !== '' || $onlyEmpty ? 'Ничего не найдено' : 'Товаров пока нет' ?></h3>
        <p><?= $q !== '' || $onlyEmpty ? 'Измените условия поиска.' : 'Товары появятся после первой синхронизации: подключите магазин Ozon с ролью «Товары» и «Цены».' ?></p></div>
    <?php else: ?>
      <form method="post" action="/app/ozon/products" data-keep-scroll>
        <?= csrf_field() ?>
        <input type="hidden" name="q" value="<?= e($q) ?>"><input type="hidden" name="empty" value="<?= $onlyEmpty ? '1' : '' ?>">
        <div class="table-wrap">
          <table class="table products-table oz-products">
            <thead><tr>
              <th>Товар</th>
              <th title="Остатки на складах Ozon (FBO) и своём складе (FBS)">Остаток</th>
              <th title="Заказы за последние 30 дней (без отменённых)">Заказы<br>30 дн</th>
              <th title="Цена продавца сейчас; ниже — средняя по заказам за 30 дней">Цена</th>
              <th title="Комиссия Ozon по тарифу для категории и основной схемы продажи">Комиссия</th>
              <th title="Логистика по тарифу Ozon: магистраль + последняя миля">Логистика</th>
              <th>Себестоимость, <?= currency_sign() ?></th>
              <th title="Цена − комиссия − эквайринг − логистика − налог − прочие − себестоимость">Прибыль/шт</th>
              <th title="Чистая прибыль по начислениям Ozon за последние 30 дней (выручка − все удержания − себестоимость − налог)">Факт 30 дн</th>
            </tr></thead>
            <tbody>
            <?php foreach ($groups as $gi => $g):
                $c = $g['calc'];
                $f = $g['fact'];
                $gkey = OzonProductsController::fieldKey($g['store_id'], $g['grp']);
                $single = $g['variants'][0];
                $rowId = 'g' . $gi;
            ?>
              <tr class="oz-group">
                <td style="min-width:240px">
                  <div class="row" style="gap:12px;flex-wrap:nowrap">
                    <?php if ($g['image']): ?><img src="<?= e($g['image']) ?>" alt="" loading="lazy" referrerpolicy="no-referrer" class="p-thumb">
                    <?php else: ?><div class="p-thumb"></div><?php endif; ?>
                    <div style="min-width:0">
                      <div style="font-weight:600;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($g['name']) ?>"><?= e($g['name']) ?></div>
                      <?php $gColor = $g['variants'][0]['color'] ?? null;
                        $gInfo = array_filter([$gColor, $g['multi'] ? count($g['variants']) . ' ' . plural(count($g['variants']), 'размер', 'размера', 'размеров') : $sizeText($single['size']), !$g['multi'] && $g['offer_id'] ? 'арт. ' . $g['offer_id'] : null]); ?>
                      <div class="small muted"><?= e(implode(' · ', $gInfo)) ?></div>
                      <div class="small muted">SKU <?= e(implode(', ', array_slice(array_merge(...array_map(static fn($v) => array_column($v['skus'], 'sku'), $g['variants'])), 0, 3))) ?><?= $g['skus'] > 3 ? ' и ещё ' . ($g['skus'] - 3) : '' ?><?= $g['discounted'] ? ' · уценённых ' . (int) $g['discounted'] : '' ?><?= $multi ? ' · ' . e($g['store_name']) : '' ?></div>
                    </div>
                  </div>
                </td>
                <td class="nowrap"><?php if ($g['stock_known']): ?><b><?= (int) $g['stock'] ?></b> шт<div class="small muted">FBO <?= (int) $g['stock_fbo'] ?> · FBS <?= (int) $g['stock_fbs'] ?></div><?php else: ?><span class="muted">—</span><?php endif; ?></td>
                <td><?= (int) $g['orders30'] ?></td>
                <td class="nowrap"><?= $c ? money($c['price']) : '—' ?><?php if ($g['avg_price'] !== null): ?><div class="small muted">ср. <?= money($g['avg_price']) ?></div><?php endif; ?></td>
                <td class="nowrap"><?= $c ? num_ru($c['fee_pct'], 1) . '%' : '—' ?><?php if ($c): ?><div class="small muted src-note"><?= strtoupper($g['scheme']) ?><?= $c['tariff'] ? ' · тариф Ozon' : ' · по умолч.' ?></div><?php endif; ?></td>
                <td class="nowrap"><?= $c ? money($c['logistics']) : '—' ?></td>
                <td>
                  <input type="text" inputmode="decimal" name="g[<?= e($gkey) ?>]" value="<?= e($fmt($g['group_cost'] ?? ($g['multi'] ? null : $single['cost']))) ?>" placeholder="—" style="width:86px;padding:7px 10px" <?= $canEdit ? '' : 'disabled' ?>>
                  <?php if ($g['multi']): ?><div><button type="button" class="link-btn size-toggle small" data-sizes="sz-<?= $rowId ?>" aria-expanded="<?= $g['own_count'] ? 'true' : 'false' ?>">размеры (<?= count($g['variants']) ?>)<?= $g['own_count'] ? ' · ' . $g['own_count'] . ' своих' : '' ?> ▾</button></div><?php endif; ?>
                </td>
                <td class="nowrap"><?php if ($c && $c['profit'] !== null): ?><b style="color:<?= $c['profit'] >= 0 ? 'var(--ok)' : 'var(--bad)' ?>"><?= $signed($c['profit']) ?></b><div class="small muted"><?= num_ru($c['margin'], 1) ?>%</div>
                  <?php else: ?><span class="muted small"><?= $c ? 'нет себест.' : 'нет цены' ?></span><?php endif; ?></td>
                <td class="nowrap"><?php if ($f['has']): ?><b style="color:<?= $f['profit'] >= 0 ? 'var(--ok)' : 'var(--bad)' ?>"><?= $signed($f['profit']) ?></b>
                    <div class="small muted"><?= (int) $f['qty'] ?> шт<?= $f['per_unit'] !== null ? ' · ' . $signed($f['per_unit']) . '/шт' : '' ?></div><?php else: ?><span class="muted small">нет продаж</span><?php endif; ?>
                  <div><button type="button" class="link-btn small ue-toggle" data-ue="ue-<?= $rowId ?>" aria-expanded="false">расходы ▾</button></div></td>
              </tr>
              <tr class="ue-row hidden" id="ue-<?= $rowId ?>"><td colspan="9"><div class="ue-wrap"><?= $breakdown($c, $f) ?></div></td></tr>
              <?php if ($g['multi']): foreach ($g['variants'] as $vi => $v):
                  $vc = $v['calc'];
                  $vf = $v['fact'];
                  $vid = $rowId . 'v' . $vi;
              ?>
                <tr class="size-row sz-<?= $rowId ?><?= $g['own_count'] ? '' : ' hidden' ?>">
                  <td><div class="size-cell"><span class="size-name"><?= e($sizeLabel($v)) ?></span>
                    <span class="muted small"><?= $v['offer_id'] ? 'арт. ' . e($v['offer_id']) . ' · ' : '' ?>SKU <?= e(implode(', ', array_column($v['skus'], 'sku'))) ?><?= $v['discounted'] ? ' (уценённых ' . (int) $v['discounted'] . ')' : '' ?></span></div></td>
                  <td class="nowrap small"><?= $v['stock_fbo'] !== null || $v['stock_fbs'] !== null ? (int) $v['stock_fbo'] + (int) $v['stock_fbs'] . ' шт' : '—' ?></td>
                  <td class="small"><?= (int) $v['orders30'] ?></td>
                  <td class="nowrap small"><?= $vc ? money($vc['price']) : '—' ?></td>
                  <td class="nowrap small"><?= $vc ? num_ru($vc['fee_pct'], 1) . '%' : '—' ?></td>
                  <td class="nowrap small"><?= $vc ? money($vc['logistics']) : '—' ?></td>
                  <td><input type="text" inputmode="decimal" name="v[<?= e(OzonProductsController::fieldKey($g['store_id'], $v['key'])) ?>]" value="<?= e($fmt($v['own_cost'])) ?>"
                    placeholder="<?= $g['group_cost'] !== null ? e($fmt($g['group_cost'])) : 'как у товара' ?>" style="width:86px;padding:7px 10px" <?= $canEdit ? '' : 'disabled' ?>></td>
                  <td class="nowrap small"><?= $vc && $vc['profit'] !== null ? '<b style="color:' . ($vc['profit'] >= 0 ? 'var(--ok)' : 'var(--bad)') . '">' . $signed($vc['profit']) . '</b>' : '<span class="muted">—</span>' ?></td>
                  <td class="nowrap small"><?= $vf['has'] ? $signed($vf['profit']) . '<div class="muted">' . (int) $vf['qty'] . ' шт</div>' : '<span class="muted">—</span>' ?>
                    <div><button type="button" class="link-btn small ue-toggle" data-ue="ue-<?= $vid ?>" aria-expanded="false">расходы ▾</button></div></td>
                </tr>
                <tr class="ue-row hidden" id="ue-<?= $vid ?>"><td colspan="9"><div class="ue-wrap"><b class="small"><?= e($sizeLabel($v)) ?></b><?= $breakdown($vc, $vf) ?></div></td></tr>
              <?php endforeach; endif; ?>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php if ($canEdit): ?>
          <div class="more" style="text-align:left"><button class="btn"><?= icon('check', 16) ?> Сохранить</button>
            <span class="small muted" style="margin-left:10px">Себестоимость товара действует на все его размеры. Своя у размера — в строке размера (пусто — как у товара). Уценённые SKU с тем же артикулом — вместе с товаром.</span></div>
        <?php endif; ?>
      </form>
    <?php endif; ?>
  </div>

  <div class="products-side">
    <div class="card io-card">
      <div class="card-title"><?= icon('download', 18) ?> Себестоимость через Excel</div>
      <ol class="io-steps">
        <li><span>Выгрузите товары в файл CSV — он открывается в Excel. Строка товара — для всех размеров, ниже — размеры.</span>
          <?php if (!empty($plan['export'])): ?><a class="btn btn-ghost btn-sm" href="/app/ozon/products/export"><?= icon('download', 16) ?> Выгрузить CSV</a>
          <?php else: ?><span class="small muted">Выгрузка — на тарифах <?= e(App\Services\Plans::namesWith('export')) ?>.</span><?php endif; ?></li>
        <?php if ($canEdit): ?>
          <li><span>Заполните колонку «Себестоимость» и загрузите файл обратно. Первая колонка — ключ из выгрузки, SKU или артикул продавца.</span>
            <form method="post" action="/app/ozon/products/import" enctype="multipart/form-data" class="io-upload">
              <?= csrf_field() ?>
              <label class="file-pick"><input type="file" name="file" accept=".csv,text/csv" required><span data-empty="Выбрать файл…">Выбрать файл…</span></label>
              <button class="btn btn-sm">Загрузить</button>
            </form></li>
        <?php endif; ?>
      </ol>
    </div>
    <div class="card">
      <div class="card-title"><?= icon('zap', 18) ?> Откуда берутся цифры</div>
      <div class="src-list small">
        <div><b>Товар и размеры</b> — как карточка WB: каждый цвет — отдельный товар, его размеры — внутри (себестоимость можно указать на товар и на размер). Уценённые SKU с тем же артикулом — вместе с основным товаром, их продажи и расходы считаются в нём.</div>
        <div><b>Расчёт на 1 шт</b> — по тарифам Ozon для товара (комиссия по категории и схеме, эквайринг, магистраль и последняя миля), налог — по ставке магазина.</div>
        <div><b>Факт 30 дн</b> — по начислениям Ozon за <?= e(date('d.m', strtotime($factFrom))) ?>–<?= e(date('d.m', strtotime($factTo))) ?>: выручка, комиссия, логистика с невыкупами и возвратами, реклама за заказ, эквайринг, утилизация, себестоимость и налог.</div>
        <div><b>Себестоимость, прочие расходы</b> — ваши значения.</div>
      </div>
    </div>
    <div class="card">
      <div class="card-title"><?= icon('chart', 18) ?> Параметры расчёта</div>
      <form method="post" action="/app/ozon/prices/settings">
        <?= csrf_field() ?><input type="hidden" name="back" value="/app/products">
        <div class="hint" style="margin-bottom:12px">Налог задаётся у каждого магазина — <?= \App\Core\Auth::isMember() ? 'в разделе <a href="/app/finance">«Финансы»</a>' : 'в разделе <a href="/app/stores">«Магазины»</a>' ?>.</div>
        <div class="field"><label>Прочие расходы на единицу, <?= currency_sign() ?></label><input type="text" inputmode="decimal" name="other" value="<?= e($fmt($settings['other'])) ?>" <?= $canSettings ? '' : 'disabled' ?>><div class="hint">Упаковка, фулфилмент и т. п.</div></div>
        <div class="field"><label>Целевая маржа для «цены под маржу», %</label><input type="text" inputmode="decimal" name="margin" value="<?= e($fmt($settings['margin'])) ?>" <?= $canSettings ? '' : 'disabled' ?>></div>
        <div class="field"><label>Комиссия, если тариф Ozon не загружен, %</label><input type="text" inputmode="decimal" name="commission" value="<?= e($fmt($settings['commission'])) ?>" <?= $canSettings ? '' : 'disabled' ?>></div>
        <div class="field"><label>Логистика, если тариф Ozon не загружен, <?= currency_sign() ?></label><input type="text" inputmode="decimal" name="logistics" value="<?= e($fmt($settings['logistics'])) ?>" <?= $canSettings ? '' : 'disabled' ?>></div>
        <?php foreach (['acquiring', 'tax', 'vat'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= e($fmt($settings[$k])) ?>"><?php endforeach; ?>
        <?php if ($canSettings): ?><button class="btn btn-sm">Сохранить параметры</button><?php endif; ?>
      </form>
      <p class="small muted" style="margin-top:14px">Расчёт — оценка по тарифам. Точные удержания — в колонке «Факт 30 дн» и в разделе «Финансы».</p>
    </div>
  </div>
</div>
<script>
  // «размеры» — себестоимость по размерам; «расходы» — расшифровка юнит-экономики
  document.querySelectorAll('.size-toggle').forEach(function (b) {
    b.addEventListener('click', function () {
      var open = b.getAttribute('aria-expanded') !== 'true';
      b.setAttribute('aria-expanded', open ? 'true' : 'false');
      document.querySelectorAll('.' + b.getAttribute('data-sizes')).forEach(function (r) { r.classList.toggle('hidden', !open); });
    });
  });
  document.querySelectorAll('.ue-toggle').forEach(function (b) {
    b.addEventListener('click', function () {
      var row = document.getElementById(b.getAttribute('data-ue')); if (!row) return;
      var open = row.classList.contains('hidden');
      row.classList.toggle('hidden', !open);
      b.setAttribute('aria-expanded', open ? 'true' : 'false');
      b.textContent = open ? 'скрыть ▴' : 'расходы ▾';
    });
  });
</script>
