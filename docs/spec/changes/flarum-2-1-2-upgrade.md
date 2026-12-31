# Flarum 2.1.0 → 2.1.2 安全升级

- Status: Accepted
- Date: 2026-12-31
- Target Spec: [现状](../site-customizations.md)

## 上游审计

对照 [2.1.1 / 2.1.2 更新记录](https://github.com/flarum/framework/blob/v2.1.2/CHANGELOG.md) 与两版 lock 指向的发行包：

- 2.1.1 修复邮件翻译占位符、图片尺寸判定和讨论可见性检查；2.1.2 客户端在发送前拒绝带父目录段的 API 路径（[GHSA-42q4-gq63-878r](https://github.com/flarum/framework/security/advisories/GHSA-42q4-gq63-878r)），限制密码确认尝试，并收紧登出跳转与提交值校验。用户资源仍保留头像处理入口；订阅任务和 Pusher 服务绑定仅调整闭包返回类型，不替代站点通知与媒体策略。
- 核心新增两项迁移：固定配色继续锁定，`auto` 不变；`show_post_source` 仅在原值为真时迁为访客 `viewPostSource` 权限，随后移除旧键。已用官方扩展无新增迁移；mentions 修正回滚逻辑。调度器引入 `vlucas/phpdotenv`，不改变站点配置来源。
- 上游仍按现存楼号分配，未覆盖删除尾帖后的高水位、创建串行化与已读状态锁。tags 改为仅移除已取消的可见标签、无损同步提交标签，未提供写入前的行锁。站点保留两处补丁，不还原旧版全量同步。

## ADDED

- 无新增 Spec ID。

## MODIFIED

- **CORE-01** `[上游标准包 + L1]` 核心与 15 个官方扩展精确锁定 `2.1.2`。依赖包括 Illuminate 13.50、Carbon 3.17、JSON API Server 0.1.6；最小追加更新仅涉及 Predis 3.9.0 和 PKI Framework 1.7.0。
- **CORE-02** `[L3]` 保留发帖事务和新建讨论标签锁，沿用版本、补丁前后 SHA-256 与零模糊匹配门禁。
- **ASSET-02 / ASSET-05** `[L2 + 构建层]` 本地与 S3 发布均在编译前定向失效 formatter 缓存，避免沿用旧预览脚本，不执行会清空共享 Redis 的全局缓存清理。

## REMOVED

- 不删除 Spec ID。上游预览已不依赖浏览器 XSLT，移除了 `XsltPolyfill`、中间件、路由、加载器和静态包。废止[静态化定制](xslt-polyfill-static-asset.md)及相应发布、校验步骤，不主动删除持久卷或远端历史对象。

## 迁移与回滚

批准窗口内停写并备份数据库和持久卷，执行 `/start-app.sh site-migrate --offline`、`site-check`、`publish-assets` 后预热。旧镜像不能直接启动在新库上。首次新写入前可恢复配套快照与旧镜像；已有新写入时保持停写并核对增量，不直接覆盖。

## PR #139 独立评审处理

独立评审覆盖 `755a5726c..4bdb0f953`，提出三项修改。经明确批准采纳 2.1.2 契约，现状与文档索引同步更新，旧 XSLT 发布及验收条款标为失效。以下场景补齐两种配色与授权分支，以及上游客户端拒绝请求的离线验证；不将客户端拒绝等同于服务器响应。

## Verification Scenarios

1. **CORE-01 / CORE-02**：Docker 构建通过 Composer 校验、安装、平台检查和零公告审计；任一受保护文件漂移应阻断构建。
2. **CORE-02 / ASSET-02 / ASSET-05**：`bash tests/image/smoke.sh <候选镜像>` 验证并发发帖、媒体与通知、S3 配置、入口和 chunk；首页加载论坛脚本且不再引用旧 polyfill。
3. **CORE-01**：`bash tests/image/smoke.sh <候选镜像> <旧版镜像>` 在隔离的 2.1.0 合成库上连续迁移两次。版本均为 2.1.2，自动配色保持，关闭源码显示的站点不新增访客授权。旧镜像拒绝新库，恢复配套快照后通过启动检查和资产发布。在恢复的旧库启用源码显示、预置成员授权并设定固定深色，再迁移两次：仅新增访客授权，成员授权保留，深色锁定且不允许用户切换。
4. **CORE-01**：`node tests/site-js/api-path.mjs <候选镜像>` 从本地镜像加载上游客户端请求方法和路径检查函数。普通合成路径进入模拟传输一次，含父目录段的路径在传输前被拒绝，不发出网络请求。
