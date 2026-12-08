<?php
use App\Core\View;
use App\Services\OzonFinance;

$t = $fin['totals'];
$rev = (float) $t['revenue'] + (float) $t['returns'];
$pct = static fn($v) => $rev > 0 ? num_ru((float) $v / $rev * 100, 1) . '%' : '—';
$cls = static fn($v) => (float) $v < 0 ? 'neg' : 'pos';
$cats = OzonFinance::CATEGORIES;
$monthsRu = ['01' => 'янв', '02' => 'фев', '03' => 'мар', '04' => 'апр', '05' => 'май', '06' => 'июн', '07' => 'июл', '08' => 'авг', '09' => 'сен', '10' => 'окт', '11' => 'ноя', '12' => 'дек'];
$sourceLabel = $fin['source'] === 'accruals' ? 'Начисления Ozon' : ($fin['source'] === 'realization' ? 'Отчёт о реализации Ozon' : 'нет данных');
$metrics = ['revenue' => 'Выручка', 'profit' => 'Чистая прибыль', 'payout' => 'К оплате', 'cost' => 'Себестоимость',
    'commission' => 'Комиссия', 'logistics' => 'Логистика', 'ads' => 'Продвижение', 'qty' => 'Продажи, шт', 'margin' => 'Маржа, %'];
?>
<div class="topbar">
  <h1>Финансы</h1>
  <span class="muted small">Данные Ozon: <?= e($sourceLabel) ?></span>
</div>
<?= View::partial('app/ozon/finance/tabs', ['tab' => $tab ?? '', 'period' => $period]) ?>
<?= View::partial('app/ozon/finance/period', ['period' => $period]) ?>
<?php if (!empty($plan['trial'])): $n = max(1, (int) config('app.trial_reports', 3)); ?>
  <div class="alert alert-info row" style="justify-content:space-between">
    <span>Пробный период: в «Финансах» Ozon — <?= $n ?> <?= plural($n, 'последний месяц', 'последних месяца', 'последних месяцев') ?> начислений и отчётов Ozon. Оплатите подписку — сервис сам загрузит всю историю.</span>
    <?php if (!App\Core\Auth::isMember()): ?><a class="btn btn-sm" href="/app/billing">Оплатить подписку</a><?php endif; ?>
  </div>
<?php endif; ?>

<?php if (!$storeIds): ?>
  <div class="card empty"><div class="ico"><?= icon('store', 30) ?></div><h3>Подключите магазин Ozon</h3>
    <p>Для расчёта нужен ключ Seller API с доступом к финансам (раздел «Финансы» при создании Api-Key).</p>
    <a class="btn btn-lg" href="/app/stores"><?= icon('plus', 18) ?> Подключить магазин</a></div>
<?php return; endif; ?>

<?php foreach (($fin['hints'] ?? []) as $hint): ?>
  <div class="alert alert-info"><?= e($hint) ?></div>
<?php endforeach; ?>

<?php if ($fin['source'] === 'none'): ?>
  <div class="card empty"><div class="ico"><?= icon('chart', 30) ?></div><h3>За этот период данных пока нет</h3>
    <p>Выберите другой период. Финансы загружаются из Ozon раз в 6 часов — проверьте <a href="/app/finance/reports">«Отчёты Ozon»</a>,
      там видно, что уже загружено.</p></div>
<?php return; endif; ?>

