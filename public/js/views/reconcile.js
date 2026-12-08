/* 模块: views/reconcile
   路由: #/reconcile #/reconcile/new #/reconcile/:id
   职责: 汇总表核对列表、新建校正页、差异结果页
   依赖: core/* ui/* features/reconcile features/image
   导出: viewReconcileList viewReconcileNew viewReconcileDetail
   注意: 保存前的明细仅存在内存，刷新会丢失 */
'use strict';

/* ==================================================================== 列表 */

async function viewReconcileList() {
  setHead(
    '汇总表核对',
    '照片汇总表与系统报工记录核对',
    `<a class="btn btn-primary" href="#/reconcile/new">${icon('plus', 16)}新建核对</a>`
  );
  $('#view').innerHTML = '<p class="hint">加载中…</p>';
  try {
    const data = await api('GET', 'api.php?action=reconcile.list');
    if (location.hash.split('?')[0] !== '#/reconcile') return;
    recList = data.items || [];
  } catch (err) {
    if (err.status === 401) return;
    $('#view').innerHTML = `<p class="hint">读取核对记录失败：${esc(err.message || '请稍后重试')}</p>`;
    return;
  }
  if (!recList.length) {
    $('#view').innerHTML = `<div class="empty">
      <div class="empty-icon">${icon('clipboard', 26)}</div>
      <h3>还没有核对记录</h3>
      <p>上传汇总表照片，识别校正后与系统报工记录比对。</p>
      <a class="btn btn-primary" href="#/reconcile/new">${icon('plus', 16)}新建核对</a>
    </div>`;
    return;
  }
  $('#view').innerHTML = `<div class="rec-list">${recList
    .map((it) => {
      const s = it.summary || {};
      const diff = Number(s.diff) || 0;
      return `<div class="rec-item" data-href="#/reconcile/${esc(it.id)}">
        <div class="rec-item-main">
          <b>${esc(it.title || it.worker)}</b>
          <span class="rec-meta">${esc(it.worker)} · ${esc(it.from || '不限')} ~ ${esc(it.to || '不限')} · 照片 ${fmtQty(it.pageCount)} 页 · 明细 ${fmtQty(it.rowCount)} 行</span>
          <span class="rec-meta">核对 ${fmtQty(it.runCount)} 次 · 最近 ${esc(it.updatedAt || it.createdAt)}</span>
        </div>
        <div class="rec-item-side">
          <span class="rec-chip ${diff ? 'bad' : 'ok'}">${diff ? `差异 ${fmtQty(diff)} 项` : '全部一致'}</span>
          <span class="rec-item-amount ${Math.abs(Number(s.amountDiff) || 0) > 0.005 ? 'rec-neg' : ''}">金额差 ${recSignedMoney(s.amountDiff)}</span>
        </div>
        <button type="button" class="icon-btn rec-item-del" data-act="rec-del" data-id="${esc(it.id)}" title="删除" aria-label="删除该行">${icon('trash', 15)}</button>
      </div>`;
    })
    .join('')}</div>`;

  $('.rec-list').addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-act="rec-del"]');
    if (!btn) return;
    e.preventDefault();
    e.stopPropagation();
    const ok = await confirmDialog({
      title: '删除核对记录',
      message: '会同时删除该次核对的原图和全部差异结果，系统报工记录不受影响。确定删除吗？',
      okText: '删除',
      danger: true,
    });
    if (!ok) return;
    try {
      await api('POST', `api.php?action=reconcile.delete&id=${encodeURIComponent(btn.dataset.id)}`);
      toast('已删除');
      viewReconcileList();
    } catch (err) {
      if (err.status !== 401) toast(err.message, 'err');
    }
  });
}

/* ==================================================================== 新建 */

