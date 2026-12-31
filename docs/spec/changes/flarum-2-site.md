# Flarum 2.0.2 站点定制增量

- Status: Accepted
- 部分取代：下文 XSLT / `xslt-wasm.js` 发布与验收条款已由 [2.1.2 升级](flarum-2-1-2-upgrade.md)废止，仅作历史记录。
- Date: 2026-12-21
- Target Spec: [现状](../site-customizations.md)

## 载体收敛原则

本次 2.0 升级沿用官方出口优先原则，将“行为契约（本页）”与“实现载体”解耦，所有 ID 均使用[现状](../site-customizations.md)声明的 5 组固定前缀（`ASSET` / `FEATURE` / `SEC` / `CORE` / `OPS`）：

- **L1 · 配置与官方 Extender**：根 `extend.php` 与 `resources/extend.php` 承接声明式配置装配（磁盘与 CDN URL、Flysystem 公开权限、Redis、Sitemap 排除、Emoji CDN、前端样式与 head 注入）。
- **L2 · 站点代码（根级注册 + 启动期校验 + 运行时验证）**：放在仓根 `src/{Asset,Feature,Security,Core}/` 并通过根 `extend.php` 注册。已安装站点的根 extender 在扩展 extender 之后、应用 boot 之前执行，但扩展 `ServiceProvider::register()/boot()` 与未安装态仍有边界，因此关键覆盖须做启动期绑定检查与运行时真实链路验证，关键扩展缺失或绑定失效须显式报错。
  - 站点自有迁移由独立站点迁移执行器与 `site_migrations` 独立账本管理（仓根 `migrations/{pre-core,post}/`，`Dockerfile` 显式打包），不冒充 core 的 `extension=NULL`，不向 `vendor/*/migrations/` 塞文件。
- **L3 · 最小 Vendor Patch**：由 [`patches/manifest.json`](../../../patches/manifest.json) 按 `candidate` / `verified` / `retained` 三态维护。补丁数量作为维护成本指标，不作为牺牲并发或安全确定性的独立上线目标；当前明确 `retained` 的最小补丁包括 `CORE-02`（核心发帖事务 + 暂留的 5 行 `flarum-tags` 锁）。
- **L4 · 第三方托管 Fork**：`packages/<vendor>/*` 仅保留无 2.x 官方版的 3 个扩展（Passkey、Diff、MathRen），各带 `UPSTREAM.md` 标明来源、改动与退场条件；2.0 生产切换稳定后清理 1.x `js/dist/`、`flarum-webpack-config@2` 与 `extend.php` 版本分支，结束双轨构建。
- **部署与容器层**：承接镜像构建、Nginx 反代、无 `FLUSHDB` 的定向资产重建与预热、以及发布门禁；后续媒体处理（如 imgproxy）在 2.0 稳定后归此层与主站同域统一反代收敛。

## ADDED

- **CORE-04** `[目标载体：L2 站点代码]` 订阅首条未读按上一条留存楼号至当前楼号的半开区间判断，覆盖 `Posted` 与 `PostWasApproved` 两条入口，避免删尾帖、隐藏帖、待审批帖或事件帖留空号后漏通知；不扩大旧帖审批范围，连续回复保持去重，且重复投递或切换队列不得令 `NotificationSyncer` 误将历史提醒标为删除。Pusher 广播和通知派发延后到数据库提交后执行，连接超时为 1 秒，请求总超时为 2 秒，网络传输失败仅记异常类型、不阻断或回滚发帖/回复，异步队列任务保留原有重试策略，不吞掉数据库、权限或程序错误。回滚使用匹配原镜像和快照，切换前排空旧队列并重启 worker。旧任务按原序列化类名执行，回滚时须隔离新类名的任务。
- **OPS-04** `[目标载体：发布流水线层]` 新增隔离的 PR 验证：只读、无发布凭据，不推镜像、不发 dispatch。单独验证候选提交的安装、镜像、迁移、回退和下列场景；逐 ID 附脱敏结果。独立评审后按[维护流程](../../../AGENTS.md)在 PR 内核销差异，不以构建成功代替批准。

## MODIFIED