<div class="kpis">
  <div class="card kpi" title="Реализовано товаров минус возвраты — по данным начислений Ozon">
    <div class="k-label">Выручка</div><div class="k-value"><?= money($rev) ?></div>
    <div class="k-sub"><?= num_ru($t['qty']) ?> шт · <?= num_ru($t['orders']) ?> заказов</div></div>
  <div class="card kpi" title="Чистая сумма начислений Ozon: реализация + комиссия + все услуги + компенсации + бонусы">
    <div class="k-label">К оплате от Ozon</div><div class="k-value"><?= money($t['payout']) ?></div>
    <div class="k-sub">до себестоимости и налогов</div></div>
  <div class="card kpi"><div class="k-label">Себестоимость</div><div class="k-value"><?= money($t['cost']) ?></div>
    <div class="k-sub"><?= $pct($t['cost']) ?> выручки</div></div>
  <div class="card kpi"><div class="k-label">Налог<?= (float) $t['vat'] > 0 ? ' и НДС' : '' ?></div><div class="k-value"><?= money((float) $t['tax'] + (float) $t['vat']) ?></div>
    <div class="k-sub">по ставкам магазинов</div></div>
  <div class="card kpi" title="Оплата продвижения, удержанная Ozon"><div class="k-label">Продвижение</div>
    <div class="k-value"><?= money(-(float) ($t['categories']['ads'] ?? 0)) ?></div><div class="k-sub">ДРР <?= $pct(-(float) ($t['categories']['ads'] ?? 0)) ?></div></div>
  <div class="card kpi k-accent"><div class="k-label">Чистая прибыль</div>
    <div class="k-value <?= $cls((float) $t['profit']) ?>"><?= money($t['profit']) ?></div>
    <div class="k-sub">маржа <?= num_ru($t['margin'], 1) ?>%<?= (float) $t['expenses'] + (float) $t['weekly_expenses'] > 0 ? ' · расходы ' . money((float) $t['expenses'] + (float) $t['weekly_expenses']) : '' ?></div></div>
</div>

