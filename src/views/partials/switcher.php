<?php
// Переключатель кабинетов как в WB Partners: свои магазины WB и Ozon и кабинеты, к которым открыт доступ; «все вместе» — внутри площадки
$sw = App\Services\StoreService::switcher();
$back = in_array($nav ?? '', ['feed', 'products', 'finance'], true) ? strtok($_SERVER['REQUEST_URI'] ?? '/app', '?') : '/app';
if ($sw['count'] > 1 || count($sw['groups']) > 1):
    $sid = 'cabSw' . ($mobile ?? false ? 'M' : ''); ?>
  <?php if (!($mobile ?? false)): ?><button type="button" class="side-sw-mini" data-side-expand title="Кабинет — развернуть меню, чтобы переключить"><?= icon('switch', 20) ?></button><?php endif; ?>
  <form method="post" action="/app/switch" class="acc-switch<?= ($mobile ?? false) ? ' acc-switch-m' : '' ?>">
    <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>">
    <label class="muted small" for="<?= $sid ?>">Кабинет</label>
    <select id="<?= $sid ?>" name="account" onchange="this.form.submit()">
      <?php foreach ($sw['groups'] as $g): ?>
        <optgroup label="<?= e($g['label']) ?>">
          <?php $byMp = [];
            foreach ($g['stores'] as $s) { $byMp[$s['marketplace'] ?? 'wb'][] = $s; }
            $twoMp = count($byMp) > 1;
            foreach ($byMp as $mpCode => $list):
              foreach ($list as $s): $v = $g['owner'] . ':' . (int) $s['id']; ?>
            <option value="<?= e($v) ?>" <?= $sw['value'] === $v ? 'selected' : '' ?>><?= ($twoMp || $mpCode !== 'wb') ? e(App\Services\StoreService::MARKETPLACES[$mpCode] ?? $mpCode) . ' · ' : '' ?><?= e($s['name']) ?></option>
          <?php endforeach;
              if (count($list) > 1): $v = $g['owner'] . ':all:' . $mpCode; ?>
            <option value="<?= e($v) ?>" <?= $sw['value'] === $v ? 'selected' : '' ?>>Все <?= e(App\Services\StoreService::MARKETPLACES[$mpCode] ?? $mpCode) ?> вместе</option>
          <?php endif; endforeach; ?>
          <?php if (!$g['stores']): $v = $g['owner'] . ':all:wb'; ?>
            <option value="<?= e($v) ?>" <?= $sw['value'] === $v ? 'selected' : '' ?>>Мой кабинет (магазинов нет)</option>
          <?php endif; ?>
        </optgroup>
      <?php endforeach; ?>
    </select>
  </form>
<?php endif; ?>