async function viewReconcileNew() {
  await recLoadWorkers();
  if (location.hash.split('?')[0] !== '#/reconcile/new') return;
  recDraft = recNewDraft();
  recFilter = 'all';
  const plugin = recSummaryPlugin();
  setHead(
    '新建汇总表核对',
    '上传照片或粘贴明细 → 校正 → 保存比对',
    `<a class="btn btn-ghost" href="#/reconcile">${icon('list', 16)}核对记录</a>`
  );
  $('#view').innerHTML = `
    <div class="rec-scope card">
      <label class="rec-field"><span>报工人</span>
        <input class="input" id="recWorker" list="recWorkerList" placeholder="选择或输入姓名" autocomplete="off">
        <datalist id="recWorkerList">${recWorkerOptions()}</datalist>
      </label>
      <label class="rec-field"><span>开始日期</span><input class="input" type="date" id="recFrom" value="${esc(recDraft.from)}"></label>
      <label class="rec-field"><span>结束日期</span><input class="input" type="date" id="recTo" value="${esc(recDraft.to)}"></label>
      <label class="rec-field rec-field-wide"><span>标题（可选）</span>
        <input class="input" id="recTitle" placeholder="留空自动生成，如 2026-09-01 ~ 2026-09-30 · 吴">
      </label>
    </div>

    <div class="rec-two">
      <section class="card rec-upload">
        <div class="rec-card-head"><b>汇总表照片</b><span class="hint">最多 10 张，同一份表的多页</span></div>
        <label class="rec-drop">
          ${icon('image', 22)}
          <span>拍照或选择图片</span>
          <input type="file" id="recFiles" accept="image/*" multiple hidden>
        </label>
        <div class="rec-thumbs" id="recImages"></div>
        <div class="rec-ocr-row">
          <button type="button" class="btn btn-ghost" id="recOcrBtn"${plugin ? '' : ' disabled'}>${icon('clipboard', 16)}识别照片</button>
          <span class="hint" id="recOcrTip">${
            plugin ? `使用「${esc(plugin.name)}」逐张识别` : '未安装汇总表识别插件，可先粘贴明细；安装后即可拍照识别'
          }</span>
        </div>
      </section>

      <section class="card rec-paste">
        <div class="rec-card-head"><b>从表格粘贴</b><span class="hint">按 Tab 分隔</span></div>
        <textarea class="input rec-paste-text" id="recPaste" rows="6" placeholder="日期	图号	工序	数量	单价	金额
2026-09-21	TD90535R185	铣加工 (1)	20	2.4	170.4"></textarea>
        <div class="rec-paste-row">
          <button type="button" class="btn btn-ghost" id="recPasteBtn">${icon('upload', 16)}导入粘贴内容</button>
          <a class="hint" href="#/market">安装汇总表识别插件 →</a>
        </div>
      </section>
    </div>

    <div class="rec-toolbar">
      <span id="recRowCount">0 行</span>
      <span class="rec-toolbar-sum">明细合计 数量 <b id="recSumQty">0</b> · 金额 <b id="recSumAmount">¥0.00</b></span>
      <span class="hint" id="recDupTip" hidden></span>
      <button type="button" class="btn btn-ghost" id="recAddRow">${icon('plus', 15)}添加一行</button>
      <button type="button" class="btn btn-ghost" id="recClearRows">清空明细</button>
    </div>

    <div class="table-card rec-edit-card">
      <table class="mini-table rec-edit-table">
        <thead><tr>
          <th>日期</th><th>图号</th><th>工序</th><th class="num">数量</th><th class="num">单价</th><th class="num">金额</th><th>页</th><th></th>
        </tr></thead>
        <tbody id="recRows"></tbody>
      </table>
    </div>

    <div class="rec-total-bar">
      <label>表尾合计数量 <input class="input num" id="recPhotoQty" inputmode="decimal" placeholder="照片底部合计"></label>
      <label>表尾合计金额 <input class="input num" id="recPhotoAmount" inputmode="decimal" placeholder="照片底部合计"></label>
      <span class="hint">填写表尾合计可校验明细是否漏行</span>
      <button type="button" class="btn btn-primary" id="recSaveBtn">保存并比对</button>
    </div>`;

  recPaintImages();
  recPaintRows();
  bindReconcileNew();
}