<div class="fin-grid">
  <div class="stack">
    <div class="card fin-dyn" id="finDyn">
      <div class="fin-dyn-head">
        <div class="card-title" style="margin:0">Динамика по месяцам</div>
      </div>
      <div class="chips" data-dyn="metric" role="group" aria-label="Показатель">
        <?php foreach ($metrics as $k => $label): ?><button type="button" class="chip" data-value="<?= $k ?>"><?= e($label) ?></button><?php endforeach; ?>
      </div>
      <div class="fin-dyn-stats" id="finDynStats"></div>
      <div class="fin-dyn-plot" id="finDynPlot" role="img" aria-label="График показателя по месяцам"></div>
      <div class="fin-dyn-tip" id="finDynTip" hidden></div>
      <script>window.LZ_FIN_DYN = <?= json_encode(['series' => $series, 'metrics' => $metrics, 'cur' => currency_sign()], JSON_UNESCAPED_UNICODE) ?>;</script>
    </div>

    <div class="card">
      <div class="card-title">Куда уходит выручка</div>
      <div class="breakdown">
        <?php
        $rows = [
            'Комиссия Ozon' => -((float) $t['commission']),
            'Логистика и магистраль' => -(float) ($t['categories']['logistics'] ?? 0),
            'Последняя миля' => -(float) ($t['categories']['last_mile'] ?? 0),
            'Обработка возвратов и отмен' => -(float) ($t['categories']['returns_processing'] ?? 0),
            'Эквайринг' => -(float) ($t['categories']['acquiring'] ?? 0),
            'Продвижение и реклама' => -(float) ($t['categories']['ads'] ?? 0),
            'Услуги FBO: сборка и хранение' => -(float) ($t['categories']['fbo_services'] ?? 0),
            'Утилизация' => -(float) ($t['categories']['utilization'] ?? 0),
            'Прочие услуги и начисления' => -((float) ($t['categories']['other_services'] ?? 0) + (float) ($t['categories']['other_charges'] ?? 0)),
            'Себестоимость' => -(float) $t['cost'],
            'Налог и НДС' => -((float) $t['tax'] + (float) $t['vat']),
            'Операционные и фиксированные расходы' => -((float) $t['expenses'] + (float) $t['weekly_expenses']),
        ];
        if (abs((float) $t['compensation']) >= 0.5) {
            $rows = ['Компенсации Ozon' => (float) $t['compensation']] + $rows;
        }
        foreach ($rows as $label => $v) {
            if (abs($v) < 0.5) {
                continue;
            }
            $base = max($rev, 1);
            ?>
            <div class="bd-row">
              <span class="bd-label"><?= e($label) ?></span>
              <span class="bd-bar"><i class="<?= $v < 0 ? 'neg' : 'inc' ?>" style="width:<?= min(100, round(abs($v) / $base * 100, 1)) ?>%"></i></span>
              <b class="<?= $v < 0 ? '' : 'pos' ?>"><?= money($v) ?></b>
              <span class="muted small bd-pct"><?= $pct(abs($v)) ?></span>
            </div>
        <?php } ?>
        <div class="bd-row bd-total"><span class="bd-label">Чистая прибыль</span><span class="bd-bar"></span>
          <b class="<?= $cls((float) $t['profit']) ?>"><?= money($t['profit']) ?></b><span class="muted small bd-pct"><?= num_ru($t['margin'], 1) ?>%</span></div>
      </div>
    </div>

    <div class="card">
      <div class="card-title">По месяцам</div>
      <div class="table-wrap">
        <table class="table fin-table">
          <thead><tr><th>Месяц</th><th class="num">Выручка</th><th class="num">Комиссия</th><th class="num">Логистика</th>
            <th class="num">Продвижение</th><th class="num">К оплате</th><th class="num">Себестоимость</th><th class="num">Налог</th>
            <th class="num">Прибыль</th><th class="num">Маржа</th><th class="num">Шт</th></tr></thead>
          <tbody>
          <?php foreach ($fin['months'] as $ym => $m): $cats2 = $m['categories'] ?? []; ?>
            <tr>
              <td><?= e(($monthsRu[substr($ym, 5, 2)] ?? substr($ym, 5, 2)) . ' ' . substr($ym, 0, 4)) ?></td>
              <td class="num"><?= num_ru((float) $m['revenue'] + (float) $m['returns']) ?></td>
              <td class="num"><?= num_ru(-(float) $m['commission']) ?></td>
              <td class="num"><?= num_ru(-((float) ($cats2['logistics'] ?? 0) + (float) ($cats2['last_mile'] ?? 0))) ?></td>
              <td class="num"><?= num_ru(-(float) ($cats2['ads'] ?? 0)) ?></td>
              <td class="num"><?= num_ru($m['payout']) ?></td>
              <td class="num"><?= num_ru(-(float) $m['cost']) ?></td>
              <td class="num"><?= num_ru(-((float) $m['tax'] + (float) $m['vat'])) ?></td>
              <td class="num b <?= $cls((float) $m['profit']) ?>"><?= num_ru($m['profit']) ?></td>
              <td class="num"><?= num_ru($m['margin'], 1) ?>%</td>
              <td class="num"><?= num_ru($m['qty']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="stack">
    <div class="card">
      <div class="card-title">Статьи начислений Ozon</div>
      <div class="table-wrap">
        <table class="table fin-table">
          <thead><tr><th>Статья</th><th class="num">Сумма</th><th class="num">Доля</th></tr></thead>
          <tbody>
          <?php $sumFees = max(1, array_sum(array_map('abs', array_map('floatval', $cats)))); ?>
          <?php foreach ($cats as $key => $label): $v = (float) ($t['categories'][$key] ?? 0); if (abs($v) < 0.5) continue; ?>
            <tr><td><?= e($label) ?></td><td class="num"><?= num_ru(-$v) ?></td><td class="num"><?= $pct(abs($v)) ?></td></tr>
          <?php endforeach; ?>
          <tr class="l-detail"><td>Всего услуг Ozon</td><td class="num b"><?= num_ru(-(float) ($t['fees_total'] ?? 0)) ?></td><td class="num"><?= $pct(abs((float) ($t['fees_total'] ?? 0))) ?></td></tr>
          </tbody>
        </table>
      </div>
    </div>
    <?php if ((float) $t['cost'] <= 0): ?>
      <div class="card" style="background:var(--accent-soft);border-color:transparent">
        <div class="card-title">Не указана себестоимость</div>
        <p class="small muted">Без себестоимости прибыль завышена. Укажите её в разделе «Товары и прибыль» — таблицей или файлом CSV.</p>
        <a class="btn btn-sm" href="/app/products?empty=1">Указать себестоимость</a>
      </div>
    <?php endif; ?>
    <div class="card small muted">
      Источник: <b><?= e($sourceLabel) ?></b>. Суммы приходят из Ozon со знаком: расходы отрицательные, поэтому «К оплате» — их сумма.
      Подробная расшифровка — вкладка <a href="/app/finance/accruals?period=<?= e((string) ($period['code'] ?? 'w12')) ?>&from=<?= e((string) $period['from']) ?>&to=<?= e((string) $period['to']) ?>">«Начисления»</a>.
    </div>
  </div>
</div>
