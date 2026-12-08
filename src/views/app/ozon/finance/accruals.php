<?php
use App\Core\View;
use App\Services\OzonFinance;

$cats = OzonFinance::CATEGORIES;
$byCat = $fin['categories'] ?? [];
$totalFees = array_sum(array_map('floatval', $byCat));
?>
<div class="topbar"><h1>Начисления Ozon</h1><span class="muted small">Расшифровка услуг и удержаний</span></div>
<?= View::partial('app/ozon/finance/tabs', ['tab' => $tab ?? 'accruals', 'period' => $period]) ?>
<?= View::partial('app/ozon/finance/period', ['period' => $period]) ?>
<?php if (!$types): ?>
  <div class="card empty"><h3>Начислений за период нет</h3><p>Данные загружаются из Ozon раз в 6 часов. Проверьте состояние на вкладке «Отчёты Ozon».</p></div>
<?php return; endif; ?>
<div class="kpis">
  <div class="card kpi"><div class="k-label">Всего услуг и удержаний</div><div class="k-value"><?= money(-$totalFees) ?></div>
    <div class="k-sub"><?= count($types) ?> видов начислений</div></div>
  <div class="card kpi"><div class="k-label">Компенсации Ozon</div><div class="k-value pos"><?= money((float) ($fin['totals']['compensation'] ?? 0)) ?></div></div>
  <div class="card kpi"><div class="k-label">Реализовано товаров</div><div class="k-value"><?= money((float) ($fin['totals']['revenue'] ?? 0) + (float) ($fin['totals']['returns'] ?? 0)) ?></div></div>
  <div class="card kpi"><div class="k-label">К оплате</div><div class="k-value"><?= money((float) ($fin['totals']['payout'] ?? 0)) ?></div></div>
</div>
<div class="fin-grid">
  <div class="card">
    <div class="card-title">По статьям</div>
    <div class="table-wrap">
      <table class="table fin-table">
        <thead><tr><th>Статья</th><th class="num">Сумма</th></tr></thead>
        <tbody>
        <?php foreach ($cats as $key => $label): $v = (float) ($byCat[$key] ?? 0); if (abs($v) < 0.01) continue; ?>
          <tr><td><?= e($label) ?></td><td class="num"><?= num_ru(-$v) ?></td></tr>
        <?php endforeach; ?>
        <tr class="l-detail"><td>Итого</td><td class="num b"><?= num_ru(-$totalFees) ?></td></tr>
        </tbody>
      </table>
    </div>
  </div>
  <div class="card">
    <div class="card-title">По названиям начислений Ozon</div>
    <div class="table-wrap">
      <table class="table fin-table">
        <thead><tr><th>Начисление</th><th>Статья</th><th class="num">Сумма</th></tr></thead>
        <tbody>
        <?php foreach ($types as $t): ?>
          <tr><td><?= e($t['name'] !== '' ? $t['name'] : '—') ?></td><td class="muted small"><?= e($t['category_label']) ?></td>
            <td class="num"><?= num_ru(-$t['amount']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<p class="muted small">Названия начислений приходят из Ozon как есть. Если какое-то начисление попало не в ту статью — добавьте правило в <code>config/ozon_accruals.php</code>.</p>
