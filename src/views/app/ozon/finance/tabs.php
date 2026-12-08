<?php
/** Вкладки раздела «Финансы». Ожидает $tab и $period. */
$p = $period ?? ['code' => 'w12', 'from' => date('Y-m-01', strtotime('-2 months')), 'to' => date('Y-m-d')];
$q = array_filter([
    'period' => $p['code'] ?? 'w12',
    'from'   => ($p['code'] ?? '') === 'custom' ? $p['from'] : null,
    'to'     => ($p['code'] ?? '') === 'custom' ? $p['to'] : null,
    'store'  => (int) input('store', 0) ?: null,
    'sort'   => input('sort', null),
    'group'  => input('group', null),
    'scheme' => input('scheme', null),
]);
$href = static fn(string $key): string => '/app/finance' . ($key !== '' ? '/' . $key : '') . ($q ? '?' . http_build_query($q) : '');
?>
<nav class="tabs" aria-label="Разделы финансов">
  <?php foreach (App\Controllers\OzonFinanceController::TABS as $k => $label): ?>
    <a href="<?= e($href($k)) ?>" class="<?= ($tab ?? '') === $k ? 'on' : '' ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
</nav>