- **ASSET-02** `[目标载体：L1/L2 站点代码]` 适配 `DiskS3Driver` 与目标文件系统，保留 CDN 回退、本地根和旧对象键，不批量改写历史链接。根 `extend.php` 重定义 `flarum-assets` 与 `flarum-avatars` 磁盘时，必须显式保留公开可见性与八进制权限（`visibility => public`、`directory_visibility => public`、`permissions.file.public => 0644`、`permissions.dir.public => 0755`），且公开资产的上层目录必须允许 Nginx 穿越，避免运行期 PHP `JsDirectoryCompiler` / `RecompileFrontendAssets` 创建 `0700` 目录导致 403；存量 `0700` 目录须一次性修权，`storage/locale` 不放宽。升级与恢复须保留持久卷内不由 `assets:publish` 生成的站点自带静态资产（如 iOS 启动屏目录 `/assets/apple/` 与 CDN 回源脚本 `/assets/assets-retry.umd.js`）。配置独立 `cdnUrl` 时，除单体资源外，须一并覆盖 Flarum 2 的懒加载 JS chunk（`assets/js/*`）与 `xslt-polyfill/dist/xslt-wasm.js` 的跨源与缓存回源。
- **ASSET-03** `[目标载体：L2 站点代码（后续向部署反代层收敛）]` 明确四项运行配置键契约：`fetch_image_size_allow_list`（仅 `http`/`https` 且 host 严格命中时入队探测）、`img_proxy_base`（非空启用签名代理，为空透传原 URL）与签名凭据 `img_proxy_key` / `img_proxy_salt`。格式化器保留原 URL 写入 `origsrc` 并按 `Width(800)` / `Quality(90)` / `FIT` 签发代理 URL（`png`/`jpg` 输出 `jpg`，其余保持原扩展，移除 1.8 的 `?.jpg` 伪后缀 hack）；尺寸缓存键为 `img-size_<sha256(url)>`，失败标记缓存 8 小时（`28800s`）且不参与计算，尺寸不可用则省略。后续按需补齐 `img_proxy_base` 为空时跳过签名器初始化，以及队列任务执行期白名单复检与出站超时上限。
- **ASSET-04** `[目标载体：L1/L2 前端扩展层]` 保留显示与取色的匿名跨域一致性；检查目标 User 模型和 avatar helper，原生满足则不补丁，避免重复参数或破坏签名。
- **ASSET-05** `[目标载体：部署与构建层 + PHP 按需编译]` 生产镜像不安装 Node 也不在容器内跑 Webpack，消费锁定提交的 `js/dist*` 产物。明确区分 `php flarum assets:publish`（仅复制字体、XSLT polyfill 与扩展静态目录）、定向资产重编译（不调用会触发 Redis `FLUSHDB` 的 `php flarum cache:clear`）与运行期 PHP 按需编译。由于 `DatabaseVersioner` 仅检查数据库 revision，磁盘缺失 `public/assets/js/*` 时单靠首屏请求不会自动重建，因此须提供显式、限定范围的资产重编译入口，再通过内网首屏预热核实静态资产 200 可读。
- **ASSET-06** `[目标载体：L1/L2 前端扩展层]` 按 2.x `flarum.reg` 注册机制重接扩展与尾部脚本，保留加载及失败提示，去掉旧 Blade 定时补丁；所有挂载 Flarum 2 懒加载核心组件（如 `UserSecurityPage`、`LogInModal`、`DiscussionComposer` 等）的扩展必须通过 `flarum.reg.onLoad` 延迟挂载并防止重复绑定，禁止冷启动同步访问未加载模块的 `prototype`。
- **FEATURE-01** `[目标载体：L1 扩展层]` 在 `extend.php` 迁移保存监听与限流，先验证旧链接和中日韩文字路由，兼容才沿用空 slug。仅比较作者十分钟内最后一条评论，跳过事件帖；读取已反解析的内容，不重复 unparse，尊重 postWithoutThrottle。
- **FEATURE-02** `[目标载体：L1/L2 前端扩展层]` 重接 LESS、可信 `customHead` 配置与原图预览，改用 `Extend\Frontend('forum')->js(...)` 进入 `JsCompiler` 管线并使用 `flarum.reg.onLoad`，保留排除项。仅包装 HTTP(S) 图片，采用一次性文档委托，不为单个组件保留事件监听。`customHead` 注入的 Apple 启动屏（`apple-touch-startup-image`）与 `fof/pwa` 原生 `/webmanifest` 无冲突且不可由其替代，升级后继续保留；若通过 `customHead` 注入 CDN 失败回源重试脚本（`assets-retry`），须验证与 Flarum 2 懒加载 chunk 兼容并配置有界重试上限，避免 404 死循环。显式登记当前外站前端依赖（Fancybox 3.5.7 via `cdnjs`），外站不可达时退回直接打开原图，不阻断阅读。
- **FEATURE-03** `[目标载体：L2 站点代码]` 保持三项站点行为：S3 上传适配器支持配置 `fof_upload_prefix`、Markdown 图片模板输出空替代文本 `![](URL)`、在任何适配器落盘前按 MIME 类型与 XML 根元素拒绝 SVG（含伪装内容）而不扩大其他文件类型的禁传范围。启动时核验容器及 Util 内模板，使用[实际上传链路](../../../tests/image/upload.php)验证存储行为。
- **FEATURE-04** `[目标载体：L4 托管 Fork]` 适配托管 Passkey，保留凭据、用户绑定、RP ID 和来源约束；挑战单次消费，保留备用登录。管理端优先使用 2.x registry，1.8 回退到 extensionData；论坛端移除顶层 `UserSecurityPage` 运行时 import，改为通过 `flarum.reg.onLoad` 延迟挂载并防重复绑定，消除冷启动 `prototype` 异常。重建产物并保留类型检查；2.0 稳定后移除 1.x `js/dist/` 与 v2 构建链。
- **FEATURE-05** `[目标载体：L4 托管 Fork]` 适配托管 Diff，保留修订、归档及作者关系；列表、序列化和回滚同时检查原帖可见性与操作权限。补齐 `UPSTREAM.md` 登记来源、差异与退场条件；2.0 稳定后移除 1.x `js/dist/` 与 v2 构建链。
- **FEATURE-06** `[目标载体：L4 托管 Fork + L2 渲染兼容]` 适配托管 MathRen 的格式化器和前端包，保留历史标记和别名，不改写正文；渲染前通过站点扩展对历史畸形 XML 做无损只读修复。补齐 `UPSTREAM.md` 并清理旧 `PATCHES.txt`；显式登记当前外站前端依赖（KaTeX via `cdnjs`、asciimath2tex via `unpkg`）及失效回退预期；核实与 `flarum/mentions` 2.x 的选中公式引用按钮。2.0 稳定后移除 1.x `js/dist/` 与 v2 构建链。
- **FEATURE-07** `[目标载体：上游扩展]` 从 askvortsov PWA 转为 FoF PWA。首次运行目标 CLI 前离线映射并核对原 VAPID 密钥对，缺失或冲突即停，不自动生成。保留订阅与用户绑定，endpoint 逐字节区分大小写；仅明确过期的精确匹配记录可因投递失败删除，禁止批量清订阅。
- **SEC-01** `[目标载体：上游默认 + 部署反代层]` 以 `REMOTE_ADDR` 为准；只在直接对端可信且边缘已清洗转发链时提取经验证的客户端地址，否则保留对端。历史 IP 原值无损保留，展示时兼容旧链，禁止截断回写。
- **SEC-02** [L2 站点代码] 禁止远程头像导入，保留本地上传。运行时强制 `fof-oauth.disable_avatars` 开启，启动时检查设置、模型监听器与下载器绑定。创建注册令牌前剥离 `avatar_url`、`avatar_url_2x`、`avatar_url_3x`，读取历史令牌时在内存中过滤相同字段。站点绑定的 `AvatarDownloader` 直接返回空值，覆盖账号关联和历史队列任务。[注册与关联回归测试](../../../tests/image/avatar.php)覆盖新旧令牌和禁用策略。重新开放须先保证固定解析、有界请求及每次重定向和实际连接的公网地址校验。
- **SEC-04** `[目标载体：配置与数据边界]` 按组迁移 `group_permission`，核对扩展、标签范围、上传和 SEO 管理权限；缺映射或授权冲突即停，不扩大默认权限。
- **CORE-01** `[目标载体：官方包 + L1 配置]` 重做 `composer.json` 和锁文件，明确选择官方 core，排除旧 path 遮蔽。逐个核对本地扩展与启用顺序；隔离不兼容项并评审功能损失，不强装、不清数据。用目标路由签名验空参数，不照搬 RouteHandlerFactory 改动。
- **CORE-02** `[目标载体：L3 最小 Vendor Patch（core + 暂留 tags）+ 独立站点迁移执行器]` 讨论与回帖创建在事务内按“用户 → 讨论”顺序加锁，并在权限校验后、关联写入前按 ID 锁定涉及标签以避免外键共享锁升级死锁（`flarum-tags` 5 行补丁暂留，待独立多标签/逆序/编辑并发矩阵证明等价后再评估迁出）。帖子插入在同一事务内锁定讨论行，按 `allocated_number + 1` 分配并推进计数列；插入被 veto 或失败时回滚计数且不遗留空讨论。阅读状态更新保持原子 upsert 与加锁读取。停写迁移由独立站点迁移执行器与 `site_migrations` 独立账本驱动，具备可中断重跑、Fresh install 独立分支、高水位前置校验及未完成拒绝启动门禁，在核心删除旧 `post_number_index` 之前按已有计数、旧索引、现存楼号、末帖号和已读楼号的最大值回填 `allocated_number`，不创建触发器；迁移本身归仓根 `migrations/pre-core/`，移出 `vendor/flarum/core/migrations/`。直接 SQL 导入仅允许离线执行并在恢复写入前完整回填。队列任务与事件帖均沿用 PHP Post model 路径，删除尾帖不复用已分配楼号。Status 仍 Proposed，合并前须独立评审并复验。
- **CORE-03** `[目标载体：L2 站点代码 + 独立站点迁移 post 阶段]` 从 Clark 转为 FoF 首帖审核；迁移计数、阈值、待审状态及分区豁免，保留隐藏不计数规则。审核计数必须具备并发幂等性（条件更新原子认领与递增同事务、保留 255 上限），新增字段由独立站点迁移执行器在 `migrations/post/` 管理，不向 `vendor/` 塞入迁移文件。兼容策略：历史旧帖该标记列保持 `NULL` 不做全量回填，若旧帖后续再次被审批可首次计入一次，之后保持幂等。
- **OPS-01** `[目标载体：L1 扩展层 + 部署层]` 核对目标适配器、配置键和队列命令。按 `extend.php` 配置分别验缓存、会话、队列，隔离版本命名空间，排空旧任务，明确会话失效策略。资产发布与升级脚本禁止调用会触发 Redis `FLUSHDB` 的全库清缓存命令。
- **OPS-02** `[目标载体：部署与容器层]` 重做 `Dockerfile` 与 `build/` 启动脚本，严格检查 PHP 平台和扩展（含 GD WebP 支持），镜像显式打包仓根 `migrations/`。限制写入目录，队列、调度与 Web 使用兼容的非特权身份，迁移不随进程启动。Web 进程运行期按需编译产出的资产目录及上层父目录须与 Nginx 读取穿越权限兼容，不依赖手工补 `chmod`；`publish-assets` 不执行全库 `cache:clear`；PHP-FPM 关闭 `opcache.validate_timestamps` 时，修改运行配置后须重启或重载 FPM。
- **OPS-03** `[目标载体：发布流水线层]` 任何合并前先隔离 `build-image.yml` 的旧发布链。合并后按实际合并提交构建不可变候选，复验并记录提交与镜像摘要对应关系；仅在批准窗口由授权人手动晋级同一摘要。摘要或提交变化须重新验证审批。

