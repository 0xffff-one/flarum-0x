# 0xFFFF 站点定制 · Flarum 2.1.0

- Status: Current（2.0.2 生产基线）
- Date: 2026-12-21
- Source: `1396439` · [2.0.2 迁移记录（已验收）](changes/flarum-2-site.md) · [补丁清单](../../patches/manifest.json)

## 定制分层与真源说明

本文件是站点定制 **5 组分类前缀的唯一真源**（由下方 H2 章节括号声明，并由 `node docs/spec/check.mjs` 强制校验；未来 `docs/spec/changes/` 增量提案与 `patches/manifest.json` 只能引用已声明前缀）：

| 载体层 | 目录 / 位置 | 2.0.2 现状 |
|---|---|---|
| **L1 · 配置与官方 Extender** | `extend.php`、`resources/` | 磁盘与 CDN URL、Flysystem 公开权限、Redis、Sitemap 排除、slug / 限流、LESS / `customHead` / Apple Web Clip 与状态栏顶条 |
| **L2 · 站点代码与自有迁移** | `src/{Asset,Core,Extend,Feature,Security}/`、`migrations/{pre-core,post}/` | 由根 `extend.php` 无条件加载（全扩展之后启动、后台不可误关），承接 `DiskS3Driver`、`ImageSize`、`ConfigureHighlightJs`、头像拦截、Upload、审批幂等、Pusher 与订阅通知、历史 XML 无损修复；站点迁移由独立执行器与 `site_migrations` 表管理 |
| **L3 · 最小 Vendor Patch** | `patches/` + `patches/manifest.json` | 仅保留 2 条 `CORE-02` `retained` 补丁（核心发帖事务 + 暂留的 5 行 `flarum-tags` 锁），零 vendor 迁移 |
| **L4 · 第三方托管 Fork** | `packages/<vendor>/*` | 仅留无 2.x 官方版的 3 个扩展（Passkey、Diff、MathRen），单一 2.x 构建链（`flarum-webpack-config@3.0.0` → `js/dist/`），各带 `UPSTREAM.md` |
| **部署与容器层** | `Dockerfile`、`build/`、`.github/workflows/` | PHP 8.5 + Nginx 1.30.9 + 严格平台检查、非特权分角色启动、无 `FLUSHDB` 定向资产重编译与预热、隔离 PR 验证与审批发布 |

---

## 1. 静态资源与媒体交付 (ASSET)

覆盖静态资源 CDN 加速、对象存储驱动、图片尺寸与代理、头像跨域及前端产物交付与启动。

