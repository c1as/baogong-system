/* 模块: core/range
   职责: 日期范围预设、范围解析与筛选条 HTML（宫格弹层结构）
   依赖: core/util
   导出: RANGE_PRESETS dstr monthStartOf monthEndOf shiftDate rangePresetValue resolveRange rangeLabel rangeFilterHtml
   注意: 弹层交互在 core/range-picker.js；报工/订单/统计共用 */
'use strict';

/* ==================================================================== 日期范围 */

const RANGE_PRESETS = [
  { key: 'month', label: '本月' },
  { key: 'week', label: '近一周' },
  { key: 'month1', label: '近一个月' },
  { key: 'month3', label: '近三个月' },
  { key: 'year1', label: '近一年' },
  { key: 'all', label: '全部' },
  { key: 'custom', label: '自定义' },
];

const RANGE_CUSTOM_LABEL = '自定义（单周/月 · 时间段）';

function dstr(d) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function monthStartOf(dateStr) {
  return String(dateStr || todayStr()).slice(0, 7) + '-01';
}

function monthEndOf(dateStr) {
  const s = String(dateStr || todayStr());
  return dstr(new Date(Number(s.slice(0, 4)), Number(s.slice(5, 7)), 0));
}

function shiftDate(base, months, days) {
  const d = new Date(base + 'T00:00:00');
  d.setMonth(d.getMonth() + months);
  d.setDate(d.getDate() + days);
  return dstr(d);
}

function rangePresetValue(key) {
  const today = todayStr();
  if (key === 'month') return { from: monthStartOf(today), to: monthEndOf(today) };
  if (key === 'week') return { from: shiftDate(today, 0, -6), to: today };
  if (key === 'month1') return { from: shiftDate(today, -1, 1), to: today };
  if (key === 'month3') return { from: shiftDate(today, -3, 1), to: today };
  if (key === 'year1') return { from: shiftDate(today, -12, 1), to: today };
  return { from: '', to: '' };
}

/* 预置范围每次打开页面都按今天重算，自定义范围保持原样 */
function resolveRange(range) {
  if (!range) return { key: 'all', from: '', to: '' };
  if (range.key === 'custom') return range;
  const v = rangePresetValue(range.key);
  return { key: range.key, from: v.from, to: v.to };
}

function rangeLabel(range) {
  if (range.key === 'custom') {
    if (!range.from && !range.to) return '自定义';
    return `${range.from || '不限'} ~ ${range.to || '不限'}`;
  }
  const hit = RANGE_PRESETS.find((x) => x.key === range.key);
  return hit ? hit.label : '全部';
}

function rangeFilterHtml(id, range) {
  const chips = RANGE_PRESETS.map(
    (p) =>
      `<button type="button" class="rf-chip${p.key === range.key ? ' on' : ''}" data-key="${p.key}">${
        p.key === 'custom' ? RANGE_CUSTOM_LABEL : p.label
      }</button>`
  ).join('');
  return `<div class="range-pick" id="${id}">
      <button type="button" class="range-trigger"><span>${esc(rangeLabel(range))}</span><i>▾</i></button>
    </div>
    <div class="rf-mask" id="${id}-mask"></div>
    <div class="rf-sheet" id="${id}-sheet" role="dialog" aria-modal="true" aria-label="按日期筛选">
      <div class="rf-bar"><i></i></div>
      <div class="rf-head">
        <div class="rf-title">按日期筛选</div>
        <button type="button" class="rf-close" data-rf="close" aria-label="关闭">×</button>
      </div>
      <div class="rf-chips" data-rf="chips">${chips}</div>

      <div class="rf-custom" data-rf="custom"${range.key === 'custom' ? '' : ' hidden'}>
        <div class="rf-tabs" data-rf="tabs">
          <button type="button" class="rf-tab on" data-mode="single">单周 / 月（宫格）</button>
          <button type="button" class="rf-tab" data-mode="range">时间段（起止）</button>
        </div>

        <div data-rf="single">
          <div class="rf-crumb" data-rf="crumb"></div>
          <div class="rf-panel-hd">
            <div class="rf-panel-title" data-rf="panelTitle">选择年份</div>
            <div class="rf-pager" data-rf="pager"></div>
          </div>
          <div class="rf-cells" data-rf="cells"></div>
        </div>

        <div data-rf="range" hidden>
          <div class="rf-picks">
            <div class="rf-pick on sel" data-target="start">
              <span class="lab">开始日期</span><span class="val" data-rf="startVal">—</span>
            </div>
            <span class="rf-zhi">至</span>
            <div class="rf-pick placeholder" data-target="end">
              <span class="lab">结束日期</span><span class="val" data-rf="endVal">轻触选择日期</span>
            </div>
          </div>
          <div class="rf-wheels" data-rf="wheels">
            <div class="rf-sel"></div>
            <div class="rf-wheel" data-col="y"><ul></ul></div>
            <div class="rf-wheel" data-col="m"><ul></ul></div>
            <div class="rf-wheel" data-col="d"><ul></ul></div>
          </div>
        </div>
      </div>

      <div class="rf-foot">
        <button type="button" class="btn btn-ghost" data-rf="reset">重置</button>
        <button type="button" class="btn btn-primary" data-rf="ok">确定</button>
      </div>
    </div>`;
}