## REMOVED

- **ASSET-01** 删除 Composer 两处 vendor sed；Pusher 已打包客户端，Emoji 改由 `SiteServiceProvider` 将 `flarum-emoji.cdn` 默认值覆写为 `https://cdnjs.cloudflare.com/ajax/libs/twemoji/17.0.2/`（避开 `cdn.jsdelivr.net`，且保留后台显式配置覆盖能力）；`s9e` 代码高亮通过 `src/Asset/ConfigureHighlightJs.php` 自托管 `/assets/hljs-loader/loader.min.js`（官方 1.0.36，SRI 一致）并将 `data-hljs-url` 指向 `https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.11.0/`，消除前端对 `cdn.jsdelivr.net` 的运行期依赖。其余外站前端资源依赖统一登记在 `FEATURE-02` 与 `FEATURE-06`，不再通过安装期脚本改写 `vendor/`。
- **SEC-03** 删除 Sitemap Provider 补丁，通过 Sitemap 3.1.0 官方 `removeResource` Extender 排除用户，不依赖后台默认值。Nginx 同时转发索引和编号分页，重建缓存并逐页检查 XML。
- ASSET-05 / OPS-02：去掉根目录 dist-core 复制依赖和忽略平台要求的安装参数；仅在上游已修复且测试通过后移除对应 PHP 补丁。
- OPS-03：移除 main 和手动构建对 latest 的写入及自动生产 dispatch；禁止从 PR 发布。

