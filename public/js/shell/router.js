/* 模块: shell/router
   职责: hash 路由解析、按需加载页面模块与页面切换
   依赖: shell/layout views/*
   导出: route
   注意: 新增页面需在此登记；非首屏模块在 ROUTE_SCRIPTS 中登记后才会按需加载 */
'use strict';

/* ==================================================================== 按需加载 */

/* 开发模式按模块文件加载；发布包同样保留这些页面模块文件（只把首屏脚本合并成 bundle），
   进入对应页面时才请求，两边登记的路由组需保持一致 */
const ROUTE_SCRIPTS = {
  orders: ['js/views/reports.js', 'js/views/report-items.js', 'js/views/orders.js', 'js/core/range-picker.js'],
  reports: ['js/views/reports.js', 'js/views/report-items.js', 'js/core/range-picker.js'],
  reportForm: ['js/views/reports.js', 'js/views/report-items.js', 'js/views/report-form.js', 'js/core/range-picker.js'],
  stats: ['js/views/stats.js', 'js/core/range-picker.js'],
  data: ['js/views/stats.js'],
  reconcile: ['js/features/reconcile.js', 'js/views/reconcile.js', 'js/core/range-picker.js'],
  settings: ['js/views/plugin-settings.js'],
  market: ['js/views/plugin-market.js'],
};

const ASSET_VERSION = (() => {
  const s = document.querySelector('script[src*="js/"][src*="?v="]');
  const m = s && s.getAttribute('src').match(/[?&]v=([^&]+)/);
  return m ? m[1] : '';
})();

const modulePromises = new Map();
let routeSeq = 0;

function loadModule(src) {
  if (modulePromises.has(src)) return modulePromises.get(src);
  const url = src + (ASSET_VERSION ? '?v=' + ASSET_VERSION : '');
  const p = new Promise((resolve, reject) => {
    const el = document.createElement('script');
    el.src = url;
    el.onload = () => resolve();
    el.onerror = () => {
      modulePromises.delete(src);
      reject(new Error('模块加载失败：' + src));
    };
    document.head.appendChild(el);
  });
  modulePromises.set(src, p);
  return p;
}

async function loadRouteGroup(group) {
  const list = ROUTE_SCRIPTS[group] || [];
  await Promise.all(list.map(loadModule));
}

function routeGroup(key, seg) {
  if (key === 'orders') return 'orders';
  if (key === 'reports') return seg[1] === 'new' || seg[2] === 'edit' ? 'reportForm' : 'reports';
  if (key === 'stats') return 'stats';
  if (key === 'reconcile') return 'reconcile';
  if (key === 'data') return 'data';
  if (key === 'settings') return 'settings';
  if (key === 'market') return 'market';
  return '';
}

/* ==================================================================== 路由 */

async function route() {
  const seq = ++routeSeq;
  const raw = location.hash.replace(/^#\/?/, '');
  const [pathPart, queryPart] = raw.split('?');
  const seg = pathPart.split('/').filter(Boolean);
  const params = new URLSearchParams(queryPart || '');
  const key = seg[0] || 'parts';

  let navKey = key;
  if (key === 'parts' && seg[1] === 'new') navKey = 'part-new';
  if (key === 'reports' && seg[1] === 'new') navKey = 'report-new';
  if (key === 'orders' && seg[1] === 'new') navKey = 'order-new';
  if (key === 'reconcile') navKey = 'stats';
  if (seg[2] === 'edit') navKey = key;

  $$('[data-nav]').forEach((n) => n.classList.toggle('active', n.dataset.nav === navKey));

  const group = routeGroup(key, seg);
  if (group) {
    const view = $('#view');
    if (view) view.innerHTML = '<div class="empty" style="padding:40px 20px"><p>加载中…</p></div>';
    try {
      await loadRouteGroup(group);
    } catch (err) {
      if (seq !== routeSeq) return;
      const box = $('#view');
      if (box) {
        box.innerHTML = `<div class="empty" style="padding:40px 20px"><h3>页面加载失败</h3><p>${esc(
          err.message || '请检查网络后重试'
        )}</p><button class="btn btn-ghost" onclick="route()">重试</button></div>`;
      }
      return;
    }
    if (seq !== routeSeq) return;
  }

  if (key === 'parts' && seg.length === 1) return viewParts();
  if (key === 'parts' && seg[1] === 'new') return viewPartForm(null);
  if (key === 'parts' && seg[2] === 'edit') return viewPartForm(seg[1]);

  if (key === 'orders' && seg.length === 1) return viewOrders();
  if (key === 'orders' && seg[1] === 'new') return viewOrderForm(null, params.get('part'));
  if (key === 'orders' && seg[2] === 'edit') return viewOrderForm(seg[1]);
  if (key === 'orders' && seg.length === 2) return viewOrderDetail(seg[1]);

  if (key === 'reports' && seg.length === 1) return viewReports();
  if (key === 'reports' && seg[1] === 'new') return viewReportForm(null, params.get('part'), params.get('order'));
  if (key === 'reports' && seg[2] === 'edit') return viewReportForm(seg[1], null, params.get('order'));

  if (key === 'stats') return viewStats();
  if (key === 'reconcile' && seg.length === 1) return viewReconcileList();
  if (key === 'reconcile' && seg[1] === 'new') return viewReconcileNew();
  if (key === 'reconcile' && seg.length === 2) return viewReconcileDetail(seg[1], params);
  if (key === 'data') return viewDataStats();
  if (key === 'settings') return viewSettings();
  if (key === 'market') return viewMarket();

  location.replace('#/parts');
}
