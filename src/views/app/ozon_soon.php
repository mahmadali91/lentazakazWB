<div class="topbar"><h1><?= e($section) ?> · Ozon</h1></div>
<div class="stack page-narrow">
  <div class="card">
    <div class="card-title"><span class="mp-badge mp-ozon">Ozon</span> Раздел для Ozon готовится</div>
    <p class="muted">Магазин подключён. Лента отправлений, товары с тарифами Ozon и финансы по начислениям появятся здесь по мере запуска — данные начнут загружаться автоматически.</p>
    <?php foreach ($stores as $s): ?>
      <div class="kv"><span><b><?= e($s['name']) ?></b><small><?= e($s['seller_name'] ?: '') ?><?= $s['client_id'] ? ' · Client-Id ' . e($s['client_id']) : '' ?></small></span>
        <b><?= $s['last_error'] ? '<span class="badge badge-cancel">ошибка</span>' : '<span class="badge badge-buyout">подключён</span>' ?></b></div>
    <?php endforeach; ?>
    <p class="small muted" style="margin-top:12px">Переключиться на магазин Wildberries — в меню «Кабинет».</p>
  </div>
</div>