- **ASSET-01** `[载体：L2 站点代码]` 无安装期 vendor sed 改写；Pusher 使用上游自带客户端，Emoji 由 `SiteServiceProvider` 将 `flarum-emoji.cdn` 默认值覆写为 `https://cdnjs.cloudflare.com/ajax/libs/twemoji/17.0.2/`（避开 `cdn.jsdelivr.net` 并保留后台覆盖能力）；`s9e` 代码高亮由 `src/Asset/publish-site-assets.php` 将 `hljs-loader/loader.min.js` 发布到 `flarum-assets` 磁盘，并由 `src/Asset/ConfigureHighlightJs.php` 通过磁盘 URL 解析（官方 1.0.36，SRI 一致）并将 `data-hljs-url` 指向 `https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.11.0/`。其余外站前端资源依赖统一登记在 `FEATURE-02` 与 `FEATURE-06`。
- **ASSET-02** `[载体：L1/L2 站点代码]` `disk_s3_config` 键存在时注册 `src/Extend/DiskS3/DiskS3Driver.php`（适配 Flysystem 3，支持可选 `disk_urls` 按磁盘覆写公开 URL 前缀以兼容主域反代，并采用扩展名优先的 MIME 判定避免 `finfo` 将压缩 CSS 误判为 `text/troff`），保留 CDN 回退、本地根与旧对象键，不批量改写历史链接；`flarum-assets` 磁盘切换至 `disk_s3` 时，站点发布脚本与 `ConfigureHighlightJs` / `the-turk/flarum-mathren` 默认资产 URL 均通过 `flarum-assets` 磁盘解析。根 `extend.php` 重定义 `flarum-assets` 与 `flarum-avatars` 磁盘时显式保留公开可见性与八进制权限（`visibility => public`、`directory_visibility => public`、`permissions.file.public => 0644`、`permissions.dir.public => 0755`），确保运行期 PHP 按需编译目录可被 Nginx 直接穿越读取。升级与恢复保留持久卷内站点自带静态资产（`/assets/apple/`、`/assets/assets-retry.umd.js`）；配置独立 `cdnUrl` 时覆盖 Flarum 2 懒加载 JS chunk（`assets/js/*`）；`XsltPolyfill::url()` 经最小 L3 补丁（`patches/flarum-core-2.1.0-xslt-polyfill.patch`）还原为经 `flarum-assets` 磁盘解析的 `/assets/xslt-polyfill/xslt-polyfill.min.js?v=<ver>`，由 `publish-site-assets.php` 通过 Flysystem 发布并接受标准 CDN 静态缓存。
- **ASSET-03** `[载体：L2 站点代码（后续向部署反代层收敛）]` 明确四项运行配置键契约：`fetch_image_size_allow_list`（仅 `http`/`https` 且 host 严格命中时入队探测）、`img_proxy_base`（非空启用签名代理，为空透传原 URL 且跳过 `UrlBuilder::signed` 签名器初始化）与签名凭据 `img_proxy_key` / `img_proxy_salt`。格式化器保留原 URL 写入 `origsrc` 并按 `Width(800)` / `Quality(90)` / `FIT` 签发代理 URL（`png`/`jpg` 输出 `jpg`，其余保持原扩展）；尺寸缓存键为 `img-size_<sha256(url)>`，失败标记缓存 8 小时（`28800s`）且不参与计算，尺寸不可用则省略。
- **ASSET-04** `[载体：上游默认 + L1/L2 核验]` 保留头像显示与取色的匿名跨域一致性；原生满足时不补丁核心，避免重复参数或破坏签名。
- **ASSET-05** `[载体：部署与构建层 + PHP 按需编译]` 生产镜像不安装 Node 也不在容器内跑 Webpack，直接消费锁定提交的 `js/dist/` 产物。明确区分 `php flarum assets:publish`（复制字体、XSLT polyfill 与扩展静态目录）、定向资产重编译（`/start-app.sh recompile-assets`，不调用会触发 Redis `FLUSHDB` 的 `php flarum cache:clear`）与运行期 PHP 按需编译；当 `flarum-assets` 配置为 `disk_s3` 时，`/start-app.sh publish-assets` 走 `src/Asset/sync-assets-s3.php`：先在本地临时目录完成发布与重编译（延迟提交 `asset_revisions`），再以单次分页 `ListObjectsV2` 比对远端 `ETag`/大小，通过 `Aws\CommandPool` 并发仅上传增量文件（显式带 `DiskS3Driver` 扩展名优先 MIME），全部上传成功后才原子提交 DB revision；发布后通过内网首屏预热核实静态资产 200 可读。
- **ASSET-06** `[载体：L1/L2 前端扩展层]` 通过 Flarum 2 `flarum.reg` 机制加载扩展与尾部脚本，无旧 Blade 定时补丁；所有挂载 Flarum 2 懒加载核心组件（如 `UserSecurityPage`、`LogInModal`、`DiscussionComposer`）的扩展必须通过 `flarum.reg.onLoad` 延迟挂载并防重复绑定，禁止冷启动同步访问未加载模块的 `prototype`。L4 扩展可用动态 `import()` 将按交互触发的重组件分离至 `js/dist/forum/` chunk；样式可按实际渲染节点注入，但其公开 URL 必须经 `flarum-assets` 磁盘解析并避免重复插入。

## 2. 社区内容与扩展功能 (FEATURE)

覆盖发帖规则、前端交互定制、上传行为及托管功能扩展。

