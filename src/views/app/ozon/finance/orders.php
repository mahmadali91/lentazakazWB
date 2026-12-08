<?php
use App\Core\View;

$cls = static fn($v) => (float) $v < 0 ? 'neg' : '';
?>
<div class="topbar"><h1>Детализация по отправлениям</h1><span class="muted small">Начисления Ozon по каждому заказу</span></div>
<?= View::partial('app/ozon/finance/tabs', ['tab' => $tab ?? 'orders', 'period' => $period]) ?>
<?= View::partial('app/ozon/finance/period', ['period' => $period]) ?>
<?php if (!$rows): ?>
  <div class="card empty"><h3>Нет начислений за период</h3><p>Выберите другой период.</p></div>
<?php return; endif; ?>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table class="table fin-table">
      <thead><tr><th>Отправление</th><th class="num">Строк</th><th>Дата</th><th class="num">Реализация</th>
        <th class="num">Комиссия</th><th class="num">Услуги</th><th class="num">Баллы и партнёры</th><th class="num">К оплате</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><b><?= e($r['posting_number']) ?></b></td>
          <td class="num"><?= (int) $r['n'] ?></td>
          <td class="nowrap"><?= $r['first_day'] ? date_ru((string) $r['first_day'], false) : '—' ?></td>
          <td class="num"><?= num_ru($r['revenue']) ?></td>
          <td class="num"><?= num_ru(-(float) $r['commission']) ?></td>
          <td class="num"><?= num_ru(-(float) $r['fees']) ?></td>
          <td class="num"><?= num_ru((float) $r['bonus'] + (float) $r['coinvest']) ?></td>
          <td class="num b <?= $cls($r['payout']) ?>"><?= num_ru($r['payout']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<p class="muted small">Суммы по данным Ozon: реализация — стоимость товаров, комиссия и услуги — удержания, к оплате — итог по отправлению.</p>