function bindReconcileNew() {
  const bindText = (sel, key) => {
    const el = $(sel);
    if (!el) return;
    el.addEventListener('input', () => {
      recDraft[key] = el.value;
    });
  };
  bindText('#recWorker', 'worker');
  bindText('#recFrom', 'from');
  bindText('#recTo', 'to');
  bindText('#recTitle', 'title');

  const files = $('#recFiles');
  files.addEventListener('change', async () => {
    await recAddFiles(files.files);
    files.value = '';
  });

  $('#recImages').addEventListener('click', (e) => {
    const btn = e.target.closest('[data-act="rec-img-del"]');
    if (!btn) return;
    const i = Number(btn.dataset.i);
    recDraft.images.splice(i, 1);
    recDraft.images.forEach((img, n) => (img.page = n + 1));
    recPaintImages();
  });

  $('#recOcrBtn').addEventListener('click', async (e) => {
    const btn = e.currentTarget;
    const tip = $('#recOcrTip');
    btn.disabled = true;
    const old = tip.textContent;
    try {
      await recRunOcr((n, total) => {
        tip.textContent = `正在识别第 ${n} / ${total} 张…`;
      });
    } finally {
      btn.disabled = false;
      tip.textContent = old;
    }
  });

  $('#recPasteBtn').addEventListener('click', () => {
    const box = $('#recPaste');
    const rows = recParsePaste(box.value);
    if (!rows.length) {
      toast('没有识别到可导入的行，请确认是 Tab 分隔的表格内容', 'err');
      return;
    }
    rows.forEach((r) => recDraft.rows.push(r));
    box.value = '';
    recPaintRows();
    toast(`已导入 ${rows.length} 行`);
  });

  $('#recAddRow').addEventListener('click', () => {
    recDraft.rows.push(recDraftRow({ page: recDraft.images.length || 1 }));
    recPaintRows();
    const rows = $$('[data-rec-row]');
    const last = rows[rows.length - 1];
    if (last) {
      const input = last.querySelector('[data-f="partNo"]');
      if (input) input.focus();
    }
  });

  $('#recClearRows').addEventListener('click', async () => {
    if (!recDraft.rows.length) return;
    const ok = await confirmDialog({ title: '清空明细', message: `确定清空当前 ${recDraft.rows.length} 行明细吗？`, okText: '清空', danger: true });
    if (!ok) return;
    recDraft.rows = [];
    recPaintRows();
  });

  $('#recRows').addEventListener('input', (e) => {
    const input = e.target.closest('.rec-in');
    if (!input) return;
    const tr = input.closest('[data-rec-row]');
    const i = Number(tr.dataset.recRow);
    const row = recDraft.rows[i];
    if (!row) return;
    const field = input.dataset.f;
    row[field] = input.value;
    if (field === 'qty' || field === 'price') {
      if (row.qty !== '' && row.price !== '') {
        const amount = round2(Number(row.qty) * Number(row.price));
        row.amount = String(amount);
        const amountInput = tr.querySelector('[data-f="amount"]');
        if (amountInput) amountInput.value = amount.toFixed(2);
      }
    }
    recUpdateTotals();
  });

  $('#recRows').addEventListener('click', (e) => {
    const btn = e.target.closest('[data-act="rec-row-del"]');
    if (!btn) return;
    recDraft.rows.splice(Number(btn.dataset.i), 1);
    recPaintRows();
  });

  const qty = $('#recPhotoQty');
  qty.value = recDraft.photoQty;
  qty.addEventListener('input', () => {
    recDraft.photoQty = qty.value;
  });
  const amount = $('#recPhotoAmount');
  amount.value = recDraft.photoAmount;
  amount.addEventListener('input', () => {
    recDraft.photoAmount = amount.value;
  });

  $('#recSaveBtn').addEventListener('click', (e) => recSaveDraft(e.currentTarget));
}

/* ==================================================================== 详情 */

async function viewReconcileDetail(id, params) {
  recFilter = 'all';
  setHead('核对结果', '加载中…', `<a class="btn btn-ghost" href="#/reconcile">${icon('list', 16)}返回列表</a>`);
  $('#view').innerHTML = '<p class="hint">加载中…</p>';
  const runParam = params && params.get('run');
  const query = runParam !== null && runParam !== '' ? `&run=${encodeURIComponent(runParam)}` : '';
  let data;
  try {
    data = await api('GET', `api.php?action=reconcile.get&id=${encodeURIComponent(id)}${query}`);
  } catch (err) {
    if (err.status === 401) return;
    $('#view').innerHTML = `<p class="hint">读取核对结果失败：${esc(err.message || '请稍后重试')}</p>`;
    return;
  }
  if (location.hash.indexOf(`#/reconcile/${id}`) !== 0) return;
  recDetail = data;
  recRunIndex = data.runIndex;
  renderReconcileDetail(data);
}

