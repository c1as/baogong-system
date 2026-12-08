/**
 * 生成发布用静态目录：把 index.html 中按顺序加载的经典脚本合并为单个 app.bundle.js
 *
 * 只在发布时使用（CI 打 web-v* 标签或本地预演），开发时 index.html 仍按模块逐个加载。
 * 不引入任何构建工具，只做文件拼接与引用替换，保持"零构建 + 经典脚本"约束。
 *
 * 用法：
 *   node tools/build-bundle.mjs --out dist                 # 输出到仓库根 dist/
 *   node tools/build-bundle.mjs --out dist --tag web-v3.13 # 指定版本号（默认取 index.html 的 ?v=）
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'public');

function arg(name, fallback = '') {
  const i = process.argv.indexOf('--' + name);
  return i >= 0 && process.argv[i + 1] ? process.argv[i + 1] : fallback;
}

const outArg = arg('out', 'dist');
const tag = arg('tag', '');
const OUT = path.resolve(ROOT, outArg);

if (OUT === ROOT || OUT === PUB || OUT.startsWith(PUB + path.sep)) {
  console.error('输出目录不能是仓库根、public 或其子目录：' + OUT);
  process.exit(1);
}

const indexFile = path.join(PUB, 'index.html');
const html = fs.readFileSync(indexFile, 'utf8');

const scriptRe = /<script src="([^"?]+\.js)(\?[^"]*)?" defer><\/script>/g;
const scripts = [...html.matchAll(scriptRe)].map((m) => m[1]);
if (!scripts.length) {
  console.error('index.html 中未找到可合并的 defer 脚本，可能已经打包过');
  process.exit(1);
}

const versionMatch = html.match(/\?v=([0-9A-Za-z._-]+)/);
const version = tag ? tag.replace(/^web-v/, '') : versionMatch ? versionMatch[1] : '';

const parts = [];
for (const rel of scripts) {
  const file = path.join(PUB, rel);
  if (!fs.existsSync(file)) {
    console.error('脚本不存在：' + rel);
    process.exit(1);
  }
  const body = fs.readFileSync(file, 'utf8').replace(/^\uFEFF/, '');
  parts.push(`/* ====== ${rel} ====== */\n${body.replace(/\s+$/, '')}\n`);
}

const bundleName = 'js/app.bundle.js';
const bundle = `/* 发布包自动生成：${scripts.length} 个前端模块按 index.html 顺序合并，请勿手工编辑 */\n'use strict';\n` +
  parts.join(';\n');

/* 清理旧输出，避免上次残留文件混入发布包 */
fs.rmSync(OUT, { recursive: true, force: true });

const bundled = new Set(scripts);
let copied = 0;

function copyDir(from, to) {
  fs.mkdirSync(to, { recursive: true });
  for (const name of fs.readdirSync(from)) {
    const src = path.join(from, name);
    const dst = path.join(to, name);
    const st = fs.statSync(src);
    if (st.isDirectory()) {
      copyDir(src, dst);
      continue;
    }
    const rel = path.relative(PUB, src).replace(/\\/g, '/');
    if (rel === 'index.html' || bundled.has(rel)) continue;
    fs.copyFileSync(src, dst);
    copied++;
  }
}

copyDir(PUB, OUT);
fs.mkdirSync(path.join(OUT, 'js'), { recursive: true });
fs.writeFileSync(path.join(OUT, bundleName), bundle, 'utf8');

const bundleTag = `<script src="${bundleName}${version ? '?v=' + version : ''}" defer></script>`;
let injected = false;
const outHtml = html.replace(scriptRe, () => {
  if (injected) return '';
  injected = true;
  return bundleTag;
});
fs.writeFileSync(path.join(OUT, 'index.html'), outHtml, 'utf8');

const kb = (n) => (n / 1024).toFixed(1) + 'KB';
console.log(
  `打包完成：${scripts.length} 个模块 → ${bundleName}（${kb(Buffer.byteLength(bundle))}），` +
    `其余文件 ${copied} 个，输出目录 ${path.relative(ROOT, OUT) || '.'}${version ? '，版本 ' + version : ''}`
);
