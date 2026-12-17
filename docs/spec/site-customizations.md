# 0xFFFF 站点定制 · Flarum 1.8.23

- Status: Current（源码基线，非运行验收）
- Date: 2026-12-17
- Source: `2f8abb445` · [2.0.2 提案](changes/flarum-2-site.md)

## 1. 核心与请求

- **CORE-01** `composer.json` 从 `packages/*/*` 取本地包，`composer.lock` 的 core 是 dev-main；版本据 `packages/flarum/core/src/Foundation/Application.php`。本节及下节路径相对该 core 目录。`src/Http/RouteHandlerFactory.php` 的 toForum、toAdmin 显式接受 `?string`。
- **IP-01** `src/Http/Middleware/ProcessIp.php` 默认 REMOTE_ADDR（缺失用回环），直接采信非假值 HTTP_X_FORWARDED_FOR 全串，不验代理；`src/Api/Serializer/AccessTokenSerializer.php` 仅展示按逗号加空格切分的首项，不清洗存储。存在伪造和分隔符差异。
- **AVA-01** `src/User/Command/RegisterUserHandler.php` 导入 avatar_url 仅收 HTTP(S)，拒绝异常数字主机、localhost 及部分非公网 IP 字面量。未保证域名解析和跳转后的地址安全。

## 2. 启动与交付

- **BOOT-01** `views/frontend/app.blade.php` 用 setTimeout 推迟启动，尾部脚本有机会先执行；解析 JSON、隐藏加载提示，再 load → bootExtensions → boot。启动异常显示错误并重抛；JSON 解析在 try 外，定时器也不保证异步资源就绪。
- **AVA-02** `js/src/common/models/User.tsx` 给可解析头像 URL 追加 `cors=1`，失败保留原值；取色用 anonymous，`js/src/common/helpers/avatar.tsx` 对含标记 URL 同样设置。两个 dist 包均有标记，不代表跨域响应头已验证。
- **DIST-01** `src/Forum/ForumServiceProvider.php` 和 `src/Admin/AdminServiceProvider.php` 分别加载 `js/dist/forum.js`、`js/dist/admin.js`；`src/Formatter/XsltPolyfill.php` 用同目录 xslt-polyfill。`js/package.json` 的 build-0x 额外复制到仓根 `js/dist-core`，不是加载入口；类型另建，未证实产物可复现。
- **CDN-01** 仓根 `composer.json` 的 post-install-cmd 用 sed 改 `vendor/flarum/` 下 pusher 和 emoji 的 `js/dist/forum.js` 外链；压缩文本变化可导致静默失配。

## 3. 站点挂钩与依赖

以下路径从仓根起。`extend.php` 注册站点行为，不据此推定实际配置。

