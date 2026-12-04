/* 模块: features/reconcile
   职责: 汇总表核对的前端状态、照片识别、明细校正表、差异表渲染
   依赖: core/* ui/* features/image
   导出: recStatus recSummaryPlugin recLoadWorkers recNewDraft recDraftRow recAddRows recPaintRows recRowIssue recSaveDraft recParsePaste recDiffHtml recGroupRows
   注意: 状态对象 recDraft 只在新建页使用，明细在保存前仅存在于内存 */
'use strict';

/* ==================================================================== 状态 */

const REC_STATUS = {
  ok: { label: '一致', cls: 'ok' },
  qty_diff: { label: '数量不符', cls: 'warn' },
  amount_diff: { label: '金额不符', cls: 'warn' },
  qty_amount_diff: { label: '数量与金额不符', cls: 'bad' },
  price_diff: { label: '单价不符', cls: 'warn' },
  process_diff: { label: '工序名称不同', cls: 'info' },
  other_diff: { label: '多项不符', cls: 'bad' },
  missing_system: { label: '照片有 · 系统无', cls: 'bad' },
  missing_photo: { label: '系统有 · 照片无', cls: 'bad' },
};

let recList = [];
let recWorkers = [];
let recDraft = null;
let recDetail = null;
let recRunIndex = 0;
let recFilter = 'all';
let recBusy = false;

function recStatus(status) {
  return REC_STATUS[status] || { label: status || '未知', cls: 'info' };
}

function recSignedMoney(v) {
  const n = Number(v) || 0;
  return `${n > 0 ? '+' : ''}¥${n.toFixed(2)}`;
}

/* 已启用且声明汇总表识别能力的插件 */
function recSummaryPlugin() {
  return (state.plugins || []).find((p) => p.enabled && (p.capabilities || []).includes('report.summary.ocr')) || null;
}

async function recLoadWorkers() {
  try {
    const data = await api('GET', 'api.php?action=reconcile.workers');
    recWorkers = data.items || [];
  } catch {
    recWorkers = [];
  }
}

function recWorkerOptions() {
  return recWorkers.map((w) => `<option value="${esc(w.worker)}">${esc(w.worker)}（${fmtQty(w.count)} 单）</option>`).join('');
}

/* ==================================================================== 新建批次 */

function recNewDraft() {
  return {
    worker: '',
    from: monthStartOf(todayStr()),
    to: monthEndOf(todayStr()),
    title: '',
    images: [],
    rows: [],
    photoQty: '',
    photoAmount: '',
  };
}

function recDraftRow(r) {
  return {
    date: r && r.date ? String(r.date) : '',
    partNo: r && r.partNo ? String(r.partNo) : '',
    process: r && r.process ? String(r.process) : '',
    qty: r && r.qty !== undefined && r.qty !== null && r.qty !== '' ? String(r.qty) : '',
    price: r && r.price !== undefined && r.price !== null && r.price !== '' ? String(r.price) : '',
    amount: r && r.amount !== undefined && r.amount !== null && r.amount !== '' ? String(r.amount) : '',
    page: r && Number(r.page) > 0 ? Number(r.page) : 1,
  };
}

function recAddRows(list, page) {
  (list || []).forEach((r) => {
    recDraft.rows.push(recDraftRow(Object.assign({}, r, { page: page || r.page || 1 })));
  });
}

/* 行内待补全提示：缺日期 / 图号 / 数量，或数量 × 单价与金额不符 */
function recRowIssue(row) {
  if (!row.date) return '缺日期';
  if (!row.partNo) return '缺图号';
  if (!(Number(row.qty) > 0)) return '缺数量';
  const price = row.price === '' ? null : Number(row.price);
  const amount = row.amount === '' ? null : Number(row.amount);
  if (price !== null && amount !== null && Math.abs(round2(Number(row.qty) * price) - amount) > 0.005) {
    return '数量×单价≠金额';
  }
  return '';
}

function recBadRows() {
  return recDraft.rows.filter((r) => recRowIssue(r) === '缺日期' || recRowIssue(r) === '缺图号' || recRowIssue(r) === '缺数量');
}

