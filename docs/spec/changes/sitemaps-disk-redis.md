# `flarum-sitemaps` 支持 `disk_redis` 驱动以摆脱单机 Sitemap 磁盘依赖

- Status: Accepted
- Date: 2026-12-22
- Target Spec: [现状](../site-customizations.md)

## 背景与目标

`fof/sitemap` 在 `cache` 模式下默认将体积较小、随发帖持续更新的索引与分页 XML写入本地 `/data/flarum/storage/sitemaps`，是 `flarum-assets` 迁出 R2 后应用容器残留的最后一块有状态单机目录；同时 Sitemap 随发帖与定时构建持续更新，不适合反复读写对象存储。本次变更通过 Flarum 官方 `Extend\Filesystem()->driver()` 新增可插拔 `disk_redis` 驱动（复用既有 `redisConfig` 与 `predis/predis`），使共享主机/无 Redis 环境保持本地盘降级默认，生产容器通过 `FLARUM_DISK_DRIVER` 将 `flarum-sitemaps` 无缝切入 Redis。

## ADDED

- 新增 `src/Extend/DiskRedis/DiskRedisDriver.php` 与 `src/Extend/DiskRedis/RedisFlysystemAdapter.php`：当 `config['redisConfig']` 非空时在 `extend.php` 注册 `disk_redis` 文件系统驱动，按单盘 Hash（`flarum:disk:<diskName>:files` / `:meta`）持久化对象并保留 `$localConfig['url']` 同源域名语义（确保 `fof/sitemap` `DeployProvider` 直接走 `Disk` 而无需 `ProxyDisk`）。

## MODIFIED

- **SEC-03** `[目标载体：L1 官方 Extender + L2 站点代码 + 部署层]` 保留 `fof/sitemap` 排除用户资源与默认本地 `/data/flarum/storage/sitemaps` 缓存行为，同时支持经 `FLARUM_DISK_DRIVER` 将 `flarum-sitemaps` 切换至 `disk_redis`（Redis Hash），实现无本地磁盘写入的跨副本共享 Sitemap 缓存；Redis 清空后由 `fof/sitemap` 既有 `TriggerBuildJob` 自动重建。

## REMOVED

- 无移除项（本地 `/data/flarum/storage/sitemaps` 软链与默认 `local` 驱动继续保留作为降级默认）。

## 迁移与回滚契约

- **默认向后兼容**：未在 `FLARUM_DISK_DRIVER` 中为 `flarum-sitemaps` 指定 `disk_redis` 时，维持本地盘缓存，既有部署零改动。
- **切换至 `disk_redis`**：在 `FLARUM_DISK_DRIVER` 中增加 `"flarum-sitemaps":"disk_redis"`，重建容器后执行 `php flarum fof:sitemap:build`，确认 `/sitemap.xml` 与 `/sitemap-0.xml` 返回 `200` 且内容位于 Redis Hash `flarum:disk:flarum-sitemaps:files`。
- **回滚边界**：从 `FLARUM_DISK_DRIVER` 移除 `flarum-sitemaps` 并重建容器、执行 `php flarum fof:sitemap:build` 即可立即切回本地盘缓存，无不可逆数据变更。

## Verification Scenarios

1. **正向 · `DiskRedisDriver` 读写与 URL 契约（SEC-03）**：运行 `tests/site-php/sitemaps-disk-redis.php`，验证 `put`、`exists`、`get`、`size`、`files`、`delete` 与同源 `url()` 在真实 Redis 上完整闭环。
2. **正向 · `fof/sitemap` 端到端 Redis 构建与 HTTP 输出（SEC-03）**：在 `tests/image/smoke.sh` 中将 `flarum-sitemaps` 切至 `disk_redis`、清空本地 `public/sitemaps/*.xml` 后执行 `php flarum fof:sitemap:build`，验证本地目录零 XML 落盘、Redis Hash 存在 `sitemap.xml` 与 `sitemap-0.xml` 且 `GET /sitemap.xml` 返回 `200` 及 `<sitemapindex`。
3. **负向 · 缺少 `redisConfig` 时 Fail-Closed（SEC-03）**：`DiskRedisDriver::build()` 在配置缺少 `redisConfig` 时立即抛出 `RuntimeException`，不静默回落到本地磁盘。