- **FEATURE-01** `[载体：L1 扩展层]` 根 `extend.php` 保留空 slug 监听（兼容旧链接与中日韩标题）与发帖防重复限流：仅比较作者十分钟内最后一条评论（跳过事件帖），读取已反解析内容不重复 unparse，并尊重 `postWithoutThrottle`。
- **FEATURE-02** `[载体：L1/L2 前端扩展层]` 加载 `resources/less/{post-table,custom}.less`、可信 `customHead` 与 `resources/js/forum.js`（经 `JsCompiler` 管线与 `flarum.reg.onLoad` 绑定 Fancybox 文档委托，仅包装 HTTP(S) 图片并跳过表情、头像与 IP 区；外站 Fancybox CDN 不可达时退回直接打开原图）。`resources/extend.php` 注入 Apple Web Clip meta/icon 标签、`viewport-fit=cover` 与 `<div class="OxStatusBarCap" aria-hidden="true"></div>`，配合 `custom.less` 在移动端 standalone 模式下以 `12px` 不透明顶条（`z-index: 1002`、`var(--header-bg)`）与 `env(safe-area-inset-bottom, 0px)` 防止状态栏滚动穿透并跟随明暗模式；同时修复注册/登录弹窗 OAuth `.LogInButtons` 排版。
- **FEATURE-03** `[载体：L2 站点代码]` 通过 `UploadServiceProvider` 保持三项站点行为：S3 上传适配器支持配置 `fof_upload_prefix`、Markdown 图片模板输出空替代文本 `![](URL)`、在任何适配器落盘前按 MIME 类型与 XML 根元素拒绝 SVG（含伪装内容）而不扩大其他文件类型的禁传范围。启动时核验容器及 `Util` 内模板，使用[实际上传链路](../../tests/image/upload.php)验证存储行为。
- **FEATURE-04** `[载体：L4 托管 Fork]` 托管 Passkey 扩展使用 Flarum 2.x API handlers 与 `flarum-webpack-config@3.0.0` 构建产物，保留既有凭据、用户绑定、RP ID、来源约束与单次挑战消费；管理端使用 2.x `registry`，论坛端通过 `flarum.reg.onLoad` 延迟挂载 `UserSecurityPage` 并防重复绑定，安全设置 UI 与别名弹窗按需加载独立 forum chunk。`ErrorHandler` 注入 `Psr\Log\LoggerInterface`，捕获 Passkey 路由异常时记录结构化服务端错误日志（`request_id`、`method`、`path`、`route`、`exception`、`code`、`file` basename、`line`、脱敏后 `message`，32+ 位 token/challenge 串替换为 `[REDACTED]`，不记 body / cookie / stacktrace），客户端保持通用 500 JSON 并附带 `X-Request-Id`。
- **FEATURE-05** `[载体：L4 托管 Fork]` 托管 Diff 扩展使用 Flarum 2.x API handlers、`PostResourceFields` 与 `flarum-webpack-config@3.0.0` 构建产物，保留修订、归档及作者关系；编辑历史列表与对比弹窗由用户交互触发加载独立 forum chunk；列表、序列化与回滚同时检查原帖可见性与操作权限。
- **FEATURE-06** `[载体：L4 托管 Fork + L2 渲染兼容]` 托管 MathRen 扩展使用 `ForumResourceFields` 与 `flarum-webpack-config@3.0.0` 构建产物，保留历史标记和别名不改写正文；渲染前通过 `src/Extend/LegacyXml.php` 对未闭合旧图片与代码块后多余根结束标签做无损只读修复；默认 KaTeX 0.16.9 资产自托管，公式节点出现时才插入 CSS，URL 经 `flarum-assets` 磁盘解析且防止重复插入（SRI 校验）；外站依赖仅余 `asciimath2tex`（`unpkg`）且不可达时不阻断阅读。
- **FEATURE-07** `[载体：上游扩展]` 使用官方 `fof/pwa 2.1.1` 与 `minishlink/web-push 11.0.1`，沿用既有 VAPID 密钥对与订阅记录；endpoint 逐字节区分大小写，仅明确过期的 404/410 精确匹配记录可删除，401/403 及超时保留，禁止批量清订阅。

