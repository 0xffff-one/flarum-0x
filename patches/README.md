# Vendor Patches & Candidate Build

本目录只承载 **L3 最小 Vendor Patch**。每条补丁的 Spec ID、三态处置（`candidate` / `verified` / `retained`）、不可替代理由、重开/退出条件与验证入口以 [`manifest.json`](manifest.json) 为单一真源，由 `node docs/spec/check.mjs` 强制校验。

## 选型阶梯与准入规则

1. **优先官方出口与根级站点代码**：能通过 L1（根 `extend.php` / `resources/extend.php` 声明式配置）或 L2（仓根 `src/{Asset,Feature,Security,Core}/` 的容器覆写、模型事件、监听器替换 + 独立 `site_migrations` 执行器）实现的定制，不进入本目录。
2. **三态治理**：
   - `candidate`：静态源码已找到官方出口，待真实运行时与负对照验证后移除；
   - `verified`：替代实现已通过真实运行时与负对照验证（收尾时随补丁一并删除）；
   - `retained`：因缺少官方 hook、并发敏感或安全路径未闭合而明确保留，必须写清 `reopen_condition`。
3. **禁止新增 vendor 迁移**：不得在 patch 中向 `vendor/*/migrations/` 塞入新的迁移文件。站点迁移由仓根执行器独立记账。
4. **上游升级动作**：先跑回归测试判断哪些补丁已被上游修复可直接删除，仅对 `retained` 的最小补丁做 rebase 并刷新 `upstream.sha256` / `patched.sha256`。

## Reproduce

```sh
node docs/spec/check.mjs
docker build -t forum:integration .
node tests/site-js/verify.mjs
node tests/site-js/passkey.mjs
bash tests/image/smoke.sh forum:integration
```

The build downloads public artifacts and checks locked advisories. The test needs local MySQL 8.4, Bash, OpenSSL and jq. It uses a fresh internal network and a disposable volume; it does not expose ports. Installation and migrations are explicit, never part of startup. Mounts must provide readable config, writable storage and assets for `www-data`, and a Redis data directory owned by `redis`. Queue and scheduler require explicit `START_QUEUE=true` and `START_SCHEDULER=true` respectively; leave off until driver and job isolation are verified.

The three `dev-main` aliases mirror the committed `packages/` directories, not remote branches. Keep them with both Composer files. SEO and Syndication remain pinned prereleases. The dependency stage applies `sh patches/apply.sh` once to a clean vendor tree. Review upstream and resulting hashes independently on every update. Audit does not cover local changes or browser bundles.

## 站点迁移

仅在隔离副本或已批准的停写窗口操作。先备份数据库、停掉 HTTP、队列、定时任务和其他写入方。`--offline` 表示操作方已确认停写，MySQL 命名锁只协调迁移与启动检查，无法暂停旧进程。 迁移遇锁立即失败，启动检查最长等待 5 秒，超时仍拒绝启动。

- 升级时以应用身份运行 `/start-app.sh site-migrate --offline`。同一连接持锁完成旧楼号回填、官方迁移和审批列初始化。直接运行未带停写确认的 `php flarum migrate` 或通过网页升级会被拒绝。
- 新站先用官方 `php flarum install` 安装核心，再在首次写入前运行 `/start-app.sh site-migrate --offline --fresh`。该模式要求目标核心版本和空的讨论、帖子、阅读记录表。
- 启用 `flarum-approval` 和 `fof-first-post-approval` 后运行 `/start-app.sh site-check`。应用、队列和调度进程启动时也会检查版本、列结构、扩展和迁移账本。
- 站点回填中断时保持停写，排除故障后重跑原命令。官方迁移中断须另核对上游 DDL。缺失旧索引且无可信站点账本的旧候选库须从升级前快照重建。回滚恢复配套快照与原镜像。

使用本地 1.8.23 镜像运行 `bash tests/image/smoke.sh forum:integration "$LEGACY_IMAGE"` 验证合成升级和故障恢复。省略第二个参数执行空库安装及完整业务回归。
