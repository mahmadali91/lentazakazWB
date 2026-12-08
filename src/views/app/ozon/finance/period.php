<?php
/** Выбор периода в финансах. Ожидает $period (code, from, to). */
$p = $period ?? ['code' => 'w12', 'from' => date('Y-m-01', strtotime('-2 months')), 'to' => date('Y-m-d')];
$code = (string) ($p['code'] ?? 'w12');
$monthsRu = ['январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];
$months = [];
for ($i = 0; $i < 12; $i++) {
    $months[] = date('Y-m', strtotime('first day of this month') - $i * 32 * 86400);
}
?>
<form class="toolbar" method="get" data-auto>
  <select name="period" aria-label="Период" data-custom-toggle>
    <option value="w4" <?= $code === 'w4' ? 'selected' : '' ?>>Последние 4 недели</option>
    <option value="w12" <?= $code === 'w12' ? 'selected' : '' ?>>Последние 12 недель</option>
    <option value="all" <?= $code === 'all' ? 'selected' : '' ?>>Всё время</option>
    <optgroup label="Месяц">
      <?php foreach ($months as $m): ?>
        <option value="<?= e($m) ?>" <?= $code === $m ? 'selected' : '' ?>><?= e(mb_convert_case($monthsRu[(int) substr($m, 5, 2) - 1], MB_CASE_TITLE) . ' ' . substr($m, 0, 4)) ?></option>
      <?php endforeach; ?>
    </optgroup>
    <option value="custom" <?= $code === 'custom' ? 'selected' : '' ?>>Свои даты…</option>
  </select>
  <span class="custom-dates <?= $code === 'custom' ? 'on' : '' ?>">
    <input type="date" name="from" value="<?= e((string) $p['from']) ?>" aria-label="С">
    <span class="muted">—</span>
    <input type="date" name="to" value="<?= e((string) $p['to']) ?>" aria-label="По">
    <button class="btn btn-sm">Показать</button>
  </span>
  <?php foreach (['store', 'sort', 'group', 'scheme'] as $k): if (input($k) !== null && input($k) !== ''): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e((string) input($k)) ?>"><?php endif; endforeach; ?>
  <span class="muted small"><?= date_ru($p['from'], false) ?> — <?= date_ru($p['to'], false) ?></span>
</form>