## 3. 安全、权限与隐私边界 (SEC)

覆盖客户端来源可信链、出站 SSRF 防护、公开索引隐私与用户组授权。

- **SEC-01** `[载体：上游默认 + L1 展示兼容 + 部署反代层]` 以 `REMOTE_ADDR` 为准，由部署层 Nginx 通过 `set_real_ip_from` + `real_ip_header X-Forwarded-For` + `real_ip_recursive on` 从可信代理链提取客户端真实 IP；根 `extend.php` 通过 `Extend\ApiResource(AccessTokenResource::class)` 在展示历史多值记录时无损截断首项，不修改数据库原值。
- **SEC-02** `[载体：L2 站点代码]` 通过 `AvatarServiceProvider` 禁止远程头像导入、保留本地上传。运行时强制 `fof-oauth.disable_avatars` 开启，创建注册令牌前剥离 `avatar_url` / `avatar_url_2x` / `avatar_url_3x`，读取历史令牌时在内存中过滤相同字段；站点绑定的 `DisabledAvatarDownloader` 直接返回空值，覆盖账号关联与历史队列任务。[注册与关联回归测试](../../tests/image/avatar.php)覆盖新旧令牌和禁用策略。
- **SEC-03** `[载体：L1 官方 Extender + 部署层]` 通过 `fof/sitemap 3.1.0` 官方 `removeResource` Extender 排除用户资源，不依赖后台默认值或 vendor patch；缓存默认持久化至 `www-data` 属主的 `/data/flarum/storage/sitemaps`（`public/sitemaps` 软链），并支持经 `FLARUM_DISK_DRIVER` 切换至 `disk_redis`（`src/Extend/DiskRedis/DiskRedisDriver.php`，复用 `redisConfig` 写入 Redis Hash）以消除单机磁盘依赖；Nginx 同时转发索引和编号分页。
- **SEC-04** `[载体：配置与数据边界]` 按组维护 `group_permission`，核对扩展、标签范围、上传与 SEO 管理权限；权限迁移缺映射或冲突即停，不扩大默认权限。

## 4. 核心运行与数据一致性 (CORE)

覆盖核心包来源、并发发帖事务一致性、首帖审核计数与订阅/推送可靠性。

- **CORE-01** `[载体：上游标准包 + L1 配置]` 使用 Packagist 官方 `flarum/core 2.1.0`（移除 1.8 core fork），`composer.json` 与 `composer.lock` 精确锁版本；`packages/*/*` 仅包含 3 个受管第三方 fork。
- **CORE-02** `[载体：L3 最小 Vendor Patch（core + 暂留 tags）+ 独立站点迁移执行器]` 讨论与回帖创建在事务内按“用户 → 讨论”顺序加锁，并在权限校验后、关联写入前按 ID 锁定涉及标签以避免外键共享锁升级死锁（`flarum-tags` 5 行补丁暂留，待独立多标签/逆序/编辑并发矩阵证明等价后再评估迁出）。帖子插入在同一事务内锁定讨论行，按 `allocated_number + 1` 分配并推进计数列；插入被 veto 或失败时回滚计数且不遗留空讨论。站点迁移由独立执行器与 `site_migrations` 表驱动（仓根 `migrations/pre-core/`），具备可中断重跑、高水位校验与未完成拒绝启动门禁；删除尾帖不复用已分配楼号。
- **CORE-03** `[载体：L2 站点代码 + 独立站点迁移 post 阶段]` 使用 `fof/first-post-approval 2.0.0` 并由 `src/Core/CountPostApprovals.php` 保证审核计数并发幂等性（条件更新原子认领与递增同事务、保留 255 上限与隐藏不计数规则）；新增字段由仓根 `migrations/post/` 管理，不向 `vendor/` 塞入迁移文件。
- **CORE-04** `[载体：L2 站点代码]` 订阅首条未读按上一条留存楼号至当前楼号的半开区间判断，覆盖 `Posted` 与 `PostWasApproved` 两条入口，避免删尾帖、隐藏帖、待审批帖或事件帖留空号后漏通知；连续回复保持去重，且重复投递不得令 `NotificationSyncer` 误将历史提醒标为删除。Pusher 广播和通知派发延后到数据库提交后执行（连接超时 1 秒、总超时 2 秒），网络失败仅记异常类型不阻断发帖/回复，不吞掉数据库/权限异常。

