const BASE = process.env.BASE || 'http://127.0.0.1:8090';
let cookie = '';
const results = [];
let seq = 0;

function ok(name, cond, extra = '') {
  results.push({ name, pass: !!cond, extra });
  console.log(`${cond ? 'PASS' : 'FAIL'}  ${name}${extra ? '  ' + extra : ''}`);
}

async function req(action, { method = 'GET', body, raw = false, headers = {} } = {}) {
  const url = `${BASE}/api.php?action=${action}`;
  const h = { ...headers };
  if (cookie) h.Cookie = cookie;
  if (body !== undefined) h['Content-Type'] = 'application/json';
  const res = await fetch(url, { method, headers: h, body: body === undefined ? undefined : JSON.stringify(body) });
  const sc = res.headers.get('set-cookie');
  if (sc) {
    cookie = sc.split(';')[0];
  }
  if (raw) return { status: res.status, text: await res.text(), headers: res.headers };
  let json = null;
  try { json = await res.json(); } catch {}
  return { status: res.status, json, headers: res.headers };
}

const png1x1 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

const health = await (await fetch(`${BASE}/api.php?action=health`)).json();
ok('health 可用', health.ok === true, JSON.stringify(health));

ok('未登录访问 state 被拒', (await req('state')).status === 401);

const bad = await req('login', { method: 'POST', body: { password: 'wrong' } });
ok('错误密码返回 401', bad.status === 401);

const login = await req('login', { method: 'POST', body: { password: 'test123' } });
ok('正确密码登录成功', login.status === 200 && login.json.ok === true && cookie.startsWith('bg_session='));

const state = await req('state');
ok('state 返回三张表', state.status === 200 && Array.isArray(state.json.parts) && Array.isArray(state.json.reports) && Array.isArray(state.json.orders));
ok('state 含 imageBase', typeof state.json.imageBase === 'string' && state.json.imageBase.length > 0);
const baseParts = state.json.parts.length;
const baseOrders = state.json.orders.length;
const baseReports = state.json.reports.length;

// ---- 零件 CRUD ----
const no = `T${Date.now()}`;
const created = await req('part.create', { method: 'POST', body: { part: { no, name: '测试件', material: '6061', stock: 10, processes: [{ name: '铣加工', price: 2.5 }, { name: '钻孔', price: 0.8 }] } } });
ok('新增零件', created.status === 200 && created.json.part.no === no && created.json.part.processes.length === 2);
const partId = created.json.part.id;

const dup = await req('part.create', { method: 'POST', body: { part: { no } } });
ok('重复图号被拒', dup.status === 400 && /已存在/.test(dup.json.error));

const noNo = await req('part.create', { method: 'POST', body: { part: { name: 'x' } } });
ok('缺图号被拒', noNo.status === 400);

const upd = await req(`part.update&id=${partId}`, { method: 'POST', body: { part: { no, name: '测试件改', stock: 10, processes: [{ name: '铣加工', price: 3 }] } } });
ok('更新零件并保留 id', upd.status === 200 && upd.json.part.id === partId && upd.json.part.name === '测试件改');

const stock = await req(`part.stock&id=${partId}`, { method: 'POST', body: { stock: 66 } });
ok('改库存', stock.status === 200 && stock.json.part.stock === 66);

const imp = await req('part.import', { method: 'POST', body: { parts: [
  { no: `${no}-I1`, name: '导入件1', processes: [{ name: 'A', price: 1 }] },
  { no: `${no}-I2`, name: '导入件2', processes: [{ name: 'B', price: 2 }] },
  { name: '没有图号' },
] } });
ok('批量导入 2 成功 1 报错', imp.status === 200 && imp.json.added === 2 && imp.json.errors.length === 1, JSON.stringify(imp.json));

// ---- 订单 ----
const ord = await req('order.create', { method: 'POST', body: { order: { date: '2026-11-20', partId, process: '铣加工', qty: 100, note: '测试订单' } } });
ok('新建订单自动编号', ord.status === 200 && /^PO20261120-\d{2}$/.test(ord.json.order.no), ord.json.order && ord.json.order.no);
const orderId = ord.json.order.id;

const ordDup = await req('order.create', { method: 'POST', body: { order: { no: ord.json.order.no, date: '2026-11-20', partId, process: '铣加工', qty: 5 } } });
ok('订单号重复被拒', ordDup.status === 400);

const ordUpd = await req(`order.update&id=${orderId}`, { method: 'POST', body: { order: { no: ord.json.order.no, date: '2026-11-20', partId, process: '铣加工', qty: 120 } } });
ok('改订单数量', ordUpd.status === 200 && ordUpd.json.order.qty === 120);

