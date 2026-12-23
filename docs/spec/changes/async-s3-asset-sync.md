# 异步 S3 资产发布协调基础

- Status: Proposed
- Date: 2026-12-23
- Target Spec: [现状](../site-customizations.md)

## 背景与目标

资产同步需要跨队列重试与 Redis 清空保持可恢复状态，并避免入口脚本或并发任务在内容依赖尚未上传时发布入口 bundle。协调状态由 MySQL 保存，入口发布脚本以连接级命名锁串行执行。

## ADDED

- 无新增 Spec ID（变更归入既有 `ASSET-05`）。

## MODIFIED

- **ASSET-05** `[目标载体：L2 站点代码]` 对象存储上传分为两阶段：先完成内容寻址 chunk、扩展静态文件、sourcemap 与其他非入口文件，再上传论坛、管理端、common 与 locale 入口 bundle。仅当两阶段均无错误且当前 MySQL 连接仍持有 `flarum_0x_assets_publish` named lock 时，提交缓存的资产 revision、上传选项指纹并删除对应 dirty 标记；失败保持 revision 与 dirty 标记不变。锁只跨越一次同步流程，不维持长数据库事务。MySQL settings 中的 `flarum_0x.assets.requested_generation` 与 `flarum_0x.assets.published_generation` 提供持久单调协调状态：请求同步原子递增 requested generation；执行器成功后单调推进 published generation，并有限轮询处理中途新请求。锁争用以临时失败状态返回，其他子进程错误不推进 published generation。队列任务最多尝试 3 次、单次超时 120 秒并采用 `[5, 15]` 秒退避；锁争用延迟 5 秒释放回队列，有限执行后仍有请求时派发后续任务。
- 同项补充：异步执行仅在配置未显式关闭、未被 `FLARUM_ASYNC_ASSETS=0` 关闭、`flarum-assets` 使用带 bucket 的 `disk_s3`、队列不是同步队列且默认 cache store 支持原子锁时启用。启用、停用、清除前端缓存事件均请求异步同步；设置保存事件仅在 `assets_dirty.admin`、`assets_dirty.forum` 或 `assets_dirty.common` 已标记时请求同步，其他设置保存不触发。任务先递增 MySQL requested generation，再尝试取得三个原生前端重编译 cache lock 并携带 owner 派发；派发失败释放本次取得的锁，generation 保留供每分钟调度补偿。任务收敛或最终失败时按 owner 释放锁；中间重试及后续 generation 派发保留锁。异步门禁关闭时不改变本地磁盘、同步队列或不支持锁的共享部署行为。

## REMOVED

- 无。

## 迁移与回滚契约

- 不新增数据库表或迁移。generation 记录按需写入 Flarum `settings`，不会依赖 Redis 状态；回滚代码后可删除两个 generation setting，不影响既有资产 revision。
- `sync-assets-s3.php` 默认等待 0 秒获取 named lock；离线单测可显式传 `--no-db-lock`。队列协调器使用 5 秒锁超时，锁争用以退出码 75 返回。

## Verification Scenarios

1. **正向 · 上传顺序（ASSET-05）**：非入口文件所属 CommandPool 完成后才启动入口 bundle CommandPool；两阶段都成功后才提交 revision 并清理 dirty 标记。
2. **负向 · 第一阶段失败（ASSET-05）**：第一阶段任一上传失败时不启动第二阶段，revision 保持原值，dirty 标记保留。
3. **正向 · generation 收敛（ASSET-05）**：generation A 同步期间请求 B，成功的有限 pass 推进到 B；已发布值只增不减，达到上限仍有请求时返回 `more_pending`。
4. **负向 · 锁争用或子进程失败（ASSET-05）**：退出码 75 返回 `contended` 且不推进 published generation；其他非零退出抛出异常且同样不推进。
5. **正向 · 已收敛短路（ASSET-05）**：requested 与 published 相等时不启动子进程。
6. **正向 · 运行时门禁与事件（ASSET-05）**：仅 S3 bucket、非同步队列及锁支持 cache 同时满足且未显式关闭时启用；dirty 资产设置保存触发请求，普通设置保存不触发。
7. **正向 · 原生重编译抑制（ASSET-05）**：任务持有原生 admin、forum、common 锁期间原生 dirty 重编译快速路径不执行；过期 owner 释放不得释放新 owner 持有的锁。
8. **正向 · 调度补偿（ASSET-05）**：队列派发异常保留 requested generation；每分钟调度发现 pending generation 后派发补偿任务。
