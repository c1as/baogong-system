/* 模块: core/range-picker
   职责: 日期筛选底部弹层：快捷宫格、单周/月宫格、起止三列滚轮
   依赖: core/util core/range
   导出: setupRangeFilter
   注意: 与 core/range.js 配套；文件末尾保留旧下拉面板收起兼容 */
'use strict';

function setupRangeFilter(el, range, onChange) {
  if (!el) return;
  const id = el.id;
  const mask = document.getElementById(id + '-mask');
  const sheet = document.getElementById(id + '-sheet');
  if (!mask || !sheet) return;

  const trigger = $('.range-trigger', el);
  const customBox = $('[data-rf="custom"]', sheet);
  const singleBox = $('[data-rf="single"]', sheet);
  const rangeBox = $('[data-rf="range"]', sheet);
  const chips = $$('[data-rf="chips"] .rf-chip', sheet);
  const tabs = $$('[data-rf="tabs"] .rf-tab', sheet);
  const crumb = $('[data-rf="crumb"]', sheet);
  const panelTitle = $('[data-rf="panelTitle"]', sheet);
  const pager = $('[data-rf="pager"]', sheet);
  const cells = $('[data-rf="cells"]', sheet);
  const okBtn = $('[data-rf="ok"]', sheet);

  const now = new Date();
  const YEARS = [];
  for (let y = now.getFullYear() - 10; y <= now.getFullYear() + 5; y++) YEARS.push(y);
  const PER = 9;
  const H = 40;
  const SEL_TOP = 68;

  let state = { key: range.key || 'all', from: range.from || '', to: range.to || '' };
  let pending = { ...state };
  let mode = 'single';
  let level = 'year';
  let granularity = 'year';
  let sYear = now.getFullYear();
  let sMonth = now.getMonth() + 1;
  let sWeek = 1;
  let page = 0;
  let editTarget = 'start';
  let rStart = { y: now.getFullYear(), m: now.getMonth() + 1, d: 1 };
  let rEnd = null;

  const parseYmd = (s) => {
    const str = String(s || '');
    if (!/^\d{4}-\d{2}-\d{2}$/.test(str)) return null;
    return { y: Number(str.slice(0, 4)), m: Number(str.slice(5, 7)), d: Number(str.slice(8, 10)) };
  };
  const baseOf = (s) => parseYmd(s) || { y: now.getFullYear(), m: now.getMonth() + 1, d: 1 };
  const pageOf = (y) => Math.max(0, Math.floor(Math.max(0, YEARS.indexOf(y)) / PER));

  function syncFromState() {
    const base = baseOf(state.key === 'custom' && state.from ? state.from : todayStr());
    sYear = base.y;
    sMonth = base.m;
    sWeek = 1;
    page = pageOf(sYear);
    level = 'year';
    granularity = 'year';
    mode = 'single';
    const from = parseYmd(state.from);
    const to = parseYmd(state.to);
    rStart = from || { y: now.getFullYear(), m: now.getMonth() + 1, d: 1 };
    rEnd = to || null;
    editTarget = 'start';
    tabs.forEach((t, i) => t.classList.toggle('on', i === 0));
  }

  function paintTrigger() {
    $('span', trigger).textContent = rangeLabel(state);
  }

  function previewTrigger() {
    if (pending.key === 'custom') {
      $('span', trigger).textContent = '自定义';
      return;
    }
    const hit = RANGE_PRESETS.find((x) => x.key === pending.key);
    $('span', trigger).textContent = hit ? hit.label : '全部';
  }

  function paintChips() {
    chips.forEach((c) => c.classList.toggle('on', c.dataset.key === pending.key));
    customBox.hidden = pending.key !== 'custom';
  }

  function updateOk() {
    okBtn.disabled = pending.key === 'custom' && mode === 'range' && !rangeSorted();
  }

  /* ---------------- 单周 / 月宫格 ---------------- */

  function weeksOfMonth(y, m) {
    const first = new Date(y, m - 1, 1);
    const last = new Date(y, m, 0);
    const res = [];
    const cur = new Date(first);
    const off = (cur.getDay() + 6) % 7;
    cur.setDate(cur.getDate() - off);
    while (cur <= last) {
      const ws = new Date(cur);
      const we = new Date(cur);
      we.setDate(cur.getDate() + 6);
      const iS = ws < first ? first : ws;
      const iE = we > last ? last : we;
      const cross = ws < first || we > last;
      res.push({ idx: res.length + 1, ws, we, iS, iE, cross });
      cur.setDate(cur.getDate() + 7);
    }
    return res;
  }

  function weekRange(y, m, idx) {
    const arr = weeksOfMonth(y, m);
    const w = arr[Math.max(0, Math.min(idx - 1, arr.length - 1))];
    return { s: w.ws, e: w.we };
  }

  function maxWeek() {
    return weeksOfMonth(sYear, sMonth).length;
  }

  function shiftYear(dir) {
    const i = YEARS.indexOf(sYear);
    const ni = i + dir;
    if (ni < 0 || ni >= YEARS.length) return;
    sYear = YEARS[ni];
    sWeek = Math.min(sWeek, maxWeek());
    renderSingle();
    updateOk();
  }

  function shiftMonth(dir) {
    let m = sMonth + dir;
    let y = sYear;
    if (m < 1) {
      m = 12;
      y--;
    } else if (m > 12) {
      m = 1;
      y++;
    }
    if (YEARS.indexOf(y) < 0) return;
    sYear = y;
    sMonth = m;
    sWeek = Math.min(sWeek, weeksOfMonth(y, m).length);
    renderSingle();
    updateOk();
  }

  function bindPager() {
    const prev = $('[data-nav="prev"]', pager);
    const next = $('[data-nav="next"]', pager);
    if (level === 'year') {
      if (prev) prev.addEventListener('click', () => {
        if (page > 0) {
          page--;
          renderSingle();
        }
      });
      if (next) next.addEventListener('click', () => {
        if (page < Math.ceil(YEARS.length / PER) - 1) {
          page++;
          renderSingle();
        }
      });
    } else if (level === 'month') {
      if (prev) prev.addEventListener('click', () => shiftYear(-1));
      if (next) next.addEventListener('click', () => shiftYear(1));
    } else {
      if (prev) prev.addEventListener('click', () => shiftMonth(-1));
      if (next) next.addEventListener('click', () => shiftMonth(1));
    }
  }

  function renderCrumb() {
    const order = ['year', 'month', 'week'];
    /* 未进入的层级显示动作名（按月 / 按周），当前层级显示已选值，点面包屑可下钻 */
    const labels = {
      year: sYear + '年',
      month: level === 'year' ? '按月' : sMonth + '月',
      week: level === 'week' ? '第' + sWeek + '周' : '按周',
    };
    let html = '';
    order.forEach((lv, i) => {
      const cls = 'rf-seg' + (lv === level ? ' on' : ' done');
      html += `<button type="button" class="${cls}" data-lv="${lv}">${labels[lv]}</button>`;
      if (i < order.length - 1) html += '<span class="rf-arrow">›</span>';
    });
    crumb.innerHTML = html;
    $$('.rf-seg', crumb).forEach((seg) => {
      seg.addEventListener('click', () => {
        level = seg.dataset.lv;
        granularity = level;
        if (level === 'week') sWeek = Math.min(sWeek, maxWeek());
        renderSingle();
        updateOk();
      });
    });
  }

  function renderSingle() {
    singleBox.hidden = false;
    rangeBox.hidden = true;
    cells.className = 'rf-cells';
    if (level === 'year') {
      panelTitle.textContent = '选择年份';
      const lastPage = Math.ceil(YEARS.length / PER) - 1;
      pager.innerHTML = `<button type="button" class="rf-nav" data-nav="prev"${
        page <= 0 ? ' disabled' : ''
      }>‹</button><b>${YEARS[page * PER]} - ${YEARS[Math.min((page + 1) * PER - 1, YEARS.length - 1)]}</b><button type="button" class="rf-nav" data-nav="next"${
        page >= lastPage ? ' disabled' : ''
      }>›</button>`;
      cells.classList.add('y9');
      const slice = YEARS.slice(page * PER, page * PER + PER);
      cells.innerHTML = slice
        .map(
          (y) =>
            `<button type="button" class="rf-cell${y === sYear ? ' on' : ''}${
              y === now.getFullYear() ? ' today' : ''
            }" data-y="${y}"><span class="big">${y}</span><span class="sml">年</span>${
              y === now.getFullYear() ? '<i class="rf-dot"></i>' : ''
            }</button>`
        )
        .join('');
      $$('.rf-cell', cells).forEach((c) => {
        c.addEventListener('click', () => {
          sYear = Number(c.dataset.y);
          if (sWeek > maxWeek()) sWeek = maxWeek();
          /* 点年份只确认「按年」，不再自动跳进月份；需要更细粒度时点上方「按月 / 按周」 */
          granularity = 'year';
          level = 'year';
          renderSingle();
          updateOk();
        });
      });
      bindPager();
    } else if (level === 'month') {
      panelTitle.textContent = '选择月份';
      cells.classList.add('m12');
      const yIdx = YEARS.indexOf(sYear);
      pager.innerHTML = `<button type="button" class="rf-nav" data-nav="prev"${
        yIdx <= 0 ? ' disabled' : ''
      }>‹</button><b>${sYear}年</b><button type="button" class="rf-nav" data-nav="next"${
        yIdx >= YEARS.length - 1 ? ' disabled' : ''
      }>›</button>`;
      cells.innerHTML = Array.from({ length: 12 }, (_, i) => {
        const m = i + 1;
        const today = m === now.getMonth() + 1 && sYear === now.getFullYear();
        return `<button type="button" class="rf-cell${m === sMonth ? ' on' : ''}${
          today ? ' today' : ''
        }" data-m="${m}"><span class="big">${m}月</span></button>`;
      }).join('');
      $$('.rf-cell', cells).forEach((c) => {
        c.addEventListener('click', () => {
          sMonth = Number(c.dataset.m);
          sWeek = 1;
          /* 点月份只确认「按月」，不再自动跳进周 */
          granularity = 'month';
          level = 'month';
          renderSingle();
          updateOk();
        });
      });
      bindPager();
    } else {
      panelTitle.textContent = '选择周';
      cells.classList.add('w4');
      const canPrev = sYear > YEARS[0] || sMonth > 1;
      const canNext = sYear < YEARS[YEARS.length - 1] || sMonth < 12;
      pager.innerHTML = `<button type="button" class="rf-nav" data-nav="prev"${
        canPrev ? '' : ' disabled'
      }>‹</button><b>${sYear}年${sMonth}月</b><button type="button" class="rf-nav" data-nav="next"${
        canNext ? '' : ' disabled'
      }>›</button>`;
      const arr = weeksOfMonth(sYear, sMonth);
      cells.innerHTML = arr
        .map((w) => {
          const mdS = `${String(w.iS.getMonth() + 1).padStart(2, '0')}/${String(w.iS.getDate()).padStart(2, '0')}`;
          const mdE = `${String(w.iE.getMonth() + 1).padStart(2, '0')}/${String(w.iE.getDate()).padStart(2, '0')}`;
          return `<button type="button" class="rf-cell${w.idx === sWeek ? ' on' : ''}" data-w="${w.idx}">
            <span class="big">第${w.idx}周</span><span class="sml">${mdS}-${mdE}</span>${
              w.cross ? '<i class="rf-badge">跨月</i>' : ''
            }</button>`;
        })
        .join('');
      $$('.rf-cell', cells).forEach((c) => {
        c.addEventListener('click', () => {
          sWeek = Number(c.dataset.w);
          granularity = 'week';
          level = 'week';
          renderSingle();
          updateOk();
        });
      });
      bindPager();
    }
    renderCrumb();
  }

  /* ---------------- 时间段滚轮 ---------------- */

  function daysIn(y, m) {
    return new Date(y, m, 0).getDate();
  }

  function makeWheel(col, onChange) {
    const ul = $('.rf-wheel[data-col="' + col + '"] ul', sheet);
    let items = [];
    let idx = 0;
    let dragging = false;
    let moved = false;
    let startY = 0;
    let base = 0;

    function pos() {
      ul.style.transform = 'translateY(' + (SEL_TOP - idx * H) + 'px)';
    }

    function paint() {
      ul.innerHTML = items.map((t, i) => `<li class="${i === idx ? 'on' : ''}">${t}</li>`).join('');
      pos();
    }

    function moveTo(i, fire) {
      idx = Math.max(0, Math.min(items.length - 1, i));
      paint();
      if (fire && onChange) onChange(idx, items[idx]);
    }

    ul.addEventListener(
      'wheel',
      (e) => {
        e.preventDefault();
        moveTo(idx + (e.deltaY > 0 ? 1 : -1), true);
      },
      { passive: false }
    );

    ul.addEventListener('click', (e) => {
      const li = e.target.closest('li');
      if (!li) return;
      if (moved) {
        moved = false;
        return;
      }
      moveTo(Array.prototype.indexOf.call(ul.children, li), true);
    });

    ul.addEventListener('pointerdown', (e) => {
      dragging = true;
      moved = false;
      startY = e.clientY;
      base = SEL_TOP - idx * H;
      ul.style.transition = 'none';
      if (ul.setPointerCapture) ul.setPointerCapture(e.pointerId);
    });

    ul.addEventListener('pointermove', (e) => {
      if (!dragging) return;
      const dy = e.clientY - startY;
      if (Math.abs(dy) > 4) moved = true;
      ul.style.transform = 'translateY(' + (base + dy) + 'px)';
    });

    function endDrag(e) {
      if (!dragging) return;
      dragging = false;
      ul.style.transition = '';
      const cur = parseFloat(ul.style.transform.replace(/[^-\d.]/g, '')) || 0;
      moveTo(Math.round((SEL_TOP - cur) / H), true);
      if (ul.releasePointerCapture) {
        try {
          ul.releasePointerCapture(e.pointerId);
        } catch (err) {
          /* 指针已释放时忽略 */
        }
      }
    }

    ul.addEventListener('pointerup', endDrag);
    ul.addEventListener('pointercancel', endDrag);

    return {
      set(list, i, fire) {
        items = list.slice();
        idx = Math.max(0, Math.min(list.length - 1, i));
        paint();
        if (fire && onChange) onChange(idx, items[idx]);
      },
      get idx() {
        return idx;
      },
    };
  }

  let wheelY = null;
  let wheelM = null;
  let wheelD = null;

  function targetDate() {
    return editTarget === 'start' ? rStart : rEnd || rStart;
  }

  function buildWheels() {
    const t = targetDate();
    if (YEARS.indexOf(t.y) < 0) t.y = YEARS[0];
    const yList = YEARS.map((y) => y + '年');
    const mList = Array.from({ length: 12 }, (_, i) => i + 1 + '月');
    const dList = Array.from({ length: daysIn(t.y, t.m) }, (_, i) => i + 1 + '日');
    wheelY.set(yList, YEARS.indexOf(t.y), false);
    wheelM.set(mList, t.m - 1, false);
    wheelD.set(dList, t.d - 1, false);
  }

  function refreshDayWheel() {
    const t = targetDate();
    const n = daysIn(t.y, t.m);
    if (t.d > n) t.d = n;
    wheelD.set(
      Array.from({ length: n }, (_, i) => i + 1 + '日'),
      t.d - 1,
      false
    );
  }

  function syncPicks() {
    $('[data-rf="startVal"]', sheet).textContent = `${rStart.y}年${rStart.m}月${rStart.d}日`;
    const endEl = $('[data-rf="endVal"]', sheet);
    const endPick = $('.rf-pick[data-target="end"]', sheet);
    if (rEnd) {
      endEl.textContent = `${rEnd.y}年${rEnd.m}月${rEnd.d}日`;
      endPick.classList.remove('placeholder');
    } else {
      endEl.textContent = '轻触选择日期';
      endPick.classList.add('placeholder');
    }
    $$('.rf-pick', sheet).forEach((p) => {
      p.classList.toggle('on', p.dataset.target === editTarget);
      p.classList.toggle('sel', p.dataset.target === editTarget);
    });
  }

  function isoOf(p) {
    return new Date(p.y, p.m - 1, p.d).getTime();
  }

  function rangeSorted() {
    if (!rEnd) return null;
    return isoOf(rStart) <= isoOf(rEnd) ? [rStart, rEnd] : [rEnd, rStart];
  }

  function initWheels() {
    wheelY = makeWheel('y', (i) => {
      const y = YEARS[i];
      if (editTarget === 'start') rStart.y = y;
      else {
        if (!rEnd) rEnd = { ...rStart };
        rEnd.y = y;
      }
      refreshDayWheel();
      syncPicks();
      updateOk();
    });
    wheelM = makeWheel('m', (i) => {
      const m = i + 1;
      if (editTarget === 'start') rStart.m = m;
      else {
        if (!rEnd) rEnd = { ...rStart };
        rEnd.m = m;
      }
      refreshDayWheel();
      syncPicks();
      updateOk();
    });
    wheelD = makeWheel('d', (i) => {
      const d = i + 1;
      if (editTarget === 'start') rStart.d = d;
      else {
        if (!rEnd) rEnd = { ...rStart };
        rEnd.d = d;
      }
      syncPicks();
      updateOk();
    });
  }

  function renderRange() {
    singleBox.hidden = true;
    rangeBox.hidden = false;
    buildWheels();
    syncPicks();
    updateOk();
  }

  initWheels();

  $$('.rf-pick', sheet).forEach((p) => {
    p.addEventListener('click', () => {
      editTarget = p.dataset.target;
      if (editTarget === 'end' && !rEnd) rEnd = { ...rStart };
      buildWheels();
      syncPicks();
      updateOk();
    });
  });

  function renderAll() {
    paintChips();
    singleBox.hidden = mode !== 'single';
    rangeBox.hidden = mode !== 'range';
    if (mode === 'single') renderSingle();
    else renderRange();
    updateOk();
    if (sheet.classList.contains('show')) placeSheet();
  }

  /* 桌面端：浮窗贴着筛选按钮弹出；放不下时向上翻转并限制在视口内 */
  function placeSheet() {
    if (!window.matchMedia('(min-width: 720px)').matches) {
      sheet.style.left = '';
      sheet.style.top = '';
      sheet.style.width = '';
      sheet.style.transformOrigin = '';
      return;
    }
    const rect = trigger.getBoundingClientRect();
    const gap = 8;
    const vw = window.innerWidth;
    const vh = window.innerHeight;
    const width = Math.min(440, vw - 24);
    sheet.style.width = width + 'px';
    const h = sheet.offsetHeight || 0;
    let left = Math.max(12, Math.min(rect.left, vw - width - 12));
    let top = rect.bottom + gap;
    let origin = 'top center';
    if (h && top + h > vh - 12) {
      const above = rect.top - gap - h;
      if (above >= 12) {
        top = above;
        origin = 'bottom center';
      } else {
        top = Math.max(12, vh - h - 12);
      }
    }
    sheet.style.left = Math.round(left) + 'px';
    sheet.style.top = Math.round(top) + 'px';
    sheet.style.transformOrigin = origin;
  }

  function open() {
    syncFromState();
    pending = { ...state };
    paintTrigger();
    renderAll();
    placeSheet();
    trigger.classList.add('active');
    mask.classList.add('show');
    sheet.classList.add('show');
    document.body.style.overflow = 'hidden';
    document.addEventListener('keydown', onKey);
    window.addEventListener('resize', placeSheet);
  }

  function close(keepText) {
    mask.classList.remove('show');
    sheet.classList.remove('show');
    trigger.classList.remove('active');
    document.body.style.overflow = '';
    document.removeEventListener('keydown', onKey);
    window.removeEventListener('resize', placeSheet);
    if (!keepText) paintTrigger();
  }

  function onKey(e) {
    if (e.key === 'Escape') close();
  }

  function apply() {
    let next;
    if (pending.key === 'custom') {
      if (mode === 'single') {
        let s;
        let e;
        if (granularity === 'year') {
          s = new Date(sYear, 0, 1);
          e = new Date(sYear, 11, 31);
        } else if (granularity === 'month') {
          s = new Date(sYear, sMonth - 1, 1);
          e = new Date(sYear, sMonth, 0);
        } else {
          const r = weekRange(sYear, sMonth, sWeek);
          s = r.s;
          e = r.e;
        }
        next = { key: 'custom', from: dstr(s), to: dstr(e) };
      } else {
        const sorted = rangeSorted();
        if (!sorted) {
          toast('请先选择结束日期', 'err');
          return;
        }
        next = { key: 'custom', from: dstr(sorted[0]), to: dstr(sorted[1]) };
      }
    } else {
      const v = rangePresetValue(pending.key);
      next = { key: pending.key, from: v.from, to: v.to };
    }
    state = next;
    paintTrigger();
    close(true);
    onChange({ ...state });
  }

  trigger.addEventListener('click', open);
  mask.addEventListener('click', () => close());
  $('[data-rf="close"]', sheet).addEventListener('click', () => close());

  chips.forEach((chip) => {
    chip.addEventListener('click', () => {
      const key = chip.dataset.key;
      if (key === 'custom') {
        pending = {
          key: 'custom',
          from: pending.from || state.from || '',
          to: pending.to || state.to || '',
        };
        const from = parseYmd(pending.from);
        const to = parseYmd(pending.to);
        rStart = from || { y: now.getFullYear(), m: now.getMonth() + 1, d: 1 };
        rEnd = to || null;
        editTarget = 'start';
        customBox.hidden = false;
        renderAll();
      } else {
        const v = rangePresetValue(key);
        pending = { key, from: v.from, to: v.to };
        paintChips();
        updateOk();
      }
      previewTrigger();
    });
  });

  tabs.forEach((tab) => {
    tab.addEventListener('click', () => {
      tabs.forEach((t) => t.classList.remove('on'));
      tab.classList.add('on');
      mode = tab.dataset.mode;
      singleBox.hidden = mode !== 'single';
      rangeBox.hidden = mode !== 'range';
      if (mode === 'single') renderSingle();
      else renderRange();
      updateOk();
    });
  });

  $('[data-rf="reset"]', sheet).addEventListener('click', () => {
    const v = rangePresetValue('month');
    pending = { key: 'month', from: v.from, to: v.to };
    sYear = now.getFullYear();
    sMonth = now.getMonth() + 1;
    sWeek = 1;
    level = 'year';
    granularity = 'year';
    mode = 'single';
    page = pageOf(sYear);
    rStart = { y: now.getFullYear(), m: now.getMonth() + 1, d: 1 };
    rEnd = null;
    editTarget = 'start';
    tabs.forEach((t, i) => t.classList.toggle('on', i === 0));
    renderAll();
    previewTrigger();
    toast('已重置为「本月」');
  });

  okBtn.addEventListener('click', apply);
}

document.addEventListener('click', () => {
  /* 兼容旧版下拉面板的全局收起逻辑（新版弹层不需要） */
  $$('.range-panel').forEach((p) => (p.hidden = true));
});