function renderReconcileDetail(data) {
  const b = data.batch || {};
  const run = data.run;
  const at = run && run.at ? run.at : b.updatedAt || '';
  setHead(
    b.title || `${b.worker} 汇总核对`,
    `${b.worker} · ${b.from || '不限'} ~ ${b.to || '不限'} · 核对于 ${at}`,
    `<button class="btn btn-ghost" data-act="rec-recompare">${icon('chart', 16)}重新核对</button>
     <button class="btn btn-ghost" data-act="rec-del" data-id="${esc(b.id)}">${icon('trash', 16)}删除</button>
     <a class="btn btn-ghost" href="#/reconcile">返回列表</a>`
  );

  const runs = b.runs || [];
  const images = b.images || [];
  const rows = b.rows || [];
  $('#view').innerHTML = `
    ${images.length ? `<div class="rec-gallery">${images
      .map(
        (img) => `<a href="${esc(imgUrl(img.path))}" target="_blank" rel="noopener" class="rec-gallery-item">
          <img src="${esc(imgUrl(img.path))}" alt="第 ${esc(img.page)} 页" loading="lazy"><span>第 ${esc(img.page)} 页</span></a>`
      )
      .join('')}</div>` : ''}
    <div class="rec-runbar">
      <label>核对批次
        <select class="input" id="recRunSel">${runs
          .map((r, i) => {
            const c = r.counts || {};
            return `<option value="${i}"${i === data.runIndex ? ' selected' : ''}>${esc(r.at || '')} · 差异 ${fmtQty(c.diff || 0)} 项</option>`;
          })
          .join('')}</select>
      </label>
      <span class="hint">每次重新核对都会保留旧结果</span>
    </div>
    <div id="recDiff">${recDiffHtml(run)}</div>
    <details class="rec-rows-box">
      <summary>校正后的汇总表明细（${rows.length} 行）</summary>
      <div class="table-card"><table class="mini-table rec-view-table">
        <thead><tr><th>日期</th><th>图号</th><th>工序</th><th class="num">数量</th><th class="num">单价</th><th class="num">金额</th><th>页</th></tr></thead>
        <tbody>${rows.length ? rows
          .map(
            (r) => `<tr><td class="nowrap">${esc(r.date || '—')}</td><td>${esc(r.partNo || '—')}</td><td>${esc(r.process || '—')}</td>
              <td class="num">${r.qty === null ? '—' : fmtQty(r.qty)}</td>
              <td class="num">${r.price === null ? '—' : Number(r.price).toFixed(2)}</td>
              <td class="num">${r.amount === null ? '—' : money(r.amount)}</td><td>${esc(r.page || 1)}</td></tr>`
          )
          .join('') : '<tr><td colspan="7" class="empty-cell">没有明细</td></tr>'}</tbody>
      </table></div>
    </details>`;

  bindReconcileDetail(b.id, runs);
}

function bindReconcileDetail(id, runs) {
  const diffBox = $('#recDiff');
  if (diffBox) {
    diffBox.addEventListener('click', (e) => {
      const f = e.target.closest('[data-rec-filter]');
      if (f) {
        recFilter = f.dataset.recFilter;
        if (!recDetail || !recDetail.run) return;
        diffBox.innerHTML = recDiffHtml(recDetail.run);
        return;
      }
      const tr = e.target.closest('[data-rec-g]');
      if (tr) {
        const sub = diffBox.querySelector(`[data-rec-sub="${tr.dataset.recG}"]`);
        if (sub) sub.hidden = !sub.hidden;
      }
    });
  }
  const sel = $('#recRunSel');
  if (sel) {
    sel.addEventListener('change', () => {
      location.hash = `#/reconcile/${id}?run=${sel.value}`;
    });
  }
  const recompute = $('[data-act="rec-recompare"]');
  if (recompute) {
    recompute.addEventListener('click', async () => {
      recompute.disabled = true;
      recompute.textContent = '核对中…';
      try {
        const data = await api('POST', `api.php?action=reconcile.compare&id=${encodeURIComponent(id)}`);
        toast('已按当前系统报工记录重新核对');
        history.replaceState(null, '', `#/reconcile/${id}?run=${data.runIndex}`);
        await viewReconcileDetail(id, new URLSearchParams(`run=${data.runIndex}`));
      } catch (err) {
        if (err.status !== 401) toast(err.message, 'err');
        recompute.disabled = false;
        recompute.textContent = '重新核对';
      }
    });
  }
  const del = $('[data-act="rec-del"]');
  if (del) {
    del.addEventListener('click', async () => {
      const ok = await confirmDialog({
        title: '删除核对记录',
        message: '会同时删除该次核对的原图和全部差异结果，系统报工记录不受影响。确定删除吗？',
        okText: '删除',
        danger: true,
      });
      if (!ok) return;
      try {
        await api('POST', `api.php?action=reconcile.delete&id=${encodeURIComponent(id)}`);
        toast('已删除');
        location.hash = '#/reconcile';
      } catch (err) {
        if (err.status !== 401) toast(err.message, 'err');
      }
    });
  }
}