## 迁移与回滚

1. 先用隔离副本演练升级路径及恢复。切换前停写、排空队列、停调度与旧进程，保存旧摘要及同一时点的数据库、配置、资产和对象快照；核对可恢复性、扩展顺序和授权。
2. 在批准窗口停掉全部写入进程，用已验证的镜像摘要运行 `/start-app.sh site-migrate --offline`。执行器持锁依次运行 `pre-core`（校验高水位）→ 官方 core 与扩展迁移→ 站点迁移 `post`（校验 `site_migrations` 完成状态；未完成拒绝启动业务）。仅失效隔离命名空间内的目标缓存键，严禁 `php flarum cache:clear`（Redis `FLUSHDB`）及 `FLUSHALL`。移走 `storage/locale` 生成文件后执行 `publish-assets` 与定向资产重编译，分角色启动后内网首屏预热核实 `public/assets/js/*` 与 `xslt-polyfill` 静态 200；只读验收通过再开放写入。
3. 迁移失败、越权、资源异常或任务积压时保持停写，停新进程，整套恢复快照与旧摘要，隔离新任务，复测后重开。不靠降级镜像或卸载扩展回退；已产生新写入则先冻结并对账，禁止覆盖。

## Verification Scenarios

1. CORE-01 / OPS-02：干净安装和升级副本均能打开前后台空参数路由；缺平台依赖、补丁失配或跨身份写入失败则阻断。保留数据库 revision 同时删除磁盘 `public/assets/js` 后，在无手工 `chmod` 且不触发 Redis `FLUSHDB` 的条件下执行定向资产重编译与首屏访问，PHP 产出的目录与 chunk 文件须直接被 Nginx 返回 200，且同库中非资产 Redis 键原样保留。
2. SEC-01 / SEC-02：可信链得到客户端，伪造头不改变对端，历史多值记录逐字不变。允许导入时公网图成功，非公网解析或跳转被拦；禁用时覆盖注册、已有账号 OAuth 绑定、自动关联、历史 Token 与历史 `ApplyProviderAvatar` 队列任务，网络观测证明零头像 DNS 查询与 HTTP 下载。
3. ASSET-01 / ASSET-04 / ASSET-05 / ASSET-06：冷缓存加载前后台，扩展只启动一次；断包有提示。验证推送、表情、头像显示与取色，跨域失败可回退。
   迁移后、开放流量前以 www-data 运行资产发布与定向资产重编译，再执行内网首屏预热。核对前后台及不同 locale 的 `flarum-rev-manifest` 懒加载 chunk 与 XSLT polyfill/wasm 在有/无 `cdnUrl` 时均可正常加载，在无原生 XSLT 的浏览器验证实际转换和站点脚本启动。
