<?php
use App\Core\View;
use App\Services\OzonFinance;

$cats = OzonFinance::CATEGORIES;
$lines = [];
$lines[] = ['revenue', 'Выручка (продажи − возвраты)', 'money'];
$lines[] = ['qty', 'Продано, шт', 'qty'];
$lines[] = ['returns_sum', 'Возвраты покупателей, ₽ (уже вычтены из выручки)', 'money'];
$lines[] = ['returns_qty', 'Возвраты, шт', 'qty'];
$lines[] = ['disposed_qty', 'Утилизировано, шт (себестоимость — в расходах)', 'qty'];
$lines[] = ['tax_base', 'Налоговая база (цена реализации)', 'money'];
$lines[] = ['commission', 'Комиссия Ozon', 'sub'];
foreach ($cats as $k => $label) {
    if ($k === 'commission') {
        continue;
    }
    $lines[] = ['cat:' . $k, $label, 'sub'];
}
$lines[] = ['bonus', 'Баллы за скидки (до 01.12.2026, уже в выручке)', 'money'];
$lines[] = ['stars', 'Звёздные товары', 'money'];
$lines[] = ['coinvest', 'Партнёрские выплаты', 'money'];
$lines[] = ['compensation', 'Компенсации Ozon', 'money'];
$lines[] = ['payout', 'К оплате от Ozon', 'total'];
$lines[] = ['cost', 'Себестоимость', 'sub'];
$lines[] = ['tax', 'Налог', 'sub'];
$lines[] = ['vat', 'НДС', 'sub'];
$lines[] = ['expenses', 'Операционные расходы', 'sub'];
$lines[] = ['weekly_expenses', 'Фиксированные расходы магазинов', 'sub'];
$lines[] = ['profit', 'Чистая прибыль', 'profit'];
$lines[] = ['margin', 'Маржа, %', 'pct'];
$fmt = static fn($v, string $type): string => match ($type) {
    'qty' => num_ru($v),
    'pct' => num_ru($v, 1) . '%',
    default => num_ru($v),
};
$val = static function (array $r, string $key): float {
    if (str_starts_with($key, 'cat:')) {
        return (float) ($r['categories'][substr($key, 4)] ?? 0);
    }
    if ($key === 'revenue') {
        return (float) $r['revenue'] + (float) $r['returns'];
    }
    if ($key === 'profit') {
        return (float) $r['profit'];
    }
    return (float) ($r[$key] ?? 0);
};
?>
<div class="topbar"><h1>ОПИУ</h1><span class="muted small">Прибыли и убытки по данным Ozon</span></div>
<?= View::partial('app/ozon/finance/tabs', ['tab' => $tab ?? 'opiu', 'period' => $period]) ?>
<?= View::partial('app/ozon/finance/period', ['period' => $period]) ?>
<div class="row" style="margin-bottom:12px;gap:10px">
  <div class="seg">
    <a href="?<?= e(http_build_query(array_filter(['period' => $period['code'], 'from' => $period['code'] === 'custom' ? $period['from'] : null, 'to' => $period['code'] === 'custom' ? $period['to'] : null, 'store' => input('store'), 'group' => 'week']))) ?>" class="<?= $group === 'week' ? 'on' : '' ?>">По неделям</a>
    <a href="?<?= e(http_build_query(array_filter(['period' => $period['code'], 'from' => $period['code'] === 'custom' ? $period['from'] : null, 'to' => $period['code'] === 'custom' ? $period['to'] : null, 'store' => input('store'), 'group' => 'month']))) ?>" class="<?= $group === 'month' ? 'on' : '' ?>">По месяцам</a>
  </div>
  <span class="muted small">«−» — расход. Суммы со знаком Ozon: услуги отрицательные.</span>
</div>
<?php if (!$rows): ?>
  <div class="card empty"><h3>Нет данных за период</h3><p>Выберите другой период или дождитесь загрузки финансов из Ozon.</p></div>
<?php return; endif; ?>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table class="table fin-table opiu">
      <thead><tr><th class="sticky">Показатель</th>
        <?php foreach ($rows as $r): ?><th class="num"><?= e($group === 'week' ? 'нед. с ' . date('d.m', strtotime((string) $r['period'])) : (['янв','фев','мар','апр','май','июн','июл','авг','сен','окт','ноя','дек'][(int) substr((string) $r['period'], 5, 2) - 1] . ' ' . substr((string) $r['period'], 0, 4))) ?></th><?php endforeach; ?>
      </tr></thead>
      <tbody>
      <?php foreach ($lines as [$key, $label, $type]): ?>
        <tr class="l-<?= $type ?>">
          <td class="sticky"><?= $type === 'sub' ? '<span class="muted">−</span> ' : '' ?><?= e($label) ?></td>
          <?php foreach ($rows as $r): $v = $val($r, $key); if ($type === 'sub') { $v = -$v; } ?>
            <td class="num <?= $type === 'profit' && $v < 0 ? 'neg' : '' ?>"><?= $type === 'pct' ? num_ru($v, 1) . '%' : $fmt($v, $type) ?></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<p class="muted small">Неделя — понедельник–воскресенье. Статьи услуг Ozon сопоставляются по названию начисления (см. <code>config/ozon_accruals.php</code>).</p>
