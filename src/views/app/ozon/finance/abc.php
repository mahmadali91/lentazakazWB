<?php
use App\Core\View;

$cls = static fn($v) => (float) $v < 0 ? 'neg' : '';
$labels = ['A' => 'A — 80% выручки', 'B' => 'B — следующие 15%', 'C' => 'C — остальные 5%'];
?>
<div class="topbar"><h1>ABC-анализ</h1><span class="muted small">Ассортимент по вкладу в выручку и прибыль</span></div>
<?= View::partial('app/ozon/finance/tabs', ['tab' => $tab ?? 'abc', 'period' => $period]) ?>
<?= View::partial('app/ozon/finance/period', ['period' => $period]) ?>
<div class="kpis">
  <?php foreach ($groups as $g => $row): ?>
    <div class="card kpi">
      <div class="k-label"><?= e($labels[$g]) ?></div>
      <div class="k-value"><?= num_ru($row['revenue']) ?> <?= currency_sign() ?></div>
      <div class="k-sub"><?= (int) $row['cnt'] ?> тов. · <?= num_ru($row['qty']) ?> шт · прибыль <b class="<?= $cls($row['profit']) ?>"><?= money($row['profit']) ?></b></div>
    </div>
  <?php endforeach; ?>
</div>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table class="table fin-table">
      <thead><tr><th class="sticky">Товар</th><th>ABC выручка</th><th>ABC прибыль</th><th class="num">Выручка</th><th class="num">Прибыль</th><th class="num">Маржа</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $i => $s): ?>
        <tr>
          <td class="sticky"><b><?= e($s['offer_id'] ?: (string) $s['sku']) ?></b><div class="muted small"><?= (int) $s['sku'] ?> · <?= e(mb_substr((string) ($s['name'] ?? ''), 0, 70)) ?></div></td>
          <td><span class="abc abc-<?= e($abcRevenue[$i] ?? 'C') ?>"><?= e($abcRevenue[$i] ?? 'C') ?></span></td>
          <td><span class="abc abc-<?= e($abcProfit[$i] ?? 'C') ?>"><?= e($abcProfit[$i] ?? 'C') ?></span></td>
          <td class="num"><?= num_ru((float) $s['revenue'] + (float) $s['returns']) ?></td>
          <td class="num b <?= $cls($s['profit']) ?>"><?= num_ru($s['profit']) ?></td>
          <td class="num"><?= num_ru($s['margin'], 1) ?>%</td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<p class="muted small">A — товары, которые дают 80% выручки (или прибыли), B — следующие 15%, C — остальные 5% и убыточные. Первая буква — по выручке, вторая — по прибыли.</p>
