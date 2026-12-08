<?php
use App\Core\View;
use App\Services\OzonFinance;

$cls = static fn($v) => (float) $v < 0 ? 'neg' : '';
$sorts = ['profit' => 'прибыли', 'revenue' => 'выручке', 'margin' => 'марже', 'qty' => 'продажам', 'loss' => 'убыткам'];
$abc = $abcRevenue;
?>
<div class="topbar"><h1>Прибыль по товарам</h1><span class="muted small">По SKU за период</span></div>
<?= View::partial('app/ozon/finance/tabs', ['tab' => $tab ?? 'sku', 'period' => $period]) ?>
<?= View::partial('app/ozon/finance/period', ['period' => $period]) ?>
<?php if (!$rows): ?>
  <div class="card empty"><h3>Нет продаж за период</h3><p>Выберите другой период.</p></div>
<?php return; endif; ?>
<div class="row" style="margin-bottom:12px;gap:10px">
  <div class="seg">
    <?php foreach ($sorts as $k => $label): ?>
      <a href="?<?= e(http_build_query(array_filter(['period' => $period['code'], 'from' => $period['code'] === 'custom' ? $period['from'] : null, 'to' => $period['code'] === 'custom' ? $period['to'] : null, 'store' => input('store'), 'sort' => $k]))) ?>" class="<?= $sort === $k ? 'on' : '' ?>">по <?= $label ?></a>
    <?php endforeach; ?>
  </div>
  <span class="muted small"><?= count($rows) ?> <?= plural(count($rows), 'товар', 'товара', 'товаров') ?> · ABC: A + B + C</span>
</div>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table class="table fin-table">
      <thead><tr><th class="sticky">Товар</th><th>ABC</th><th class="num">Шт</th><th class="num">Выручка</th>
        <th class="num">Комиссия</th><th class="num">Услуги Ozon</th><th class="num">К оплате</th><th class="num">Себест.</th>
        <th class="num">Прибыль</th><th class="num">Маржа</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $i => $s): $fees = (float) $s['fees_total']; $comm = -(float) $s['commission']; ?>
        <tr>
          <td class="sticky"><div class="sku-cell">
            <span class="p-thumb sm"><?= $s['image'] ? '<img src="' . e($s['image']) . '" alt="" loading="lazy">' : '' ?></span>
            <div style="min-width:0"><b><?= e($s['offer_id'] ?: (string) $s['sku']) ?></b><div class="muted small"><?= (int) $s['sku'] ?> · <?= e(mb_substr((string) ($s['name'] ?? ''), 0, 60)) ?></div></div>
          </div></td>
          <td class="nowrap"><span class="abc abc-<?= e($abc[$i] ?? 'C') ?>"><?= e($abc[$i] ?? 'C') ?></span><span class="abc abc-<?= e($abcProfit[$i] ?? 'C') ?>"><?= e($abcProfit[$i] ?? 'C') ?></span></td>
          <td class="num"><?= num_ru($s['qty']) ?></td>
          <td class="num"><?= num_ru((float) $s['revenue'] + (float) $s['returns']) ?></td>
          <td class="num"><?= num_ru($comm) ?></td>
          <td class="num"><?= num_ru(-$fees) ?></td>
          <td class="num"><?= num_ru($s['payout']) ?></td>
          <td class="num"><?= num_ru(-(float) $s['cost']) ?></td>
          <td class="num b <?= $cls($s['profit']) ?>"><?= num_ru($s['profit']) ?></td>
          <td class="num"><?= num_ru($s['margin'], 1) ?>%</td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<p class="muted small">Комиссия показана положительной суммой, услуги Ozon — как есть (расходы отрицательные). Прибыль = к оплате − себестоимость − налог.
  Если себестоимость не задана, в колонке «Себест.» будет 0 — <a href="/app/products?empty=1">укажите её</a>.</p>