## 5. 基础设施、容器与发布运维 (OPS)

覆盖 Redis 运行面、容器镜像与进程权限、CI 验证与审批发布。

- **OPS-01** `[载体：L1 扩展层 + 部署层]` 非空 `redisConfig` 注册 `fof/redis 2.1.0`（队列、缓存、会话）；`publish-assets` 与 `recompile-assets` 不执行会触发 Redis `FLUSHDB` 的全库 `cache:clear`，仅失效目标命名空间缓存键。
- **OPS-02** `[载体：部署与容器层]` `Dockerfile` 基于 `php:8.5-fpm-alpine` 与 `nginx 1.30.9`，构建期执行 `composer validate`、`composer check-platform-reqs --no-dev`、`sh patches/apply.sh` 与 `composer audit --locked --no-dev`，显式打包仓根 `migrations/`。队列、调度与 Web 使用兼容的非特权 `www-data` 身份，迁移不随进程启动；Web 进程按需编译产出的资产目录可直接被 Nginx 读取；关闭 `opcache.validate_timestamps` 时变更配置须重启或重载 FPM；PHP-FPM 显式约束进程池与回收参数（`pm.max_children=8`、`pm.max_requests=500`、`request_terminate_timeout=60s`、`process_control_timeout=10s`），`opcache.max_accelerated_files=20000`，`queue:work` 启用 `--memory=128 --max-time=3600` 由 supervisord 优雅轮换。
- **OPS-03** `[载体：发布流水线层]` 合并至 `main` 后按提交构建不可变候选镜像并记录提交与摘要对应关系，不写入浮动 `latest` 或自动触发生产 dispatch；仅在批准窗口由授权人手动晋级已验证摘要。
- **OPS-04** `[载体：发布流水线层]` PR 触发只读隔离验证（无发布凭据、不推镜像、不发 dispatch），独立评审见证实际 diff 后方可合并，不以构建成功代替批准。
- **OPS-05** `[载体：部署与容器层 + L1 入口]` 支持双模运行配置：默认保持文件模式（`/data/flarum/config.php`）；设置 `FLARUM_CONFIG_MODE=env` 时，启动期由 `build/app/render-config.php` 从 `FLARUM_*` 与 `*_FILE` 密钥文件（如只读 `/run/secrets/*`）一次性编译纯 PHP 数组至 `/run/flarum/config.php`（`0640`，建议 `tmpfs` 内存盘，原子替换），配合 PHP-FPM `clear_env = no` 与 OPcache（`validate_timestamps=0`）实现请求期零磁盘读取与零环境变量明文密钥；缺必填项、非法值或 `*_FILE` 不可读时 fail-closed 退出且不回显密钥值（详见 [OPS-05 提案](changes/ops-05-env-config-secrets.md)）。

---

## Verification Scenarios

