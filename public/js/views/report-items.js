/* 模块: views/report-items
   职责: 报工表单草稿状态、订单选项缓存、明细行渲染
   依赖: core/* ui/*
   导出: draft orderOptionCache amountOf newItem orderCacheKey loadOrderOptions orderOptionsOf currentReportDate orderFitsDate processCellHtml orderCellHtml ocrBarHtml procDescHtml itemRowHtml duplicateRowIndex findDraftDuplicate
   注意: 仅被 report-form 使用，改动需同步明细表头 */
'use strict';

let draft = null;
let orderOptionCache = new Map();

function amountOf(it) {
  return round2((Number(it.qty) || 0) * (Number(it.price) || 0));
}

function newItem(part) {
  const ps = partProcesses(part);
  return {
    key: uid(),
    partId: part ? part.id : '',
    process: ps.length ? ps[0].name : '',
    qty: 1,
    price: ps.length ? ps[0].price : '',
    orderId: '',
    orderTouched: false,
  };
}

/* 同一张报工单内，同一零件 + 同一工序只能有一行。
   返回冲突行下标，-1 表示不重复。 */
function duplicateRowIndex(partId, process, exceptIdx) {
  if (!partId) return -1;
  const key = String(process || '');
  return draft.items.findIndex(
    (it, i) => i !== exceptIdx && it.partId === partId && String(it.process || '') === key
  );
}

function findDraftDuplicate() {
  for (let i = 0; i < draft.items.length; i++) {
    const it = draft.items[i];
    if (!it.partId) continue;
    const j = duplicateRowIndex(it.partId, it.process, i);
    if (j >= 0 && j < i) return [j, i];
  }
  return null;
}

/* 订单下拉：按零件 + 工序远程查询，已报/剩余由服务端计算 */
function orderCacheKey(partId, process) {
  return `${draft && draft.id ? draft.id : ''}|${partId}`;
}

async function loadOrderOptions(partId, process) {
  const key = orderCacheKey(partId, process);
  if (orderOptionCache.has(key)) return orderOptionCache.get(key);
  /* 取该零件全部订单缓存起来，展示时再按“未完成 / 30 天内已完成”过滤 */
  const params = new URLSearchParams({ partId, limit: '100' });
  if (draft && draft.id) params.set('excludeReportId', draft.id);
  let items = [];
  try {
    const data = await api('GET', 'api.php?action=orders.search&' + params.toString());
    items = (data.items || []).slice();
    /* 未报满的排前面，其次按日期、单号倒序 */
    items.sort((a, b) => {
      const fa = orderRemaining(a) > 0 ? 0 : 1;
      const fb = orderRemaining(b) > 0 ? 0 : 1;
      if (fa !== fb) return fa - fb;
      const da = String(a.date || '');
      const db = String(b.date || '');
      if (da !== db) return db.localeCompare(da);
      return String(b.no || '').localeCompare(String(a.no || ''));
    });
  } catch (err) {
    if (err.status !== 401) toast(err.message, 'err');
  }
  orderOptionCache.set(key, items);
  return items;
}

/* 已完成订单只保留最近 30 天；未完成订单不受日期限制 */
function orderWithinDays(order, days) {
  const d = String(order && order.date ? order.date : '');
  if (!/^\d{4}-\d{2}-\d{2}$/.test(d)) return true;
  const t = new Date(d + 'T00:00:00').getTime();
  if (isNaN(t)) return true;
  return Date.now() - t <= days * 86400000;
}

/* 当前报工日期：以表单里的日期为准，避免切换日期后订单选项未刷新 */
function currentReportDate() {
  const el = document.getElementById('rDate');
  const v = el && el.value ? el.value : draft && draft.date ? draft.date : '';
  return /^\d{4}-\d{2}-\d{2}$/.test(v) ? v : '';
}

/* 报工只能并入订单日期不晚于报工日期的订单 */
function orderFitsDate(order, date) {
  const d = String(order && order.date ? order.date : '');
  if (!date || !/^\d{4}-\d{2}-\d{2}$/.test(d)) return true;
  return d <= date;
}

function orderOptionsOf(it) {
  const all = orderOptionCache.get(orderCacheKey(it.partId, it.process)) || [];
  const date = currentReportDate();
  return all.filter((o) => {
    if (it.orderId && o.id === it.orderId) return true;
    /* 工序必须与当前行一致，避免把零件的其他工序订单列进来 */
    if (String(o.process || '') !== String(it.process || '')) return false;
    if (!orderFitsDate(o, date)) return false;
    if (orderRemaining(o) > 0) return true;
    return orderWithinDays(o, 30);
  });
}

function processCellHtml(it, part) {
  const ps = partProcesses(part);
  if (!ps.length) {
    return `<input class="input" data-f="process" value="${esc(it.process || '')}" placeholder="工序" autocomplete="off">`;
  }
  const names = ps.map((x) => x.name);
  if (it.process && !names.includes(it.process)) names.unshift(it.process);
  return `<select class="select" data-f="process">${names
    .map((n) => {
      const p = ps.find((x) => x.name === n);
      const label = p ? `${n}（${money(p.price)}）` : n;
      return `<option value="${esc(n)}" ${n === it.process ? 'selected' : ''}>${esc(label)}</option>`;
    })
    .join('')}</select>`;
}