function recRowsTableHtml() {
  if (!recDraft.rows.length) {
    return `<tr><td colspan="8" class="empty-cell">还没有明细：可上传照片识别、从表格粘贴，或手动添加一行</td></tr>`;
  }
  return recDraft.rows
    .map((r, i) => {
      const issue = recRowIssue(r);
      return `<tr data-rec-row="${i}" class="${issue ? 'is-bad' : ''}">
        <td><input class="input rec-in" type="date" data-f="date" value="${esc(r.date)}" title="${esc(issue || '')}"></td>
        <td><input class="input rec-in" data-f="partNo" value="${esc(r.partNo)}" placeholder="图号" autocomplete="off"></td>
        <td><input class="input rec-in" data-f="process" value="${esc(r.process)}" placeholder="工序" autocomplete="off"></td>
        <td><input class="input rec-in num" data-f="qty" inputmode="decimal" value="${esc(r.qty)}" placeholder="0"></td>
        <td><input class="input rec-in num" data-f="price" inputmode="decimal" value="${esc(r.price)}" placeholder="0.00"></td>
        <td><input class="input rec-in num" data-f="amount" inputmode="decimal" value="${esc(r.amount)}" placeholder="0.00"></td>
        <td class="rec-page">${esc(r.page || 1)}</td>
        <td><button type="button" class="icon-btn" data-act="rec-row-del" data-i="${i}" title="删除本行">${icon('trash', 15)}</button></td>
      </tr>`;
    })
    .join('');
}

function recPaintRows() {
  const tbody = $('#recRows');
  if (!tbody) return;
  tbody.innerHTML = recRowsTableHtml();
  recUpdateTotals();
}

function recUpdateTotals() {
  const rows = recDraft.rows;
  let qty = 0;
  let amount = 0;
  rows.forEach((r) => {
    qty += Number(r.qty) || 0;
    amount += Number(r.amount) || 0;
  });
  const rowCount = $('#recRowCount');
  if (rowCount) rowCount.textContent = `${rows.length} 行`;
  const sumQty = $('#recSumQty');
  if (sumQty) sumQty.textContent = fmtQty(round2(qty));
  const sumAmount = $('#recSumAmount');
  if (sumAmount) sumAmount.textContent = money(amount);
  const dupTip = $('#recDupTip');
  if (dupTip) {
    const seen = {};
    let dup = 0;
    rows.forEach((r) => {
      if (!r.partNo || !r.qty) return;
      const key = [r.date, r.partNo, r.process, r.qty, r.price, r.amount].join('|');
      if (seen[key]) dup++;
      else seen[key] = 1;
    });
    dupTip.textContent = dup ? `有 ${dup} 行与其他行完全相同，如确为原表多行请保留` : '';
    dupTip.hidden = !dup;
  }
  $$('[data-rec-row]').forEach((tr) => {
    const i = Number(tr.dataset.recRow);
    const issue = rows[i] ? recRowIssue(rows[i]) : '';
    tr.classList.toggle('is-bad', !!issue);
    const dateInput = tr.querySelector('[data-f="date"]');
    if (dateInput) dateInput.title = issue;
  });
}

/* 表格粘贴：按 Tab 分隔，列顺序为 日期 图号 工序 数量 单价 金额；首列不是日期时按无日期处理 */
function recNormDate(s) {
  const t = String(s || '').trim();
  if (/^\d{4}-\d{2}-\d{2}$/.test(t)) return t;
  let m = t.match(/(\d{4})\s*[-\/.年]\s*(\d{1,2})\s*[-\/.月]\s*(\d{1,2})/);
  if (m) {
    return `${m[1]}-${String(Number(m[2])).padStart(2, '0')}-${String(Number(m[3])).padStart(2, '0')}`;
  }
  m = t.match(/^(\d{1,2})\s*[-\/.]\s*(\d{1,2})$/);
  if (m) {
    return `${new Date().getFullYear()}-${String(Number(m[1])).padStart(2, '0')}-${String(Number(m[2])).padStart(2, '0')}`;
  }
  return '';
}

