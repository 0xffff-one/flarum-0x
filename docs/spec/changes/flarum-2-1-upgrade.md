# Flarum 2.0.2 → 2.1.0 安全升级与基线对齐

- Status: Accepted
- 部分取代：下文 XSLT 路由、资产与验收条款已由 [2.1.2 升级](flarum-2-1-2-upgrade.md)废止，仅作历史记录。
- Date: 2026-12-22
- Target Spec: [现状](../site-customizations.md)

## 背景与目标

上游 Flarum 2.1.0 修复了跨讨论回复权限绕过漏洞 `GHSA-g8hf-fmf3-cg3x`（`#5854`），且官方明确不对 2.0.x 提供回移植补丁。本次跨版本升级将 `flarum/core` 与全部 15 个官方 `flarum/*` 扩展精确升至 `2.1.0`，并将 `fof/pwa` 升至 `2.1.1`（满足 `flarum/core 2.1.0` 对 `fof/pwa <2.1.0` 的冲突约束），不顺带引入 `flarum/mcp`、`flarum/oauth-provider` 或 `flarum/ai` 等新可选扩展。

## ADDED

- 无新增 Spec ID（全部变更收敛在既有 5 组前缀内）。

## MODIFIED

- **CORE-01** `[目标载体：上游标准包 + L1 配置]` 将 Packagist 上游核心与全部 15 个官方扩展由 `2.0.x` 精确锁定升级至 `2.1.0`；通过 `composer check-platform-reqs --no-dev`（PHP 8.5）与 `composer audit --locked --no-dev`（0 公告）。
- **CORE-02** `[目标载体：L3 最小 Vendor Patch]` 保留 2 条 `retained` 补丁并最小化 rebase 至 `v2.1.0`（`flarum-core-2.1.0-posting.patch`、`flarum-tags-2.1.0.patch`）。上游 `#5858` 虽在 `Post::insertAndSetId()` 增加行锁，但仍采用 `MAX(number)+1`（删尾帖仍会重号），因此继续保留 `discussions.allocated_number` 单调分配；因 `performInsert()` 写入整型 `number`，上游 `insertAndSetId()` 自动跳过重复加锁。同步刷新 `patches/{apply.sh,manifest.json,upstream.sha256,patched.sha256}`。
- **ASSET-02** `[目标载体：L1/L2 站点代码 + 上游核心]` 2.1.0 核心通过 `ServeXsltPolyfill` 中间件直接提供 `/xslt-polyfill` 路由（`#5723`），不再向 `public/assets/xslt-polyfill/` 发布静态文件；懒加载 JS chunk 采用内容寻址文件名 `<name>.<32-hex-revision>.js`（`#5678`）。
- **ASSET-05** `[目标载体：部署与构建层 + PHP 按需编译]` `build/app/start-app.sh` 的 `publish-assets` 改校验 `vendor/flarum/core/js/dist/xslt-polyfill/xslt-polyfill.min.js`，不再要求 `public/assets/xslt-polyfill/` 存在；仍严禁执行触发 Redis `FLUSHDB` 的 `php flarum cache:clear`。
- **FEATURE-02** `[目标载体：L1/L2 前端扩展层]` `resources/extend.php` 改为通过 `$document->meta['apple-mobile-web-app-*']` 写入 Apple Web Clip 元标签，与 2.1 核心 `HomeScreenApp` 自动去重；标题读取优先 `forum_short_name`（承接 `fof/pwa 2.1.1` 迁移后的核心设置），移除已被 `fof/pwa 2.1.1` 迁入核心并删除的 `FoF\PWA\IconSize` / `fof-pwa.icon_*` 图标遍历代码，保留 `.OxStatusBarCap` 与 `viewport-fit=cover`。
- **FEATURE-07** `[目标载体：上游扩展]` `fof/pwa` 由 `2.0.1` 升至 `2.1.1`，自动迁移既有 `fof-pwa.shortName` / `backgroundColor` / `display` / `icon_512_path` 至核心设置并保留现有 VAPID 密钥与订阅表。

## REMOVED

- 移除 `patches/flarum-core-2.0.2-posting.patch` 与 `patches/flarum-tags-2.0.2.patch`（由对应 `2.1.0` 补丁替代）。

## 迁移与回滚契约

- **停写迁移**：在已批准维护窗口停写并完成数据库与持久卷冷备后，切换至不可变 `@sha256:` 镜像，执行 `/start-app.sh site-migrate --offline`（覆盖 `flarum/core` 10 条、`flarum-tags` 2 条、`flarum-approval` 1 条与 `fof-pwa` 3 条迁移）与 `/start-app.sh publish-assets`，不执行 `cache:clear`。
- **回滚边界**：首笔 2.1.0 生产写入放行前，若迁移或探针失败，保持停写并切回上一已验证 2.0.2 镜像摘要及切前数据库/持久卷冷备；放行生产写入后禁止直接用 2.0.2 冷备覆盖，仅按 2.1.0 forward-fix 或独立恢复演练流程处置。

## Verification Scenarios

1. **正向 · 构建与依赖安全（CORE-01 / CORE-02）**：`docker build` 完成 `composer validate`、`composer install --no-dev`、`composer check-platform-reqs --no-dev`、`sh patches/apply.sh` 与 `composer audit --locked --no-dev`（0 公告）；`node docs/spec/check.mjs` 与 `node docs/spec/check.mjs docs/spec/changes/flarum-2-1-upgrade.md` 均通过。
2. **正向 · 并发发帖与核心回归（CORE-02 / CORE-03 / CORE-04）**：运行 `bash tests/image/smoke.sh` 验证 4 路并发回复不重号、creating veto 回滚不耗号、12 路同标签并发开帖无死锁、OAuth 零远程头像请求、Upload 拒 SVG、Passkey/Diff/MathRen 与 `OPS-05` 全部通过。
3. **正向 · 2.1 核心 XSLT 与内容寻址 Chunk（ASSET-02 / ASSET-05 / FEATURE-02）**：`GET /xslt-polyfill` 返回 200 且与 `vendor/flarum/core/js/dist/xslt-polyfill/xslt-polyfill.min.js` 逐字节一致；`recompile-assets` 后全部 `asset_revisions` 对应 `<file%.js>.<revision>.js` 磁盘存在且返回 200；首页 `apple-mobile-web-app-capable` 标签不重复且保留 `OxStatusBarCap`。
4. **正向 · 真实副本 2.0.2 → 2.1.0 升级迁移（FEATURE-07 / CORE-01）**：在隔离脱敏 2.0.2 副本上执行 2.1.0 迁移，确认 16 条迁移零报错完成、`publish-assets` 成功且前后台启动健康。
5. **负向 · 补丁失配与未确认停写阻断（CORE-02 / OPS-02）**：修改任一上游被补丁文件导致 `upstream.sha256` 失配时构建失败；未带 `--offline` 直接执行 `php flarum migrate` 或站点迁移账本损坏时启动/迁移门禁拒绝放行。
