<?php
use App\Core\View;
?>
<div class="topbar"><h1>Операционные расходы</h1><span class="muted small">Зарплата, аренда, реклама вне Ozon и прочее</span></div>
<?= View::partial('app/ozon/finance/tabs', ['tab' => $tab ?? 'expenses', 'period' => $period]) ?>
<?= View::partial('app/ozon/finance/period', ['period' => $period]) ?>
<?php if ($canEdit): ?>
<div class="card">
  <div class="card-title">Добавить расход</div>
  <form method="post" action="/app/ozon/finance/expenses" class="grid-form">
    <?= csrf_field() ?>
    <label>Дата<input type="date" name="day" value="<?= date('Y-m-d') ?>" required></label>
    <label>Статья
      <select name="category"><?php foreach ($categories as $c): ?><option><?= e($c) ?></option><?php endforeach; ?></select>
    </label>
    <label>Магазин
      <select name="store_id"><option value="0">Весь кабинет</option>
        <?php foreach ($stores as $s): ?><option value="<?= (int) $s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Сумма, ₽<input type="text" inputmode="decimal" name="amount" placeholder="0" required></label>
    <label class="grow">Комментарий<input type="text" name="note" maxlength="255" placeholder="необязательно"></label>
    <button class="btn">Добавить</button>
  </form>
</div>
<?php endif; ?>
<div class="kpis"><div class="card kpi"><div class="k-label">Расходы за период</div><div class="k-value"><?= money($total) ?></div>
  <div class="k-sub"><?= count($rows) ?> записей</div></div></div>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Дата</th><th>Статья</th><th>Магазин</th><th>Комментарий</th><th class="num">Сумма</th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
      <tbody>
      <?php if (!$rows): ?><tr><td colspan="6" class="muted">Расходов за период нет.</td></tr><?php endif; ?>
      <?php foreach ($rows as $r): ?>
        <tr><td class="nowrap"><?= date_ru((string) $r['day'], false) ?></td><td><?= e($r['category']) ?></td>
          <td class="muted"><?= e((string) ($r['store_name'] ?? 'весь кабинет')) ?></td><td class="muted small"><?= e((string) $r['note']) ?></td>
          <td class="num"><?= num_ru($r['amount']) ?></td>
          <?php if ($canEdit): ?><td><form method="post" action="/app/ozon/finance/expenses/<?= (int) $r['id'] ?>/delete" data-confirm="Удалить расход?">
            <?= csrf_field() ?><button class="icon-btn" title="Удалить" aria-label="Удалить">×</button></form></td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<p class="muted small">Фиксированные недельные расходы магазина (аренда, зарплата) задаются в разделе <a href="/app/stores">«Магазины»</a> и учитываются автоматически.</p>