- **POST-01** `src/Extend/Misc/GenerateCustomSlugWhenSaving.php` 保存讨论时清空 slug。ThrottleApi 对新讨论和新回复，取作者十分钟内 ID 最大的帖子，反解析后与提交内容严格相等才报重复；未限定评论，可能命中事件帖；core `src/Post/CommentPost.php` 读取内容已反解析，存在二次处理风险。`src/Post/PostCreationThrottler.php` 有 postWithoutThrottle 豁免，本站回调本身无此判断。
- **UI-01** 加载 `resources/less/` 下 post-table.less、custom.less，前置 prefetchUrlList 的 DNS 预取、预连接和原样 customHead；落地页中间件已注释。Fancybox 通过 compat 扩展 CommentPost.oncreate，优先原图，跳过表情、头像及 IP 区图片，依赖外部资源。
- **IMG-01** `src/Extend/ImageSize/` 的 ConfigureImgs、FormatImgs 处理 IMG 和 UPL-IMAGE-PREVIEW，留 origsrc，可签名代理；src 硬拼 `?.jpg`，已有查询串有风险。仅白名单主机查尺寸，缺缓存入队 `Job/FetchImageSizeJob.php`，命中按宽补高，已有高度跳过。失败也缓存，读取失败标记后仍可能按尺寸取值。
- **DISK-01** `disk_s3_config` 键存在时注册 `src/Extend/DiskS3/DiskS3Driver.php`；注册不等于选用。assets、avatars 保持本地目录，按 cdnUrl 替换 URL 基址。
- **UP-01** `composer.json` 注册 `patches/fof-upload-*.patch` 三项（Upload 1.9.1）：Manager 注入 S3 的 fof_upload_prefix，MarkdownImageTemplate 输出空替代文本 `![](URL)`，FileRepository 在净化前拒绝 MIME 小写后以 image/svg 开头的文件；未证明能识别伪装内容。配置要求补丁失败即退出。
- **MAP-01** `patches/fof-sitemap-1.patch` 从 Sitemap 2.6.1 Provider 去掉 User；不等于限制用户页访问。
- **AUTH-01** core 的 `src/Group/Permission.php` 从 group_permission 映射组授权；扩展开关、顺序和实际授权不在锁文件。[SEO 迁移说明](../fof-seo-upgrade.md) 要求核对新旧 canConfigure 授权，不能假定已迁移。
- **REDIS-01** 仅非空 redisConfig 注册 `fof/redis` 1.1.6（队列、缓存、会话）；`build/supervisor/supervisor.conf` 独立启动 Redis、应用、队列与调度，不保证连接成功或命令可用。

## 4. 托管扩展与发帖

前四项由 Composer path 管理，路径相对 `packages/`，仅确认代码存在。

- **PASS-01** `hikarilan/flarum-passkey-login/src/Controllers/PasskeyAssertionController.php` 按会话用缓存标记挑战已消费，验证后更新序列化凭据并登录；依赖缓存原子性。
- **DIFF-01** `the-turk/flarum-diff/src/Api/Controllers/ListDiffController.php` 检查 viewEditHistory 后按帖子 ID 取历史；`Commands/RollbackToDiffHandler.php` 区分本人和全局回滚权限。不能据此证明隐藏帖历史也受保护。
- **MATH-01** `the-turk/flarum-mathren/extend.php` 配置 KaTeX、行内和块级分隔符及别名，`src/ConfigureTextFormatter.php` 配置格式化；实际设置可能不同。
- **PUSH-01** `askvortsov/flarum-pwa/src/PushSender.php` 读 VAPID 密钥，发送失败仅 404/410 删订阅；`Api/Controller/AddPushSubscriptionController.php` 按 endpoint 查找，另有数量淘汰。查询未显式限定大小写。
- **APPROVE-01** 仓根 `vendor/clarkwinkelmann/flarum-ext-first-post-approval/src/Listeners/`（锁定 1.0.1）：UnapproveNewPosts 区分新讨论阈值和累计阈值，豁免 firstPostWithoutApproval；CountPostApprovals 不计隐藏帖。
- **TX-01** core `src/Discussion/Command/StartDiscussionHandler.php` 先存讨论，首帖异常时捕获 Exception 删除讨论补偿；`src/Post/Command/PostReplyHandler.php` 保存回复，`src/Post/Post.php` 创建时按讨论取最大楼号加一。未见覆盖全程的事务或显式串行锁，不能推定并发安全。

## 5. 镜像与发布

- **RUN-01** `Dockerfile` 用 PHP 8.5 FPM、Nginx，Composer 忽略平台要求，依赖 `patches/*php85*` 适配可空参数，不构建 JS。配置和资产软链到持久卷，`build/app/site.php` 指定存储路径。`build/app/start-app.sh` 应用分支递归改 storage、assets 属主为 www-data；Supervisor 以 root 启动，队列和调度未显式降权，有异主写入风险。
- **REL-01** `.github/workflows/build-image.yml` 在 main 每次 push（含纯文档）或 workflow_dispatch 时推 latest 和短 SHA 标签，再请求生产构建 dispatch。无 PR 验证、摘要审批或手动触发分支保护逻辑；并发分组不能阻止误发，发出请求也不证明部署成功。