4. FEATURE-01 / FEATURE-02：旧 URL 和中日韩标题新建、改名后路由均正确才保留空 slug。普通用户十分钟内重复评论即使夹有事件帖也拒绝；仅有事件帖、不同内容、窗口外和 postWithoutThrottle 均不误拦，格式化文本只反解析一次。检查表格、head 与原图预览，头像不弹窗；阻断 Fancybox 外站 CDN 时点击图片仍能直接打开原图且不阻塞页面。
5. ASSET-02 / ASSET-03 / FEATURE-03：完整 boot 后检查 `Manager`、`Util` 内模板与 `FileRepository` 最终实例类型；经真实 `UploadHandler` 覆盖公有/私有/共享文件及长驻 worker，验证旧图可读、新图前缀正确、Markdown 文本为空，且 SVG 含伪装样本在对象存储写入前被拒绝、原允许的非 SVG 文件仍通过。缓存命中尺寸正确，探测失败仍可读帖，非白名单不入队。
6. SEC-03 / SEC-04：游客、成员、版主和管理员逐组对照页面及 API；越权上传、管理和读取受限内容均被拒，站点地图有公开讨论、无用户与受限内容。
7. OPS-01：有配置时验证登录续期、缓存失效、任务消费和调度；无配置时验证预定替代路径，断连不得静默丢任务或重复执行；资产发布流程不得清空无关 Redis 键。
8. OPS-03 / OPS-04：模拟 PR、main 和手动事件，均无自动晋级；窗口外或摘要不符须拒绝。注入迁移失败，恢复旧摘要后复查登录、授权和附件。
9. FEATURE-04 / FEATURE-05：执行 `node tests/site-js/passkey.mjs` 检查两套管理端资源的三个注册项；在浏览器验证冷启动首页、直接进入安全设置页、站内导航进入安全设置页与登录弹窗，确认无 `prototype` 报错、无重复挂载且 Passkey 登录与设置入口正常显示。旧凭据可登录，重放、跨账号管理及越权读取或回滚私帖历史均失败。认证失效或历史泄露即停服，恢复原凭据绑定、修订归档和授权，隔离异常会话并复测。
10. FEATURE-06 / FEATURE-07：渲染前通过站点扩展仅修复未闭合的旧图片和代码块后多余的根结束标签，保持存储原文，验证正常 XML 和不可修复的输入均不变。旧公式预览与正文一致；在浏览器验证选中含公式正文时的引用按钮（与 `flarum/mentions` 2.x 兼容）及外站 KaTeX CDN 不可达时的降级表现；旧订阅可投递，大小写不同端点互不影响，超时及 401/403 保留，404/410 只移除对应过期项。回滚配套恢复密钥和订阅。
    在相同环境运行 `php tests/site-php/rich-text.php < tests/site-php/rich-text.json`。合成源码对应 1.8.23 XML 及去除脚本与属性后的 HTML。复核引用列表、代码、图片、中文链接。#35 和 #54 记录直接解析的历史行为，编辑器别名和转义另验，调整解析顺序时逐例审查差异。
    在启用 MathRen、Markdown 和 BBCode 的隔离站根目录运行 `php tests/site-php/mathren-legacy.php < tests/site-php/mathren-legacy.json`。六组合成正文须重现 1.8.23 的 XML，旧 XML 渲染后行内和块级数量须匹配。另在浏览器复核矩阵与分式、代码和金额原样保留。编辑器单美元别名须按迁移设置单测，API 用显式标签。