1. **CORE-01 / OPS-02**：干净安装和升级副本均能打开前后台空参数路由；缺平台依赖、补丁失配或跨身份写入失败则阻断。保留数据库 revision 同时删除磁盘 `public/assets/js` 后，在无手工 `chmod` 且不触发 Redis `FLUSHDB` 的条件下执行定向资产重编译与首屏访问，PHP 产出的目录与 chunk 文件须直接被 Nginx 返回 200，且同库中非资产 Redis 键原样保留。
2. **SEC-01 / SEC-02**：可信代理链得到真实客户端 IP，伪造头不改变对端，历史多值记录原值无损且展示首项。禁用远程头像导入时覆盖注册、已有账号 OAuth 绑定、自动关联、历史 Token 与历史 `ApplyProviderAvatar` 队列任务，观测零头像 DNS 查询与 HTTP 下载。
3. **ASSET-01 / ASSET-04 / ASSET-05 / ASSET-06**：冷缓存加载前后台，扩展只启动一次，页面无 `cdn.jsdelivr.net` 运行期依赖；验证推送、表情、代码高亮、头像显示与取色。以 `www-data` 运行资产发布与定向重编译后内网首屏预热，核对 `flarum-rev-manifest` 懒加载 chunk 及核心 `/xslt-polyfill` 路由在有/无 `cdnUrl` 时均返回 200。
4. **FEATURE-01 / FEATURE-02**：旧 URL 与中日韩标题新建/改名后路由均正确；十分钟内重复评论即使夹有事件帖也拒绝，不同内容、窗口外与 `postWithoutThrottle` 不误拦。核对表格、`customHead`、Fancybox 原图预览（阻断外站 CDN 退回直开原图）、OAuth 弹窗排版与移动端 standalone WebClip 状态栏明暗无穿透。
5. **ASSET-02 / ASSET-03 / FEATURE-03**：完整 boot 后检查 `Manager`、`Util` 内模板与 `FileRepository` 最终实例类型；经真实 `UploadHandler` 验证旧图可读、新图前缀正确、Markdown 文本为空，且 SVG 含伪装样本在落盘前被拒、原允许的非 SVG 文件仍通过。图片尺寸缓存命中正确，探测失败仍可读帖，非白名单不入队。
6. **SEC-03 / SEC-04**：游客、成员、版主与管理员逐组对照页面及 API；越权上传、管理和读取受限内容均被拒；Sitemap 缓存落盘于持久存储，含公开讨论、无用户与受限内容。
7. **OPS-01**：有 `redisConfig` 时验证登录续期、缓存失效、任务消费与调度；无配置时验证替代路径；资产发布与重编译不清空无关 Redis 键。
8. **OPS-03 / OPS-04 / OPS-05**：PR、`main` 与手动事件均无自动生产晋级，窗口外或摘要不符须拒绝；`FLARUM_CONFIG_MODE=env` 下通过 `tests/site-php/render-config.php` 与 `smoke.sh` 验证 `*_FILE` 编译至 `/run/flarum/config.php`、前后端双入口加载、JSON `FLARUM_DISK_DRIVER` 解码与缺项 fail-closed 零密钥回显。
9. **FEATURE-04 / FEATURE-05**：执行 `node tests/site-js/passkey.mjs` 与 `node --test tests/site-js/admin.mjs` 检查 2.x 管理端与论坛端产物；验证冷启动首页、直接进入安全设置页、站内导航进入安全设置页与登录弹窗无 `prototype` 报错、无重复挂载。旧凭据可登录，重放、跨账号管理及越权读取或回滚私帖历史均失败；通过 `tests/site-php/passkey-error-handler.php` 验证 Passkey 路由异常输出脱敏服务端日志与 `X-Request-Id` 且客户端仅返回通用 500 JSON。
10. **FEATURE-06 / FEATURE-07**：执行 `node tests/site-js/katex.mjs`、`php tests/site-php/rich-text.php < tests/site-php/rich-text.json` 与 `php tests/site-php/mathren-legacy.php < tests/site-php/mathren-legacy.json`；验证历史坏 XML 无损修复、公式渲染与引用按钮兼容；验证 Web Push 订阅逐字节区分大小写，超时及 401/403 保留、404/410 仅删过期项。
11. **CORE-02 / CORE-03**：覆盖空库安装、真实副本升级、中断重跑与站点 `post` 迁移未完成拒绝启动；验证删除尾帖后新回复高于旧索引与已读楼号、并发发帖与同标签并发开帖无重号无死锁、RR 快照与 creating veto 回滚不漏号不留空讨论、首帖审核计数幂等与 255 上限。
12. **CORE-04**：通过真实容器绑定与事件派发（见[订阅回归](../../tests/image/subscriptions.php)）验证跳号后首条通知、连续回复去重、已读后再提醒，以及重复消费历史任务不误删已读提醒；Pusher 不可达时发帖和回复成功且超时受控，事务回滚不广播，数据库/权限异常不被吞掉。