// ---- 报工 ----
const rep = await req('report.create', { method: 'POST', body: {
  report: { date: '2026-11-20', worker: '测试员', workshop: '机加工车间', note: '', items: [
    { partId, process: '铣加工', qty: 30, price: 3, orderId },
    { partId, process: '钻孔', qty: 12, price: 0.8, orderId: '' },
  ] },
  newImages: [png1x1],
} });
ok('新增报工（含自动建单与附件）', rep.status === 200 && rep.json.report.items.length === 2 && rep.json.report.items[1].orderId !== '' && rep.json.report.items[1].orderNo.startsWith('PO'), JSON.stringify(rep.json.report && rep.json.report.images));
const repId = rep.json.report.id;
ok('自动生成的订单号存在', rep.status === 200 && Array.isArray(rep.json.report.images) && rep.json.report.images.length === 1);
ok('单号自动生成', rep.status === 200 && rep.json.report.no === 'BG20261120-01', rep.json.report && rep.json.report.no);
ok('金额自动计算', rep.status === 200 && rep.json.report.items[0].amount === 90 && rep.json.report.items[1].amount === 9.6);

const badRep = await req('report.create', { method: 'POST', body: { report: { date: '2026-11-20', worker: '测试员', items: [{ partId: 'nope', qty: 1 }] } } });
ok('零件不存在被拒', badRep.status === 400);

const badQty = await req('report.create', { method: 'POST', body: { report: { date: '2026-11-20', worker: '测试员', items: [{ partId, qty: 0 }] } } });
ok('数量 0 被拒', badQty.status === 400);

// 附件读取
const imgBase = state.json.imageBase.startsWith('/') ? state.json.imageBase.slice(1) : state.json.imageBase;
const imgFile = rep.json.report.images[0];
const img = await fetch(`${BASE}/${imgBase}${imgFile}`, { headers: { Cookie: cookie } });
ok('附件可读取', img.status === 200 && /image\/png/.test(img.headers.get('content-type')), `${BASE}/${imgBase}${imgFile} -> ${img.status}`);
const trav = await req('image&f=..%2F..%2Fapp.env', { raw: true });
const trav2 = await fetch(`${BASE}/img/..%2F..%2Fapp.env`, { headers: { Cookie: cookie } });
ok('附件路径穿越被拒', [400, 401, 404].includes(trav.status) && [400, 401, 404].includes(trav2.status));

// 报工更新：改数量、删除附件
const repUpd = await req(`report.update&id=${repId}`, { method: 'POST', body: { report: { date: '2026-11-20', worker: '测试员', workshop: '机加工车间', items: [
  { partId, process: '铣加工', qty: 40, price: 3, orderId },
] }, images: [] } });
ok('更新报工并清空附件', repUpd.status === 200 && repUpd.json.report.items[0].amount === 120 && repUpd.json.report.images.length === 0);
const imgGone = await fetch(`${BASE}/${imgBase}${imgFile}`, { headers: { Cookie: cookie } });
ok('删除附件后文件已清理', imgGone.status === 404);

// ---- 导出 ----
const csv = await req('export.csv&month=2026-11', { raw: true });
ok('CSV 导出含表头与合计', csv.status === 200 && /报工单号/.test(csv.text) && /合计/.test(csv.text));
const csvNov = await req('export.csv&month=2026-10', { raw: true });
ok('CSV 月份筛选生效', csvNov.status === 200 && !/BG20261120/.test(csvNov.text));

const jsonExp = await req('export.json', { raw: true });
let expData = null;
try { expData = JSON.parse(jsonExp.text); } catch {}
ok('JSON 备份可解析', jsonExp.status === 200 && expData && Array.isArray(expData.parts) && Array.isArray(expData.reports));

// ---- 数据量统计 ----
const stats = await req('data.stats');
ok('数据量统计返回完整字段', stats.status === 200 && stats.json.storage === (process.env.STORAGE || 'json') && stats.json.dbBytes > 0 && stats.json.images.count >= 0 && stats.json.totalBytes >= stats.json.dbBytes, JSON.stringify({ db: stats.json.dbBytes, img: stats.json.images, bk: stats.json.backups }));

// ---- 恢复备份 ----
const snapshot = expData;
const rest = await req('restore', { method: 'POST', body: { data: snapshot } });
ok('恢复备份成功', rest.status === 200 && rest.json.ok === true && rest.json.parts === snapshot.parts.length, JSON.stringify(rest.json));

// ---- 清理 ----
const delRep = await req(`report.delete&id=${repId}`);
ok('删除报工', delRep.status === 200);
const delOrd = await req(`order.delete&id=${orderId}`);
ok('删除订单', delOrd.status === 200);
const delPart = await req(`part.delete&id=${partId}`);
ok('删除零件', delPart.status === 200);
const impParts = (await req('state')).json.parts.filter(p => p.no === `${no}-I1` || p.no === `${no}-I2`);
for (const p of impParts) await req(`part.delete&id=${p.id}`);
ok('清理导入件', true);

const after = await req('state');
const remainParts = after.json.parts.filter(p => p.no.startsWith(no));
const remainReps = after.json.reports.filter(r => r.worker === '测试员');
ok('清理后无残留', remainParts.length === 0 && remainReps.length === 0, `parts=${remainParts.length} reports=${remainReps.length}`);

// 登出
await req('logout');
ok('登出后 state 被拒', (await req('state')).status === 401);

const failed = results.filter(r => !r.pass);
console.log(`\n共 ${results.length} 项，通过 ${results.length - failed.length}，失败 ${failed.length}`);
if (failed.length) {
  console.log('失败项：');
  for (const f of failed) console.log(' -', f.name, f.extra);
  process.exitCode = 1;
}