11. CORE-02 / CORE-03：覆盖空库安装、真实副本升级、建列成功但回填中断后的重跑、以及站点 `post` 迁移未完成时拒绝启动。删除尾帖后迁移，首条新回复必须高于旧索引和已读楼号。通过真实容器派发验证阈值前后、255 上限、豁免组与隐藏不计数规则；并发回复及事件帖无重号。多位作者并发在同一标签开帖无死锁，核对成功数、首帖与标签讨论数。RR 事务已建立旧快照时，另一连接通过 PHP Post model 提交高号帖子，旧事务随后回复仍按计数列协议取得下一楼号。注入 creating veto 和插入失败，均不得遗留帖子或增加 allocated_number；外层回滚不得留下帖子或计数。干净安装存在并正确回填 allocated_number、无触发器；离线导入后回填再恢复写入。首帖失败不留空讨论，旧 queued message 仍经 PHP model 写计数列，不重复写帖、计数或推送。
12. CORE-04：通过真实容器绑定与事件派发验证 `Posted` 与 `PostWasApproved` 跳号后首条通知、连续回复去重、已读后再提醒，以及重复消费历史任务时既有已读提醒不被 `NotificationSyncer` 误标删除。Pusher 不可达时开帖和回复仍成功、区分连接超时与总超时，站内通知可读，事务回滚不广播，数据库/权限异常不被吞掉。回滚使用匹配的原镜像和快照。
    在同一条 107 楼已读记录上分别执行上游与站点任务，每轮回滚后再对照。上游按当前收件人撤回已不在名单中的提醒。站点任务只补发缺失提醒，保留既有记录的已读和删除状态。隐藏、删除及恢复仍由独立监听器处理。核验步骤见 [订阅回归](../../../tests/image/subscriptions.php)。