function orderCellHtml(it) {
  const orders = orderOptionsOf(it);
  const selected = orders.find((o) => o.id === it.orderId);
  let hint = '保存时按零件与工序自动并入未报满订单，没有则新建';
  let warn = false;
  if (selected) {
    const rem = orderRemaining(selected);
    hint = `剩余 ${fmtQty(rem)} / 共 ${fmtQty(selected.qty)}`;
    if (Number(it.qty) > rem) {
      hint += ' · 超出';
      warn = true;
    }
  } else if (it.orderId) {
    hint = '订单不可用，保存时自动处理';
    warn = true;
  }
  /* 已有订单排在“自动新建”前面，有未完成订单时优先展示 */
  const opts = orders.map((o) => {
    const rem = orderRemaining(o);
    const proc = o.process ? o.process : '无工序';
    const left = rem < 0 ? `超 ${fmtQty(-rem)}` : `剩 ${fmtQty(rem)}`;
    const label = `${o.no}（${proc} · ${left}/共 ${fmtQty(o.qty)}）`;
    return `<option value="${o.id}" ${o.id === it.orderId ? 'selected' : ''}>${esc(label)}</option>`;
  });
  opts.push(`<option value="" ${!it.orderId ? 'selected' : ''}>自动新建（不指定订单）</option>`);
  if (it.orderId && !selected) {
    opts.push(`<option value="${esc(it.orderId)}" selected>${esc(it.orderId)}</option>`);
  }
  return `<div class="order-cell"><select class="select" data-f="order">${opts.join('')}</select><div class="order-hint ${
    warn ? 'warn' : ''
  }">${esc(hint)}</div></div>`;
}

function ocrBarHtml() {
  const list = ocrPlugins();
  const plugin = activeOcrPlugin();
  const engineCtl =
    list.length > 1
      ? `<select class="select ocr-engine" id="ocrEngineSel" title="切换识别引擎">${list
          .map(
            (p) =>
              `<option value="${esc(p.id)}" ${plugin && p.id === plugin.id ? 'selected' : ''}>${esc(p.name)}${
                isFusionPlugin(p) ? ' · 融合' : ''
              }</option>`
          )
          .join('')}</select>`
      : `<span>${plugin ? esc(plugin.name) : '——'}</span>`;
  return `<div class="ocr-bar">
      <button type="button" class="ocr-main" id="ocrBtn" ${plugin ? '' : 'disabled'}>
        <span class="ocr-ic">${icon('camera', 22)}</span>
        <span class="ocr-txt">
          <b>拍照识别报工单</b>
          <i>${plugin ? '自动填充日期、零件、工序、数量' : '未启用识别插件，请先在「识别设置」中启用'}</i>
        </span>
      </button>
      <div class="ocr-meta">
        ${engineCtl}
        <a class="ocr-link" href="#/settings">识别设置</a>
      </div>
    </div>
    <div class="ocr-result" id="ocrResult" hidden></div>`;
}

function procDescHtml(part) {
  if (!part) return '';
  const ps = partProcesses(part).filter((x) => String(x.desc || '').trim() !== '');
  if (!ps.length) return '';
  return `<div class="pdc">
    <button type="button" class="pdc-toggle">
      <span class="pdc-t-left">${icon('clipboard', 15)}<b>该零件工序说明</b><span class="pdc-hint">· ${ps.length} 道 · 点击展开</span></span>
      <span class="pdc-caret">▾</span>
    </button>
    <div class="pdc-panel">${ps
      .map(
        (x) => `<div class="pdc-row"><div class="pdc-proc">${esc(x.name)}</div><div class="pdc-desc">${esc(x.desc)}</div></div>`
      )
      .join('')}</div>
  </div>`;
}

function itemRowHtml(it, idx) {
  const part = partCache.get(it.partId) || null;
  const label = part ? partLabel(part) : '';
  const qty = it.qty === '' || it.qty === null || it.qty === undefined ? '' : it.qty;
  const price = it.price === '' || it.price === null || it.price === undefined ? '' : it.price;
  return `<div class="item-row" data-idx="${idx}">
    <div class="f f-part"><div class="f-label">零件</div>${comboHtml(label)}</div>
    <div class="f f-proc"><div class="f-label">工序</div>${processCellHtml(it, part)}</div>
    <div class="f"><div class="f-label">数量</div>
      <input class="input num" data-f="qty" type="number" inputmode="decimal" min="0" step="any" value="${esc(qty)}" placeholder="0">
    </div>
    <div class="f"><div class="f-label">单价（元）</div>
      <input class="input num" data-f="price" type="number" inputmode="decimal" min="0" step="0.01" value="${esc(price)}" placeholder="0.00">
    </div>
    <div class="f f-amount"><div class="f-label">金额</div><div class="amount-val">${money(amountOf(it))}</div></div>
    <div class="f f-order"><div class="f-label">订单</div>${orderCellHtml(it)}</div>
    <button type="button" class="icon-btn danger del" data-del title="删除本行" aria-label="删除本行">${icon('x', 16)}</button>
  </div>${procDescHtml(part)}`;
}
