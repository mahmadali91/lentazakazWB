<?php if (!$items): ?>
  <div class="card empty"><h3>Нет продаж за этот период</h3><p>Здесь появятся товары из отчётов WB — укажите им себестоимость.</p></div>
<?php return; endif; ?>
<?php
$fmtCost = static fn($v) => $v !== null ? rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',') : '';
// Товар без себестоимости: нет общей и не у всех размеров указана своя
$noCost = static function (array $i) use ($sizes): bool {
    if ($i['cost_price'] !== null) {
        return false;
    }
    $list = $sizes[$i['store_id'] . ':' . $i['nm_id']] ?? [];
    return !$list || count(array_filter($list, static fn($s) => $s['cost_price'] === null)) > 0;
};
$empty = count(array_filter($items, $noCost));
?>
<p class="muted small">Товары из отчётов за период. Себестоимость — закупка + доставка до склада + упаковка на 1 шт. Она общая с разделом «<a href="/app/products">Товары</a>» (там же — загрузка из CSV).
  Если у размеров разная себестоимость — нажмите «Размеры» и укажите её для каждого размера; пустое поле размера — берётся себестоимость товара.
  <?= $empty ? '<b>Без себестоимости: ' . $empty . '</b> — они сверху.' : 'У всех товаров себестоимость указана.' ?></p>
<form method="post" action="/app/finance/costs" data-keep-scroll>
  <?= csrf_field() ?><?= $hidden ?>
  <div class="card" style="padding:0">
    <div class="table-wrap">
      <table class="table fin-table">
        <thead><tr><th>Товар</th><th class="num">Продано за период</th><th class="num" style="width:160px">Себестоимость, <?= currency_sign() ?></th></tr></thead>
        <tbody>
        <?php foreach ($items as $i): $key = (int) $i['store_id'] . '_' . (int) $i['nm_id'];
          $list = $sizes[$i['store_id'] . ':' . $i['nm_id']] ?? []; $multi = count($list) > 1;
          $own = count(array_filter($list, static fn($s) => $s['cost_price'] !== null)); ?>
          <tr>
            <td><div class="sku-cell"><span class="p-thumb"><?php if ($i['photo']): ?><img src="<?= e($i['photo']) ?>" alt="" loading="lazy"><?php endif; ?></span>
              <div style="min-width:0"><b><?= e($i['vendor_code'] ?: '—') ?></b><div class="muted small"><?= (int) $i['nm_id'] ?> · <?= e($i['subject'] ?: '') ?></div>
              <div class="small clip"><?= e($i['p_title'] ?: $i['title'] ?: '') ?></div>
              <?php if ($multi): ?><button type="button" class="link-btn size-toggle" data-sizes="sz-<?= e($key) ?>" aria-expanded="<?= $own ? 'true' : 'false' ?>">Размеры (<?= count($list) ?>)<?= $own ? ' · своя цена у ' . $own : '' ?> ▾</button><?php endif; ?>
              </div></div></td>
            <td class="num"><?= num_ru($i['qty']) ?> шт</td>
            <td class="num"><input class="num-input <?= $noCost($i) ? 'need' : '' ?>" type="text" inputmode="decimal" name="cost[<?= $key ?>]"
              value="<?= e($fmtCost($i['cost_price'])) ?>" placeholder="0" <?= $canEdit ? '' : 'disabled' ?>>
              <?php if ($multi): ?><div class="muted small size-hint">для всех размеров</div><?php endif; ?></td>
          </tr>
          <?php if ($multi): foreach ($list as $sz): ?>
            <tr class="size-row sz-<?= e($key) ?><?= $own ? '' : ' hidden' ?>">
              <td><div class="size-cell"><span class="size-name"><?= e($sz['ts_name'] !== null && $sz['ts_name'] !== '' ? $sz['ts_name'] : 'без размера') ?></span> <span class="muted small">ШК <?= e($sz['barcode']) ?></span></div></td>
              <td class="num muted small"><?= num_ru($sz['qty']) ?> шт</td>
              <td class="num"><input class="num-input <?= $sz['cost_price'] === null && $i['cost_price'] === null ? 'need' : '' ?>" type="text" inputmode="decimal" name="scost[<?= (int) $i['store_id'] ?>_<?= e($sz['barcode']) ?>]"
                value="<?= e($fmtCost($sz['cost_price'])) ?>" placeholder="<?= $i['cost_price'] !== null ? e($fmtCost($i['cost_price'])) : 'как у товара' ?>" <?= $canEdit ? '' : 'disabled' ?>></td>
            </tr>
          <?php endforeach; endif; ?>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php if ($canEdit): ?><div class="sticky-save"><button class="btn">Сохранить себестоимость</button></div><?php endif; ?>
</form>
<script>
  // «Размеры»: показать/скрыть себестоимость по размерам товара
  document.querySelectorAll('.size-toggle').forEach(function (b) {
    b.addEventListener('click', function () {
      var open = b.getAttribute('aria-expanded') !== 'true';
      b.setAttribute('aria-expanded', open ? 'true' : 'false');
      document.querySelectorAll('.' + b.getAttribute('data-sizes')).forEach(function (r) { r.classList.toggle('hidden', !open); });
    });
  });
</script>
