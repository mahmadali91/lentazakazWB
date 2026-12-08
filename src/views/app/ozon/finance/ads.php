<?php
use App\Core\View;
?>
<div class="topbar"><h1>Реклама по SKU</h1><span class="muted small">Ozon Performance API</span></div>
<?= View::partial('app/ozon/finance/tabs', ['tab' => $tab ?? 'ads', 'period' => $period]) ?>
<?= View::partial('app/ozon/finance/period', ['period' => $period]) ?>
<?php if (!$enabled): ?>
  <div class="card">
    <div class="card-title">Подключите Performance API</div>
    <p class="small muted">Чтобы видеть расходы на рекламу по каждому SKU, добавьте ключи Performance API в разделе «Магазины».
      Ключи создаются в кабинете Ozon → Настройки → API-ключи → вкладка Performance API (сервисный аккаунт: client_id и client_secret).</p>
    <a class="btn" href="/app/stores">Перейти в «Магазины»</a>
  </div>
<?php endif; ?>
<div class="kpis">
  <div class="card kpi"><div class="k-label">Расход на рекламу</div><div class="k-value"><?= money($total) ?></div>
    <div class="k-sub"><?= count($rows) ?> SKU с расходами</div></div>
</div>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table class="table fin-table">
      <thead><tr><th>SKU</th><th>Кампания</th><th class="num">Расход</th><th class="num">Клики</th><th class="num">Заказы</th><th class="num">Выручка</th><th class="num">ДРР</th></tr></thead>
      <tbody>
      <?php if (!$rows): ?><tr><td colspan="7" class="muted">Данных пока нет. Реклама загружается раз в 6 часов за последние 7 дней.</td></tr><?php endif; ?>
      <?php foreach ($rows as $r): $drr = (float) $r['revenue'] > 0 ? (float) $r['spend'] / (float) $r['revenue'] * 100 : null; ?>
        <tr><td><b><?= (int) $r['sku'] ?></b></td><td class="muted small"><?= e((string) $r['campaign']) ?></td>
          <td class="num"><?= num_ru($r['spend']) ?></td><td class="num"><?= num_ru($r['clicks']) ?></td>
          <td class="num"><?= num_ru($r['orders']) ?></td><td class="num"><?= num_ru($r['revenue']) ?></td>
          <td class="num"><?= $drr !== null ? num_ru($drr, 1) . '%' : '—' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<p class="muted small">Расходы на продвижение также удерживаются Ozon в начислениях — в сводке они уже учтены и повторно не вычитаются.</p>
