# 将 Flarum 2.1 XSLT Polyfill 还原为 `flarum-assets` 静态 `.js` 资产

- Status: Superseded
- [2.1.2 升级](flarum-2-1-2-upgrade.md)已废止本提案全部发布、路由、验收与回滚约定。下文仅记录 2.1.0 历史行为。
- Date: 2026-12-22
- Target Spec: [现状](../site-customizations.md)

## 背景与目标

Flarum 2.1.0 将 `xslt-polyfill.min.js` 改为由 PHP 中间件 `ServeXsltPolyfill` 在无扩展名路径 `/xslt-polyfill?v=<ver>` 下直接吐出，原因是避免共享主机用户漏跑 `assets:publish` 及避开 Nginx `*.js` 静态直出规则。在容器化 + CDN/R2 架构下，该路径不仅将纯静态 JS 耦合进 PHP-FPM，还因缺少 `.js` 后缀导致 Cloudflare 默认按 `DYNAMIC` 穿透不缓存。本次变更通过最小 L3 Core Patch 将 `XsltPolyfill::url()` 还原为经 `flarum-assets` 磁盘解析的 `/assets/xslt-polyfill/xslt-polyfill.min.js?v=<ver>`，并在 `publish-site-assets.php` 中通过 Flysystem 发布到 `flarum-assets`（本地或 R2）。

## ADDED

- 新增 1 条 `retained` L3 Core Patch：`patches/flarum-core-2.1.0-xslt-polyfill.patch`（`patches/manifest.json` 登记，覆盖 `ASSET-02` / `ASSET-05`）。

## MODIFIED

- **ASSET-02** `[目标载体：L3 最小 Vendor Patch + L2 站点代码]` `XsltPolyfill::url()` 改经 `disk('flarum-assets')->url('xslt-polyfill/xslt-polyfill.min.js')` 生成带 `?v=<version>` 的标准 `.js` 静态资产 URL（无容器场景回退 `<url>/assets/xslt-polyfill/xslt-polyfill.min.js?v=<version>`），兼容本地盘与 `disk_s3` / `disk_urls` 主域反代；保留上游 `ServeXsltPolyfill` 中间件对历史缓存页面请求 `/xslt-polyfill` 的兼容回退。
- **ASSET-05** `[目标载体：部署与构建层]` `src/Asset/publish-site-assets.php` 在 `publish-assets` 阶段将 `vendor/flarum/core/js/dist/xslt-polyfill/xslt-polyfill.min.js` 通过 Flysystem 发布至 `flarum-assets` 磁盘的 `xslt-polyfill/xslt-polyfill.min.js` 并校验非空。

## REMOVED

- 无移除项（保留上游 `/xslt-polyfill` 中间件路由作为旧缓存页面平滑过渡兜底）。

## 迁移与回滚契约

- **上线发布**：使用 `disk_s3` 的生产环境需在切换镜像前（或通过 `/start-app.sh publish-assets`）将 `vendor/flarum/core/js/dist/xslt-polyfill/xslt-polyfill.min.js` 同步至对象存储 `flarum-assets/xslt-polyfill/xslt-polyfill.min.js`（`Content-Type: text/javascript; charset=utf-8`）；本地盘部署在 `/start-app.sh publish-assets` 时自动发布并校验。
- **回滚边界**：切回上一未包含本补丁的镜像摘要即可立即恢复 `/xslt-polyfill?v=<ver>` 中间件输出，不涉及数据库或不可逆状态变更。

## Verification Scenarios

1. **正向 · `XsltPolyfill::url()` 磁盘解析（ASSET-02）**：运行 `tests/site-php/assets-disk-s3.php`，验证 `flarum-assets` 为 `disk_s3` 时生成 `<public_base_url>/flarum-assets/xslt-polyfill/xslt-polyfill.min.js?v=<ver>`，配置 `disk_urls['flarum-assets']` 时生成 `<disk_url>/xslt-polyfill/xslt-polyfill.min.js?v=<ver>`。
2. **正向 · 静态发布与字节一致（ASSET-05）**：运行 `bash tests/image/smoke.sh`，验证 `/start-app.sh publish-assets` 将 `xslt-polyfill/xslt-polyfill.min.js` 发布到 `flarum-assets`、`GET /assets/xslt-polyfill/xslt-polyfill.min.js` 返回 `200` 且与 `vendor/flarum/core/js/dist/xslt-polyfill/xslt-polyfill.min.js` 逐字节一致，同时首页 HTML 中的 polyfill loader 指向 `/assets/xslt-polyfill/xslt-polyfill.min.js?v=`。
3. **负向 · 上游文件漂移与缺失阻断（ASSET-05 / CORE-02）**：若上游 `XsltPolyfill.php` 变更导致 `patches/upstream.sha256` 失配，镜像构建立即失败；若 `xslt-polyfill.min.js` 源文件缺失或发布后目标磁盘为空，`src/Asset/publish-site-assets.php` 非零退出阻断发布。
