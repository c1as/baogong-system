# 报工系统 · AI 编码导航（AGENTS）

给 AI 会话的最小导航。完整拆分方案见 `docs/superpowers/specs/2026-11-24-模块拆分与索引-design.md`。

## 去哪找代码
- 前端：`public/js/`（`views`=页面，`features`=能力，`core`=工具，`shell`=外壳与启动，`ui`=通用组件）；首屏模块由 `public/index.html` 按顺序加载，其余页面模块在 `public/js/shell/router.js` 的 `ROUTE_SCRIPTS` 中登记后按需加载（发布时首屏合并为 `app.bundle.js`，页面模块仍单独保留）
- 后端：`public/api.php` 仅启动 + 鉴权 + `$ACTIONS` 路由表；接口实现在 `public/actions/*.php`，通用函数在 `public/lib/*.php`
- OCR 插件：内置 3 个在 `public/plugins/<id>/`（handwriting-lexicon、ocr-ensemble、ocr-log）；其余识别插件源码在仓库根 `plugins-src/<id>/`，以插件包形式发布，不进 web 包；插件协议勿改
- 先读 `docs/模块索引.md` 再定位，避免整文件通读

## 已知例外
- `public/js/views/report-form.js` 1041 行：其中 `viewReportForm` 是单个约 919 行大函数（第 55–973 行），不重构内部无法降到 700 行以下，暂作为唯一超限文件

## 改代码前
1. 单文件 ≤700 行；新代码按 `core/features/views`（前端）、`lib/actions`（后端）分层
2. 不改接口路径、返回结构、数据库 schema、插件协议
3. 拆分阶段：一次只动一层功能域，改完即跑回归

## 发布
- 唯一维护的远端是 GitHub `origin`（`https://github.com/c1as/baogong-system.git`）；GitLab / 极狐镜像不再维护，`.gitlab-ci.yml` 仅作历史参考，发布与插件市场均以 GitHub Actions 为准
- 一键发布工具：`.\tools\release.ps1 -Check` 演练（不写文件）；直接运行 `.\tools\release.ps1` 会自动升版本、更新版本日志/README/交接文档、语法检查、本地归档、提交、打 `web-v*` 标签、推送并等待 Actions 完成（加 `-NoPush` 只本地发布）
- 变更要点缺省取上一个 `web-v*` 标签以来的提交标题，也可用 `-Summary` / `-Changes` 指定

## 验证
- 接口回归：`node work/api-test.mjs`（36 例）
- 页面：登录 → 零件 → 订单 → 报工 → 统计 → 设置/插件 → PDF，控制台无错
- 移动端 390px 必须正常

## 约束
- 零构建：经典 script + 全局函数，禁用 ES Module
- 静态资源统一带 `?v=版本号`，与设置菜单版本一致
- 中文路径文件用 Write 工具写入，避免 PowerShell 编码问题