function recParsePaste(text) {
  const rows = [];
  String(text || '')
    .split(/\r?\n/)
    .forEach((line) => {
      const raw = line.trim();
      if (!raw) return;
      if (/^(日期|合计|小计|总计|序号|报工人)/.test(raw)) return;
      const cells = raw.split('\t').map((s) => s.trim());
      if (cells.length < 2) return;
      let i = 0;
      let date = '';
      const d = recNormDate(cells[0]);
      if (d) {
        date = d;
        i = 1;
      }
      const row = recDraftRow({
        date,
        partNo: cells[i] || '',
        process: cells[i + 1] || '',
        qty: cells[i + 2] || '',
        price: cells[i + 3] || '',
        amount: cells[i + 4] || '',
        page: 1,
      });
      if (row.partNo || Number(row.qty) > 0) rows.push(row);
    });
  return rows;
}

/* 新增照片：压缩后保留 dataURL，最多 10 张 */
async function recAddFiles(files) {
  const list = Array.from(files || []).filter((f) => f.type && f.type.startsWith('image/'));
  if (!list.length) return;
  const room = 10 - recDraft.images.length;
  if (room <= 0) {
    toast('最多上传 10 张照片', 'err');
    return;
  }
  for (const f of list.slice(0, room)) {
    try {
      const dataUrl = await compressImage(f, 2000);
      recDraft.images.push({ dataUrl, page: recDraft.images.length + 1 });
    } catch (err) {
      toast(err.message || '图片读取失败', 'err');
    }
  }
  recPaintImages();
}

function recPaintImages() {
  const box = $('#recImages');
  if (!box) return;
  if (!recDraft.images.length) {
    box.innerHTML = '<div class="rec-upload-empty">还没有照片</div>';
    return;
  }
  box.innerHTML = recDraft.images
    .map(
      (img, i) => `<figure class="rec-thumb">
        <img src="${esc(img.dataUrl)}" alt="第 ${i + 1} 页">
        <figcaption>第 ${i + 1} 页</figcaption>
        <button type="button" class="rec-thumb-del" data-act="rec-img-del" data-i="${i}" title="移除">×</button>
      </figure>`
    )
    .join('');
}

/* 逐张识别，任何一张失败都继续，最后汇总提示 */
async function recRunOcr(onProgress) {
  const plugin = recSummaryPlugin();
  if (!plugin) {
    toast('未安装或未启用「汇总表识别」插件，请先到插件市场安装，或粘贴明细手工录入', 'err');
    return false;
  }
  const images = recDraft.images.slice();
  if (!images.length) {
    toast('请先上传汇总表照片', 'err');
    return false;
  }
  const problems = [];
  for (let i = 0; i < images.length; i++) {
    if (onProgress) onProgress(i + 1, images.length);
    try {
      const data = await api('POST', 'api.php?action=reconcile.ocr', { image: images[i].dataUrl });
      recAddRows(data.rows || [], images[i].page);
      /* 多页汇总表的合计通常在最后一页，后识别的合计覆盖前面的分页小计 */
      if (data.total && data.total.qty !== null && data.total.qty !== undefined) {
        recDraft.photoQty = String(data.total.qty);
      }
      if (data.total && data.total.amount !== null && data.total.amount !== undefined) {
        recDraft.photoAmount = String(data.total.amount);
      }
      (data.warnings || []).forEach((w) => problems.push(`第 ${i + 1} 张：${w}`));
    } catch (err) {
      if (err.status === 401) return false;
      problems.push(`第 ${i + 1} 张识别失败：${err.message}`);
    }
  }
  recPaintRows();
  recPaintImages();
  const qtyInput = $('#recPhotoQty');
  if (qtyInput) qtyInput.value = recDraft.photoQty;
  const amtInput = $('#recPhotoAmount');
  if (amtInput) amtInput.value = recDraft.photoAmount;
  if (problems.length) toast(problems.slice(0, 2).join('；'), 'err');
  else toast('识别完成，请核对明细', '');
  return true;
}

