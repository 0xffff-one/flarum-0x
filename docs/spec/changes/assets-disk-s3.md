# `flarum-assets` 支持 `disk_s3` 与按磁盘覆写公开 URL

- Status: Accepted
- Date: 2026-12-22
- Target Spec: [现状](../site-customizations.md)

## 背景与目标

`flarum-assets` 长期依赖单机持久卷（`/data/flarum/assets`），构成应用节点无状态化与水平扩展的主要障碍之一。本次变更解除 `publish-assets`、`ConfigureHighlightJs` 与 `the-turk/flarum-mathren` 对本地 `/assets/` 路径的硬编码耦合，并为 `DiskS3Driver` 增加可选的按磁盘公开 URL 覆写（`disk_urls`），使部署层可将 `flarum-assets` 切换至 S3/R2（`disk_s3`），同时支持通过主域反代直连对象存储源站与故障回源。

## ADDED

- 无新增 Spec ID（变更归入既有 `ASSET-01`、`ASSET-02` 与 `ASSET-05`）。

## MODIFIED

- **ASSET-01** `[目标载体：L2 站点代码]` `s9e` 代码高亮加载器 `hljs-loader/loader.min.js` 改由 `src/Asset/publish-site-assets.php` 写入当前 `flarum-assets` 磁盘，并由 `src/Asset/ConfigureHighlightJs.php` 通过 `disk('flarum-assets')->url(...)` 解析运行时地址（无容器单测场景回退为 `/assets/hljs-loader/loader.min.js`），不引入 `cdn.jsdelivr.net`。
- **ASSET-02** `[目标载体：L1/L2 站点代码]` `src/Extend/DiskS3/DiskS3Driver.php` 支持可选配置 `disk_s3_config.disk_urls`（按磁盘名映射公开 URL 前缀），覆盖 `url()` 返回值而不改动 S3 对象键前缀（`<diskName>/<path>`）与预签名 URL 行为；未配置时完全保留既有 `public_base_url/<diskName>/<path>` 语义；同时为 `AwsS3V3Adapter` 注入扩展名优先的 `MimeTypeDetector`（`.css`/`.js`/字体/sourcemap 优先按扩展名设置 `Content-Type`，无扩展名时回退 `finfo`），避免压缩 CSS 被误判为 `text/troff`。`packages/the-turk/flarum-mathren/src/ConfigureTextFormatter.php` 对默认 `/assets/extensions/the-turk-mathren/katex/katex.min.js` 改走 `disk('flarum-assets')->url(...)`，同时原样保留后台自定义 CDN 地址。
- **ASSET-05** `[目标载体：部署与构建层]` `build/app/start-app.sh` 的 `publish-assets` 不再直接执行本地 `cp` / `test -s public/assets/...`，改为在 `php flarum assets:publish` 之后运行 `php src/Asset/publish-site-assets.php`，通过 Flysystem 验证 `extensions/the-turk-mathren/katex/katex.min.{js,css}` 与 `hljs-loader/loader.min.js` 均已发布且非空；当 `flarum-assets` 使用 `disk_s3` 时，`publish-assets` 自动切换至 `src/Asset/sync-assets-s3.php` 本地暂存编译 + `ListObjectsV2` ETag/MD5 增量比对 + `Aws\CommandPool` 并发上传（全部成功后再原子提交 `asset_revisions`，任一上传失败即非零退出阻断）。

## REMOVED

- 移除 `build/app/start-app.sh` 中对本地 `public/assets/hljs-loader/` 的直接文件复制与本地路径存在性校验。

## 迁移与回滚契约

- **默认向后兼容**：未在 `FLARUM_DISK_DRIVER` 中为 `flarum-assets` 指定 `disk_s3` 时，继续使用本地 `flarum-assets` 磁盘，现有单机部署零配置变更即可升级镜像。
- **切换至 `disk_s3`**：
  1. 预先将站点自有静态文件（如 favicon、PWA/Apple 图标等非 `assets:publish` 产物）同步至对象存储的 `flarum-assets/` 前缀；
  2. 如采用主域同源路径（例如 `/assets/`），先在边缘反代配置 `/assets/` 直连对象存储源站的 `/flarum-assets/` 前缀及缓存/回源策略，并在 `disk_s3_config.disk_urls`（`FLARUM_CONFIG_MODE=env` 下通过 `FLARUM_S3_DISK_URLS` JSON 对象传入并经 `render-config.php` 校验）中映射 `flarum-assets`；
  3. 更新 `FLARUM_DISK_DRIVER` 启用 `"flarum-assets":"disk_s3"`，部署后执行 `/start-app.sh publish-assets`（覆盖扩展发布、`publish-site-assets.php` 与 `recompile.php`，严禁执行 `cache:clear`），核验前后台 HTML 中的 CSS/JS、懒加载 chunk、字体、KaTeX 与 `hljs-loader` 均返回 200。
- **回滚边界**：若对象存储读写或边缘代理异常，将 `FLARUM_DISK_DRIVER` 中的 `flarum-assets` 切回本地驱动（或移除该键）、恢复边缘 `/assets/` 回源，并重新执行 `/start-app.sh publish-assets` 即可无损恢复本地磁盘发布与读取，不涉及数据库不可逆迁移。

## Verification Scenarios

1. **正向 · 默认 `disk_s3` 与 `disk_urls` 覆写（ASSET-02）**：运行 `tests/site-php/assets-disk-s3.php`，验证未配置 `disk_urls` 时 `flarum-assets` 生成 `<public_base_url>/flarum-assets/<path>`；配置 `disk_urls['flarum-assets']` 后直接生成 `<disk_url>/<path>` 且规范化前导 `/`，同时未覆写的 `flarum-avatars` 仍保持 `<public_base_url>/flarum-avatars/<path>`。
2. **正向 · `ConfigureHighlightJs` 与 MathRen 磁盘 URL 解析（ASSET-01 / ASSET-02）**：容器注入 S3 版 `flarum-assets` 磁盘后，`ConfigureHighlightJs` 将 `CODE` 模板重写为 `flarum-assets` 磁盘 URL 且无 `jsdelivr.net` 残留；MathRen 默认 KaTeX 路径解析到 `flarum-assets` 磁盘 URL，显式自定义外部 CDN URL 原样保留。
3. **正向 · Flysystem 发布与全量回归（ASSET-05）**：运行 `bash tests/image/smoke.sh` 验证 `/start-app.sh publish-assets` 通过 `src/Asset/publish-site-assets.php` 发布并校验全部必需资产，且前后台首屏、懒加载 chunk 与其余站点能力全部通过。原 XSLT 路由验收已由 [2.1.2 升级](flarum-2-1-2-upgrade.md)废止。
4. **负向 · 必需资产缺失或非目标磁盘（ASSET-05 / ASSET-02）**：`src/Asset/publish-site-assets.php` 在 `hljs-loader/loader.min.js` 源文件缺失或目标磁盘中任一必需文件不存在/大小为 0 时返回非零退出码阻断发布；单测容器工厂遇到未预期磁盘请求时直接抛出异常失败。
