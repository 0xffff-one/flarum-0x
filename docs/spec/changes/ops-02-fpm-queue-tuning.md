# PHP-FPM 进程池、OPcache 槽位与 Queue Worker 生命周期显式治理

- Status: Proposed
- Date: 2026-12-23
- Target Spec: [现状](../site-customizations.md)

## 背景与目标

容器此前沿用 `php:8.5-fpm-alpine` 默认进程池（`pm.max_children=5`、`pm.max_requests=0`、`request_terminate_timeout=0s`）与无上限常驻 `queue:work` 进程，在内存受限宿主机上既缺少慢请求/长跑泄漏兜底，又在高并发或大扩展闭包下容易触及 `opcache.max_accelerated_files=10000` 上限。本次变更在容器运行配置层显式收敛 PHP-FPM、OPcache 与 Queue Worker 参数，零业务代码改动。

## ADDED

- 无新增 Spec ID（变更归入既有 `OPS-02`）。

## MODIFIED

- **OPS-02** `[目标载体：部署与容器层]`
  - `build/app/zzz-forum.conf` 显式配置 `process_control_timeout=10s`、`pm=dynamic`、`pm.max_children=8`、`pm.start_servers=2`、`pm.min_spare_servers=1`、`pm.max_spare_servers=3`、`pm.max_requests=500` 与 `request_terminate_timeout=60s`；
  - `build/app/opcache.ini` 将 `opcache.max_accelerated_files` 由 `10000` 提升至 `20000` 并移除 PHP 7.2+ 已废弃的 `opcache.fast_shutdown=1`；
  - `build/app/start-app.sh` 的 `queue` 模式为 `php flarum queue:work` 追加 `--memory=128 --max-time=3600`，触达阈值后优雅退出并由 supervisord 自动拉起。

## REMOVED

- 移除 `build/app/opcache.ini` 中已废弃的 `opcache.fast_shutdown=1`。

## 迁移与回滚契约

- **上线发布**：纯容器运行时配置变更，直接重建 `flarum-0x` 容器即可生效，无需数据库迁移或资产重编译。
- **回滚边界**：切回上一镜像摘要即可立即恢复旧 FPM/OPcache/queue 参数，无不可逆状态。

## Verification Scenarios

1. **正向 · FPM 池与 OPcache 参数生效（OPS-02）**：运行 `bash tests/image/smoke.sh`，校验容器内 `php-fpm -tt` 输出 `pm.max_children = 8`、`pm.max_requests = 500`、`request_terminate_timeout = 60s`、`process_control_timeout = 10s`，且 `ini_get("opcache.max_accelerated_files") >= 20000`。
2. **正向 · Queue Worker 生命周期参数（OPS-02）**：校验 `build/app/start-app.sh` 的 `queue` 分支包含 `--memory=128 --max-time=3600`，且完整 `smoke.sh` 队列消费与健康检查回归全部通过。
3. **负向 · 非法 FPM 配置阻断（OPS-02）**：若 `zzz-forum.conf` 存在语法或参数错误，`php-fpm -tt` 返回非零退出码并在 `smoke.sh` 中阻断发布。