async function recSaveDraft(btn) {
  if (recBusy) return;
  if (!recDraft.worker.trim()) {
    toast('请先选择或填写报工人', 'err');
    return;
  }
  if (!recDraft.rows.length) {
    toast('请先录入汇总表明细', 'err');
    return;
  }
  const bad = recBadRows();
  if (bad.length) {
    const ok = await confirmDialog({
      title: '还有待补全的明细',
      message: `有 ${bad.length} 行缺少日期、图号或数量，这些行不会参与比对。仍要保存吗？`,
      okText: '仍要保存',
    });
    if (!ok) return;
  }
  recBusy = true;
  if (btn) {
    btn.disabled = true;
    btn.textContent = '保存中…';
  }
  try {
    const payload = {
      worker: recDraft.worker.trim(),
      from: recDraft.from || '',
      to: recDraft.to || '',
      title: recDraft.title.trim(),
      photoTotal: { qty: recDraft.photoQty, amount: recDraft.photoAmount },
      rows: recDraft.rows.map((r) => ({
        date: r.date,
        partNo: r.partNo,
        process: r.process,
        qty: r.qty === '' ? 0 : Number(r.qty),
        price: r.price === '' ? null : Number(r.price),
        amount: r.amount === '' ? null : Number(r.amount),
        page: r.page,
      })),
      newImages: recDraft.images.map((i) => i.dataUrl),
    };
    const data = await api('POST', 'api.php?action=reconcile.save', payload);
    location.hash = `#/reconcile/${data.id}`;
  } catch (err) {
    if (err.status !== 401) toast(err.message, 'err');
  } finally {
    recBusy = false;
    if (btn) {
      btn.disabled = false;
      btn.textContent = '保存并比对';
    }
  }
}

/* ==================================================================== 差异渲染 */

function recFilteredGroups(run, filter) {
  const groups = (run && run.groups) || [];
  if (filter === 'diff') return groups.filter((g) => g.status !== 'ok');
  if (filter === 'ok') return groups.filter((g) => g.status === 'ok');
  if (filter === 'photoOnly') return groups.filter((g) => g.status === 'missing_system');
  if (filter === 'systemOnly') return groups.filter((g) => g.status === 'missing_photo');
  return groups;
}

function recGroupRows(run, filter) {
  const groups = recFilteredGroups(run, filter);
  if (!groups.length) {
    return `<tr><td colspan="10" class="empty-cell">没有符合条件的明细</td></tr>`;
  }
  return groups
    .map((g, i) => {
      const st = recStatus(g.status);
      const proc = g.systemProcess && g.systemProcess !== g.photoProcess
        ? `${esc(g.photoProcess || '—')} → ${esc(g.systemProcess)}`
        : esc(g.photoProcess || g.systemProcess || '—');
      const priceNote = g.status === 'price_diff'
        ? `<div class="rec-sub">单价 ${g.photoPrice === null ? '—' : Number(g.photoPrice).toFixed(2)} → ${g.systemPrice === null ? '—' : Number(g.systemPrice).toFixed(2)}</div>`
        : '';
      return `<tr class="rec-g" data-rec-g="${i}">
          <td><span class="rec-chip ${st.cls}">${esc(st.label)}</span></td>
          <td class="nowrap">${esc(g.date)}</td>
          <td><div class="pname">${esc(g.partNo)}</div>${priceNote}</td>
          <td>${proc}</td>
          <td class="num">${g.status === 'missing_system' || g.status === 'missing_photo' ? '—' : fmtQty(g.photoQty)}</td>
          <td class="num">${g.status === 'missing_photo' ? fmtQty(g.systemQty) : g.status === 'missing_system' ? '—' : fmtQty(g.systemQty)}</td>
          <td class="num ${Math.abs(g.qtyDiff) > 0.005 ? 'rec-neg' : ''}">${Math.abs(g.qtyDiff) > 0.005 ? (g.qtyDiff > 0 ? '+' : '') + fmtQty(g.qtyDiff) : '—'}</td>
          <td class="num">${money(g.photoAmount)}</td>
          <td class="num">${money(g.systemAmount)}</td>
          <td class="num ${Math.abs(g.amountDiff) > 0.005 ? 'rec-neg' : ''}">${Math.abs(g.amountDiff) > 0.005 ? recSignedMoney(g.amountDiff) : '—'}</td>
        </tr>
        <tr class="rec-g-sub" data-rec-sub="${i}" hidden><td colspan="10">${recGroupDetail(g)}</td></tr>`;
    })
    .join('');
}

