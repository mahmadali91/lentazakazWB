/*
 * Живая лента отправлений Ozon (раздел «Лента заказов», выбран магазин Ozon).
 * Перенесено из проекта oz.linkoz.ru (public/assets/js/app.js, раздел «Лента»);
 * API — /api/oz/feed и /api/oz/feed/updates, настройки — window.LZ_OZFEED.
 */
(function () {
  'use strict';
  var curMeta = document.querySelector('meta[name="currency"]');
  var CUR = curMeta ? curMeta.getAttribute('content') : '₽';
  var store = {
    get: function (k, d) { try { var v = localStorage.getItem(k); return v === null ? d : v; } catch (e) { return d; } },
    set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  };
  var toast = function (t) { if (window.lzToast) window.lzToast(t); };

  var cfg = window.LZ_OZFEED;
  if (!cfg || !cfg.enabled) return;

  // ---------- Лента ----------
  var f = cfg.filters;
  var since = null;
  var orders = {};          // id -> order
  var lastOrder = null;
  var lastSync = null;
  var pollTimer = null;
  var loading = false;
  var soundOn = store.get('lz-sound', '1') === '1';

  var $ = function (id) { return document.getElementById(id); };
  var listEl = $('orderList');

  // Вид ленты: «Лента» (строки) или «Плитка» (карточки с крупным фото), запоминаем выбор
  var ordersCard = listEl ? listEl.closest('.orders') : null;
  function setView(v) {
    if (!ordersCard) return;
    ordersCard.classList.toggle('tiles', v === 'tiles');
    document.querySelectorAll('.view-toggle [data-view]').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-view') === v); });
    store.set('lz-view', v);
  }
  setView(store.get('lz-view', 'list'));
  document.querySelectorAll('.view-toggle [data-view]').forEach(function (b) {
    b.addEventListener('click', function () { setView(b.getAttribute('data-view')); });
  });
  var multiStore = !!$('storeSel');

  function esc(s) {
    return String(s === null || s === undefined ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }
  function money(v) {
    if (v === null || v === undefined) return '—';
    return Math.round(v).toLocaleString('ru-RU') + ' ' + CUR;
  }
  // Даты с сервера приходят в ISO 8601 с часовым поясом (created_iso, status_iso, sync.last)
  function parseDate(s) { return s ? new Date(s.replace(' ', 'T')) : null; }
  function fmtFull(s) {
    var d = parseDate(s);
    return d ? d.toLocaleString('ru-RU', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '';
  }
  function ago(s) {
    var d = parseDate(s);
    if (!d) return '';
    var sec = Math.max(0, (Date.now() - d.getTime()) / 1000);
    if (sec < 60) return 'только что';
    if (sec < 3600) return Math.floor(sec / 60) + ' мин назад';
    var today = new Date(); today.setHours(0, 0, 0, 0);
    var time = d.toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' });
    if (d >= today) return 'сегодня ' + time;
    var y = new Date(today.getTime() - 86400000);
    if (d >= y) return 'вчера ' + time;
    return d.toLocaleDateString('ru-RU', { day: '2-digit', month: '2-digit' }) + ' ' + time;
  }
  function query(extra) {
    var p = new URLSearchParams();
    p.set('period', f.period);
    if (f.period === 'custom') { p.set('from', $('dateFrom').value); p.set('to', $('dateTo').value); }
    if (f.status) p.set('status', f.status);
    if (f.scheme) p.set('scheme', f.scheme);
    if (multiStore) p.set('store', f.store || 0);
    if (f.q) p.set('q', f.q);
    if (extra) Object.keys(extra).forEach(function (k) { p.set(k, extra[k]); });
    return p.toString();
  }
  function api(path, extra) {
    return fetch(path + '?' + query(extra), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) {
        if (r.status === 401) { location.href = '/login'; throw new Error('auth'); }
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      });
  }

  var PHOTO_PH = '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>';
  function signed(v) { return (v < 0 ? '−' : '+') + money(Math.abs(v)); }

  // Статус Ozon → класс оформления и подпись
  var STATUS_CLASS = { awaiting_packaging: 'created', awaiting_deliver: 'created', awaiting_approve: 'created', delivering: 'scheme', delivered: 'buyout', cancelled: 'cancel', returned: 'return' };
  function statusClass(st) { return STATUS_CLASS[st] || 'scheme'; }
  function ozonUrl(sku) { return sku ? 'https://www.ozon.ru/product/' + sku + '/' : ''; }

  // У каждого заказа — валюта его магазина (магазины могут быть в разных странах)
  function withCur(o, fn) { var prev = CUR; CUR = o.cur || prev; try { return fn(o); } finally { CUR = prev; } }
  function renderOrder(o) { return withCur(o, renderOrderInner); }
  function renderOrderInner(o) {
    var photo = o.photo ? '<img src="' + esc(o.photo) + '" alt="" loading="lazy" referrerpolicy="no-referrer">' : PHOTO_PH;
    var meta = [];
    if (o.article) meta.push('<span class="o-k">Арт.</span> ' + esc(o.article));
    if (o.nm_id) meta.push('<span class="o-k">SKU</span> <a href="' + esc(ozonUrl(o.nm_id)) + '" target="_blank" rel="noopener">' + o.nm_id + '</a>');
    if (o.items_count > 1) meta.push('<span class="o-k">Товаров</span> ' + o.items_count);
    if (multiStore && !f.store && o.store) meta.push('<span class="o-k">Магазин</span> ' + esc(o.store));
    var route = [];
    if (o.warehouse) route.push(esc(o.warehouse));
    if (o.city) route.push(esc(o.city));
    var badges = '<span class="badge badge-' + statusClass(o.status) + '">' + esc(o.status_label) +
      (o.cancel_type ? ' · ' + esc(o.cancel_type) : '') + '</span>';
    if (o.scheme) badges += '<span class="badge badge-scheme">' + esc(o.scheme_label) + '</span>';
    if (o.is_b2b) badges += '<span class="badge badge-accent">B2B</span>';
    if (o.is_premium) badges += '<span class="badge o-x" title="Premium">Premium</span>';

    // Показатели с короткими подписями
    var stats = '<div class="o-stat"><span class="o-cap">Цена</span><b>' + money(o.price) + '</b></div>';
    if (o.calc) {
      if (o.profit !== null && o.profit !== undefined) {
        stats += '<div class="o-stat"><span class="o-cap">Прибыль ≈</span><b class="' + (o.profit < 0 ? 'neg' : 'pos') + '">' + signed(o.profit) + '</b></div>';
      } else {
        stats += '<div class="o-stat"><span class="o-cap">Прибыль</span><b class="muted small">нет себест.</b></div>';
      }
    }
    var el = document.createElement('div');
    el.className = 'order';
    el.setAttribute('data-id', o.id);
    el.setAttribute('tabindex', '0');
    el.setAttribute('role', 'button');
    el.innerHTML =
      '<div class="thumb">' + photo + '</div>' +
      '<div class="o-info">' +
        '<div class="o-top"><div class="o-badges">' + badges + '</div>' +
          '<div class="o-time" data-time="' + esc(o.created_iso) + '" title="Заказ: ' + esc(fmtFull(o.created_iso)) + '">' + ago(o.created_iso) + '</div></div>' +
        '<div class="o-title" title="' + esc(o.title) + '">' + esc(o.title) + '</div>' +
        '<div class="o-meta">' + meta.map(function (m) { return '<span>' + m + '</span>'; }).join('') + '</div>' +
        (route.length ? '<div class="o-meta o-route"><span>' + route.join(' → ') + '</span></div>' : '') +
        '<div class="o-meta o-route"><span class="o-k">№</span> ' + esc(o.posting_number || '') + '</div>' +
        '<div class="o-stats">' + stats + '</div>' +
      '</div>';
    return el;
  }

  // ---------- Мини-окно заказа с расчётом прибыли ----------
  function row(label, value, hint) {
    return '<div class="kv"><span>' + label + (hint ? '<small>' + hint + '</small>' : '') + '</span><b>' + value + '</b></div>';
  }
  function fmtNum(v, d) { return (Math.round(v * Math.pow(10, d || 0)) / Math.pow(10, d || 0)).toLocaleString('ru-RU'); }

  function openOrder(o) { return withCur(o, openOrderInner); }
  function openOrderInner(o) {
    var c = o.calc;
    var items = o.items || [];
    var head = '<div class="m-head"><div class="m-photo">' + (o.photo ? '<img src="' + esc(o.photo) + '" alt="" referrerpolicy="no-referrer">' : PHOTO_PH) + '</div>' +
      '<div style="min-width:0"><div class="m-title">' + esc(o.title) + '</div>' +
      '<div class="o-badges"><span class="badge badge-' + statusClass(o.status) + '">' + esc(o.status_label) + (o.cancel_type ? ' · ' + esc(o.cancel_type) : '') + '</span>' +
      (o.scheme ? '<span class="badge badge-scheme">' + esc(o.scheme_label) + '</span>' : '') + (o.is_b2b ? '<span class="badge badge-accent">B2B</span>' : '') + '</div>' +
      '<div class="small muted" style="margin-top:6px">' + (o.nm_id ? '<a href="' + esc(ozonUrl(o.nm_id)) + '" target="_blank" rel="noopener">Открыть на Ozon ↗</a>' : '') + '</div></div></div>';

    var order = '<h4>Отправление</h4>' +
      row('Оформлено', esc(fmtFull(o.created_iso))) +
      (o.status_iso ? row(esc(o.status_label), esc(fmtFull(o.status_iso))) : '') +
      row('Схема', esc(o.scheme_label || '—')) +
      row('Склад → город', esc([o.warehouse, o.city].filter(Boolean).join(' → ') || '—'), o.district ? esc(o.district) : '') +
      row('Номер отправления', '<span class="mono">' + esc(o.posting_number || '') + '</span>') +
      (o.order_number ? row('Номер заказа', '<span class="mono">' + esc(o.order_number) + '</span>') : '') +
      (multiStore ? row('Магазин', esc(o.store)) : '');

    var goods = '<h4>Товары в отправлении</h4>' + items.map(function (it) {
      return '<div class="kv"><span>' + esc(it.name || it.offer || '') + '<small>' + (it.offer ? 'арт. ' + esc(it.offer) + ' · ' : '') + 'SKU ' + it.sku + ' · ' + it.qty + ' шт</small></span>' +
        '<b>' + money(it.price) + (it.profit !== null && it.profit !== undefined ? '<small class="' + (it.profit < 0 ? 'neg' : 'pos') + '">' + signed(it.profit) + '</small>' : '') + '</b></div>';
    }).join('');

    var prices = '<h4>Цены</h4>' + row('Цена продавца (всего)', money(o.price), 'сумма по товарам отправления') +
      (items.length > 1 ? row('Товаров', items.length + ' поз. · ' + (o.items_count || 0) + ' шт') : '');

    var calc = '<h4>Расчёт прибыли</h4>';
    if (!c) {
      calc += '<p class="small muted">Расчёт прибыли доступен на платных тарифах.</p>';
    } else if (c.kind === 'loss') {
      calc += '<p class="small muted">Отмена или возврат: продажи нет, но Ozon удерживает логистику и обработку возврата.</p>' +
        row('Логистика до покупателя и обработка возврата', '−' + money(c.logistics), esc(c.logistics_src));
    } else {
      calc += row('Цена за шт.', money(c.price)) +
        row('Комиссия Ozon ' + fmtNum(c.commission_pct, 2) + '%', '−' + money(c.commission), esc(c.commission_src)) +
        row('Эквайринг ' + fmtNum(c.acquiring_pct, 2) + '%', '−' + money(c.acquiring), 'тариф Ozon') +
        row('Логистика', '−' + money(c.logistics), esc(c.logistics_src)) +
        row('Налог ' + fmtNum(c.tax_pct, 2) + '%' + (c.vat_pct ? ' + НДС ' + fmtNum(c.vat_pct, 2) + '%' : ''), '−' + money(c.tax + (c.vat || 0)), 'из настроек магазина') +
        (c.other ? row('Прочие расходы', '−' + money(c.other), 'из настроек') : '') +
        row('Себестоимость', c.cost !== null ? '−' + money(c.cost) : '<a href="/app/products?q=' + (o.nm_id || '') + '">указать →</a>', c.cost !== null ? 'из раздела «Товары»' : 'не указана — прибыль не посчитать');
      if (c.profit_unit !== null && c.profit_unit !== undefined) {
        calc += '<div class="kv total"><span>Прибыль с 1 шт.</span><b class="' + (c.profit_unit < 0 ? 'neg' : 'pos') + '">' + signed(c.profit_unit) + '</b></div>';
      }
      if (o.profit !== null && o.profit !== undefined && (c.qty || 1) > 1) {
        calc += '<div class="kv total"><span>Прибыль по отправлению</span><b class="' + (o.profit < 0 ? 'neg' : 'pos') + '">' + signed(o.profit) + '</b></div>';
      }
      calc += '<p class="small muted" style="margin-top:8px">Оценка по тарифам Ozon. Точные удержания — в начислениях Ozon (раздел «Финансы»).</p>';
    }

    var box = document.getElementById('orderModal');
    box.querySelector('.modal-body').innerHTML = head + '<div class="m-calc">' + calc + '</div>' +
      '<div class="m-grid"><div>' + order + prices + '</div><div>' + goods + '</div></div>';
    box.querySelector('.modal-card').scrollTop = 0;
    box.classList.add('open');
    document.body.classList.add('modal-open');
  }
  function closeOrder() {
    var box = document.getElementById('orderModal');
    if (box) box.classList.remove('open');
    document.body.classList.remove('modal-open');
  }
  (function setupModal() {
    var box = document.createElement('div');
    box.id = 'orderModal';
    box.className = 'modal';
    box.innerHTML = '<div class="modal-card" role="dialog" aria-modal="true"><button class="modal-x" type="button" aria-label="Закрыть">×</button><div class="modal-body"></div></div>';
    document.body.appendChild(box);
    box.addEventListener('click', function (e) { if (e.target === box || e.target.closest('.modal-x')) closeOrder(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeOrder(); });
    listEl.addEventListener('click', function (e) {
      if (e.target.closest('a')) return;
      var el = e.target.closest('.order[data-id]');
      if (!el || !orders[el.getAttribute('data-id')]) return;
      try {
        openOrder(orders[el.getAttribute('data-id')]);
      } catch (err) {
        toast('Не удалось открыть заказ: ' + err.message);
      }
    });
    listEl.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') return;
      var el = e.target.closest('.order[data-id]');
      if (el && orders[el.getAttribute('data-id')]) openOrder(orders[el.getAttribute('data-id')]);
    });
  })();

  function emptyState() {
    var hint = f.q || f.status || f.scheme ? 'Попробуйте изменить фильтры.' : 'Новые заказы появятся здесь автоматически — обновление раз в несколько минут.';
    listEl.innerHTML = '<div class="empty"><div class="ico"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.7l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.7l7 4a2 2 0 0 0 2 0l7-4a2 2 0 0 0 1-1.7z"/></svg></div><h3>Отправлений пока нет</h3><p>' + hint + '</p></div>';
  }

  function renderKpi(k) {
    if (!k) return;
    // Выбран один магазин — его валюта
    var sc = cfg.storeCur && f.store ? cfg.storeCur[f.store] : null;
    if (sc && sc !== CUR) { return withCur({ cur: sc }, function () { renderKpiInner(k); }); }
    renderKpiInner(k);
  }
  function renderKpiInner(k) {
    var set = function (key, val) { var el = document.querySelector('[data-k="' + key + '"]'); if (el) el.textContent = val; };
    set('orders', k.orders.toLocaleString('ru-RU'));
    set('orders_sum', money(k.orders_sum));
    set('buyout', k.buyout.toLocaleString('ru-RU'));
    set('buyout_sum', money(k.buyout_sum) + (k.returns ? ' · ' + k.buyout_gross + ' − ' + k.returns + ' возвр.' : ''));
    set('cancel', k.cancel.toLocaleString('ru-RU'));
    set('cancel_pct', k.orders_all ? Math.round(k.cancel * 100 / k.orders_all) + '% от заказов' : ' ');
    set('returns', k.returns.toLocaleString('ru-RU'));
    set('avg', money(k.avg));
    if (k.profit) {
      var p = k.profit, el = document.querySelector('[data-k="profit"]');
      if (el) {
        el.textContent = (p.buyout < 0 ? '−' : '') + money(Math.abs(p.buyout));
        el.style.color = p.buyout < 0 ? 'var(--bad)' : '';
      }
      set('profit_sub', p.no_cost_items
        ? 'нет себестоимости у ' + p.no_cost_items + ' тов. →'
        : 'по всем заказам ≈ ' + (p.orders < 0 ? '−' : '') + money(Math.abs(p.orders)));
    }
  }

  function renderChart(c) {
    var svg = $('chart');
    if (!svg || !c) return;
    $('chartTitle').textContent = c.hourly ? 'Заказы по часам' : 'Заказы по дням';
    var pts = c.points || [];
    var W = 300, H = 150, pad = 18;
    var max = Math.max.apply(null, pts.map(function (p) { return p.count; }).concat([1]));
    var bw = pts.length ? (W - 4) / pts.length : W;
    var html = '';
    pts.forEach(function (p, i) {
      var h = Math.round((H - pad - 6) * p.count / max);
      var x = 2 + i * bw;
      html += '<rect class="bar" x="' + (x + bw * 0.15).toFixed(1) + '" y="' + (H - pad - h) + '" width="' + Math.max(1, bw * 0.7).toFixed(1) +
        '" height="' + Math.max(h, p.count ? 2 : 0) + '" rx="2"><title>' + esc(p.label) + ': ' + p.count + ' шт · ' + money(p.sum) + '</title></rect>';
      var every = Math.ceil(pts.length / 6);
      if (i % every === 0) html += '<text x="' + (i === 0 ? x : x + bw / 2).toFixed(1) + '" y="' + (H - 4) + '" text-anchor="' + (i === 0 ? 'start' : 'middle') + '">' + esc(p.label) + '</text>';
    });
    svg.innerHTML = html;
  }

  function renderTop(top) {
    var el = $('top');
    if (!el) return;
    if (!top || !top.length) { el.innerHTML = '<div class="muted small">Нет данных</div>'; return; }
    el.innerHTML = top.map(function (t) {
      var img = t.photo ? '<img src="' + esc(t.photo) + '" alt="" style="width:34px;height:44px;object-fit:cover;border-radius:6px" loading="lazy" referrerpolicy="no-referrer">'
        : '<div style="width:34px;height:44px;border-radius:6px;background:var(--surface-2)"></div>';
      return '<div class="top-item">' + img + '<div style="min-width:0;flex:1"><div class="t-title">' + esc(t.title || ('SKU ' + (t.sku || t.nm_id))) +
        '</div><div class="muted small">' + esc(t.article || ('SKU ' + (t.sku || t.nm_id))) + '</div></div><div style="text-align:right"><b>' + t.cnt +
        ' шт</b><div class="muted small">' + money(t.total) + '</div></div></div>';
    }).join('');
  }

  function renderSync(s) {
    if (!s) return;
    lastSync = s.last;
    var box = $('syncAlerts');
    var html = '';
    if (s.loading) html += '<div class="alert alert-info">Идёт первичная загрузка отправлений из Ozon. За 31 день это может занять несколько минут — лента обновится сама.</div>';
    (s.errors || []).forEach(function (e) { html += '<div class="alert alert-error">' + esc(e) + ' <a href="/app/stores">Магазины →</a></div>'; });
    box.innerHTML = html;
    updateLive();
  }

  function updateLive() {
    var el = $('liveText'), live = $('live');
    if (!lastSync) { el.textContent = 'Ожидаем первую синхронизацию'; live.classList.add('off'); return; }
    var d = parseDate(lastSync);
    var min = Math.floor((Date.now() - d.getTime()) / 60000);
    el.textContent = 'Ozon: обновлено ' + (min < 1 ? 'только что' : min + ' мин назад');
    live.classList.toggle('off', min > Math.max(5, cfg.syncMin * 3));
  }

  function load() {
    loading = true;
    api('/api/oz/feed').then(function (data) {
      orders = {};
      listEl.innerHTML = '';
      data.orders.forEach(function (o) { orders[o.id] = o; listEl.appendChild(renderOrder(o)); });
      if (!data.orders.length) emptyState();
      lastOrder = data.orders[data.orders.length - 1] || null;
      $('moreWrap').classList.toggle('hidden', !data.has_more);
      renderKpi(data.kpi); renderChart(data.chart); renderTop(data.top); renderSync(data.sync);
      since = data.server_time;
      syncUrl();
    }).catch(function () { toast('Не удалось загрузить заказы'); })
      .then(function () { loading = false; schedule(); });
  }

  function loadMore() {
    if (!lastOrder) return;
    var btn = $('moreBtn');
    btn.disabled = true;
    api('/api/oz/feed', { before_id: lastOrder.id, before_date: lastOrder.created_at }).then(function (data) {
      data.orders.forEach(function (o) {
        if (orders[o.id]) return;
        orders[o.id] = o; listEl.appendChild(renderOrder(o));
      });
      lastOrder = data.orders[data.orders.length - 1] || lastOrder;
      $('moreWrap').classList.toggle('hidden', !data.has_more);
    }).catch(function () { toast('Ошибка загрузки'); }).then(function () { btn.disabled = false; });
  }

  function poll() {
    if (loading || !since || document.hidden) { schedule(); return; }
    api('/api/oz/feed/updates', { since: since }).then(function (data) {
      since = data.server_time;
      var fresh = 0;
      data.orders.slice().reverse().forEach(function (o) {
        var existing = listEl.querySelector('[data-id="' + o.id + '"]');
        var el = renderOrder(o);
        if (existing) {
          if (orders[o.id] && orders[o.id].status !== o.status) el.classList.add('fresh');
          existing.replaceWith(el);
        } else {
          var empty = listEl.querySelector('.empty');
          if (empty) listEl.innerHTML = '';
          // вставляем по дате заказа
          var placed = false;
          var nodes = listEl.querySelectorAll('.order');
          for (var i = 0; i < nodes.length; i++) {
            var other = orders[nodes[i].getAttribute('data-id')];
            if (other && other.created_at <= o.created_at) { listEl.insertBefore(el, nodes[i]); placed = true; break; }
          }
          if (!placed) {
            if (lastOrder && o.created_at < lastOrder.created_at) return; // старый заказ — появится при «Показать ещё»
            listEl.appendChild(el);
          }
          el.classList.add('fresh');
          if (o.status === 'created') fresh++;
        }
        orders[o.id] = o;
        setTimeout(function () { el.classList.remove('fresh'); }, 6000);
      });
      if (data.kpi) renderKpi(data.kpi);
      renderSync(data.sync);
      if (fresh) notifyNew(fresh, data.orders[0]);
    }).catch(function () {}).then(schedule);
  }

  function schedule() {
    clearTimeout(pollTimer);
    pollTimer = setTimeout(poll, 20000);
  }

  // Звук и браузерные уведомления
  var audioCtx;
  function beep() {
    try {
      audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)();
      [880, 1320].forEach(function (freq, i) {
        var o = audioCtx.createOscillator(), g = audioCtx.createGain();
        o.type = 'sine'; o.frequency.value = freq;
        g.gain.setValueAtTime(0.0001, audioCtx.currentTime + i * 0.16);
        g.gain.exponentialRampToValueAtTime(0.25, audioCtx.currentTime + i * 0.16 + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, audioCtx.currentTime + i * 0.16 + 0.15);
        o.connect(g); g.connect(audioCtx.destination);
        o.start(audioCtx.currentTime + i * 0.16); o.stop(audioCtx.currentTime + i * 0.16 + 0.16);
      });
    } catch (e) {}
  }
  function notifyNew(n, o) {
    var text = n === 1 ? 'Новый заказ: ' + (o ? o.title + ' · ' + money(o.price) : '') : 'Новых заказов: ' + n;
    toast(text);
    if (soundOn) beep();
    if (soundOn && 'Notification' in window && Notification.permission === 'granted' && document.hidden) {
      try { new Notification('Лента заказов Ozon', { body: text, icon: '/assets/img/favicon.svg' }); } catch (e) {}
    }
    document.title = '(' + n + ') ' + document.title.replace(/^\(\d+\)\s*/, '');
  }
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) { document.title = document.title.replace(/^\(\d+\)\s*/, ''); poll(); }
  });

  var soundBtn = $('soundBtn');
  var BELL = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>';
  var BELL_OFF = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M13.7 21a2 2 0 0 1-3.4 0"/><path d="M18.6 13A17.9 17.9 0 0 1 18 8"/><path d="M6.3 6.3A6 6 0 0 0 6 8c0 7-3 9-3 9h14"/><path d="M18 8a6 6 0 0 0-9.3-5"/><path d="M1 1l22 22"/></svg>';
  function paintSound() { soundBtn.innerHTML = soundOn ? BELL : BELL_OFF; soundBtn.title = soundOn ? 'Звук включён' : 'Звук выключен'; }
  paintSound();
  soundBtn.addEventListener('click', function () {
    soundOn = !soundOn;
    store.set('lz-sound', soundOn ? '1' : '0');
    paintSound();
    if (soundOn) {
      beep();
      if ('Notification' in window && Notification.permission === 'default') Notification.requestPermission();
    }
    toast(soundOn ? 'Звук и уведомления включены' : 'Звук выключен');
  });

  // Фильтры
  function syncUrl() {
    var qs = query();
    history.replaceState(null, '', '/app?' + qs);
    var exp = $('exportBtn');
    if (exp) exp.href = '/app/ozon/export?' + qs;
  }
  document.querySelectorAll('.seg[data-filter]').forEach(function (seg) {
    seg.addEventListener('click', function (e) {
      var b = e.target.closest('button');
      if (!b) return;
      seg.querySelectorAll('button').forEach(function (x) { x.classList.toggle('on', x === b); });
      f[seg.getAttribute('data-filter')] = b.getAttribute('data-value');
      $('customDates').classList.toggle('on', f.period === 'custom');
      load();
    });
  });
  ['dateFrom', 'dateTo'].forEach(function (id) { var el = $(id); if (el) el.addEventListener('change', load); });
  var storeSel = $('storeSel');
  if (storeSel) storeSel.addEventListener('change', function () { f.store = parseInt(storeSel.value, 10) || 0; load(); });
  $('schemeSel').addEventListener('change', function () { f.scheme = this.value; load(); });
  var qTimer;
  $('q').addEventListener('input', function () {
    var v = this.value.trim();
    clearTimeout(qTimer);
    qTimer = setTimeout(function () { f.q = v; load(); }, 400);
  });
  $('moreBtn').addEventListener('click', loadMore);

  // Обновляем «N мин назад» раз в 30 секунд
  setInterval(function () {
    listEl.querySelectorAll('[data-time]').forEach(function (el) { el.textContent = ago(el.getAttribute('data-time')); });
    updateLive();
  }, 30000);

  load();
})();
