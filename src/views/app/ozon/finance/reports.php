<?php
use App\Core\View;
use App\Core\Auth;
?>
<div class="topbar"><h1>Отчёты Ozon</h1><span class="muted small">Что уже загружено из кабинета Ozon</span></div>
<?= View::partial('app/ozon/finance/tabs', ['tab' => $tab ?? 'reports', 'period' => $period]) ?>
<?= View::partial('app/ozon/finance/period', ['period' => $period]) ?>
<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= e($e) ?> <a href="/app/stores">Магазины →</a></div><?php endforeach; ?>
<div class="card">
  <div class="card-title">Состояние загрузки</div>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Магазин</th><th>Отчёт о реализации</th><th>Начисления</th><th>Начисления перечитываем с дня</th></tr></thead>
      <tbody>
      <?php foreach ($sync as $s): ?>
        <tr>
          <td><b><?= e($s['name']) ?></b></td>
          <td><?= $s['real_ok_at'] ? date_ru((string) $s['real_ok_at']) : '<span class="muted">ещё не загружали</span>' ?></td>
          <td><?= $s['accr_ok_at'] ? date_ru((string) $s['accr_ok_at']) : '<span class="muted">ещё не загружали</span>' ?></td>
          <td><?= e((string) ($s['accr_state']['day'] ?? '—')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<div class="card" style="padding:0;margin-top:16px">
  <div class="table-wrap">
    <table class="table fin-table">
      <thead><tr><th>Месяц</th><th class="num">Строк</th><th class="num">Отправлений</th><th class="num">Продаж, шт</th>
        <th class="num">Реализация</th><th class="num">Возвраты</th><th class="num">Комиссия</th><th class="num">Доставка</th></tr></thead>
      <tbody>
      <?php if (!$months): ?>
        <tr><td colspan="8" class="muted">Отчётов о реализации пока нет — они появятся после загрузки из Ozon.</td></tr>
      <?php endif; ?>
      <?php foreach ($months as $m): ?>
        <tr>
          <td><b><?= e((string) $m['month']) ?></b></td>
          <td class="num"><?= num_ru($m['rows_count']) ?></td>
          <td class="num"><?= num_ru($m['postings']) ?></td>
          <td class="num"><?= num_ru($m['qty']) ?></td>
          <td class="num"><?= num_ru($m['sales']) ?></td>
          <td class="num"><?= num_ru($m['returns']) ?></td>
          <td class="num"><?= num_ru(-(float) $m['commission']) ?></td>
          <td class="num"><?= num_ru(-(float) $m['delivery']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php if ($reports): ?>
  <div class="card" style="margin-top:16px">
    <div class="card-title">Сгенерированные отчёты Ozon</div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Тип</th><th>Период</th><th>Состояние</th><th>Строк</th><th>Файл</th></tr></thead>
        <tbody>
        <?php foreach ($reports as $r): ?>
          <tr><td><?= e($r['report_type']) ?></td><td><?= e(trim(((string) $r['period_from']) . ' — ' . ((string) $r['period_to']), ' —')) ?></td>
            <td><?= e($r['state']) ?></td><td class="num"><?= (int) $r['rows_count'] ?></td>
            <td><?= $r['file_url'] ? '<a href="' . e($r['file_url']) . '" target="_blank" rel="noopener">скачать</a>' : '—' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>
<p class="muted small">Отчёт о реализации Ozon за месяц и начисления по дням загружаются автоматически (раз в 6 часов). Если у ключа нет доступа к финансам, включите роль «Финансы» в кабинете Ozon → Настройки → Seller API.</p>