function recGroupDetail(g) {
  const sys = (g.systemRows || [])
    .map(
      (r) => `<a class="rec-link" href="#/reports/${esc(r.reportId)}/edit">${esc(r.reportNo || '报工单')}</a>
        <span class="rec-detail-line">${esc(r.process || '—')} · ${fmtQty(r.qty)} 件 × ${r.price === null ? '—' : Number(r.price).toFixed(2)} = ${money(r.amount)}</span>`
    )
    .join('');
  const photo = (g.photoRows || [])
    .map((r) => `<span class="rec-detail-line">第 ${esc(r.page || 1)} 页：${fmtQty(r.qty)} 件${r.price === null ? '' : ' × ' + Number(r.price).toFixed(2)}${r.amount === null ? '' : ' = ' + money(r.amount)}</span>`)
    .join('');
  return `<div class="rec-g-detail">
      <div><b>系统报工</b>${sys || '<span class="rec-detail-line">无</span>'}</div>
      <div><b>照片明细</b>${photo || '<span class="rec-detail-line">无</span>'}</div>
    </div>`;
}

function recDiffHtml(run) {
  if (!run) return '<p class="hint">暂无核对结果</p>';
  const p = run.photoSummary || {};
  const s = run.systemSummary || {};
  const c = run.counts || {};
  const totalNote = [];
  if (p.totalAmount !== null && p.totalAmount !== undefined && Math.abs(p.totalAmountDiff || 0) > 0.005) {
    totalNote.push(`表尾金额与明细合计相差 ${money(p.totalAmountDiff)}`);
  }
  if (p.totalQty !== null && p.totalQty !== undefined && Math.abs(p.totalQtyDiff || 0) > 0.005) {
    totalNote.push(`表尾数量与明细合计相差 ${fmtQty(p.totalQtyDiff)}`);
  }
  const bad = (p.amountBadRows || []).map((x) => `第 ${x.index} 行数量×单价≠金额`);
  const invalid = (p.invalidRows || []).map((x) => `第 ${x.index} 行缺日期/图号/数量`);
  const warnings = totalNote.concat(bad).concat(invalid);
  const counts = `
    <div class="rec-filters">
      ${recFilterBtn('all', `全部 ${(run.groups || []).length}`)}
      ${recFilterBtn('diff', `差异 ${c.diff || 0}`)}
      ${recFilterBtn('ok', `一致 ${c.ok || 0}`)}
      ${recFilterBtn('photoOnly', `照片多出 ${c.photoOnly || 0}`)}
      ${recFilterBtn('systemOnly', `系统多出 ${c.systemOnly || 0}`)}
    </div>`;
  return `
    <div class="stats rec-cards">
      <div class="stat"><div class="stat-k">照片数量 / 金额</div><div class="stat-v">${fmtQty(p.qty)}<small>件</small></div><div class="stat-sub">${money(p.amount)}</div></div>
      <div class="stat"><div class="stat-k">系统数量 / 金额</div><div class="stat-v">${fmtQty(s.qty)}<small>件</small></div><div class="stat-sub">${money(s.amount)}</div></div>
      <div class="stat"><div class="stat-k">金额差额</div><div class="stat-v ${Math.abs((p.amount || 0) - (s.amount || 0)) > 0.005 ? 'rec-neg' : ''}">${recSignedMoney((p.amount || 0) - (s.amount || 0))}</div><div class="stat-sub">照片 − 系统</div></div>
      <div class="stat"><div class="stat-k">差异项</div><div class="stat-v">${fmtQty(c.diff || 0)}<small>项</small></div><div class="stat-sub">一致 ${fmtQty(c.ok || 0)} 项</div></div>
    </div>
    ${warnings.length ? `<div class="rec-warn">${warnings.map((w) => `<div>${icon('alert', 14)} ${esc(w)}</div>`).join('')}</div>` : ''}
    <div class="table-card"><div class="rec-table-head">${counts}<span class="hint">点一行可展开系统原始明细</span></div>
      <table class="mini-table rec-table"><thead><tr>
        <th>状态</th><th>日期</th><th>图号</th><th>工序</th><th class="num">照片数量</th><th class="num">系统数量</th>
        <th class="num">数量差</th><th class="num">照片金额</th><th class="num">系统金额</th><th class="num">金额差</th>
      </tr></thead><tbody id="recDiffBody">${recGroupRows(run, recFilter)}</tbody></table>
    </div>`;
}

function recFilterBtn(key, label) {
  return `<button type="button" class="rec-filter${recFilter === key ? ' on' : ''}" data-rec-filter="${key}">${esc(label)}</button>`;
}
