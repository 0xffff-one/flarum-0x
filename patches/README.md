# Vendor Patches & Candidate Build

本目录只承载 **L3 最小 Vendor Patch**。每条补丁的 Spec ID、处置方向、不可替代理由、退出条件与验证入口以 [`manifest.json`](manifest.json) 为单一真源，由 `node docs/spec/check.mjs` 强制校验。

## 选型阶梯与准入规则

1. **优先官方出口与无条件加载的站点代码**：能通过 L1（根 `extend.php` / `resources/extend.php` 声明式配置）或 L2（仓根 `src/{Asset,Feature,Security,Core}/` 的 DI 覆写、模型事件、监听器替换 + 仓根 `migrations/`）实现的定制，不进入本目录。
2. **补丁必登记**：任何新增或保留的 `*.patch` 必须在 `manifest.json` 登记合法 Spec ID（须命中 `docs/spec/site-customizations.md` 声明的 5 组前缀）、为什么 L1/L2 不可行、退出条件与回归测试；`apply.sh` 继续保留版本强锁、`upstream.sha256`、`--fuzz=0`、`patched.sha256` 与 `php -l`。
3. **禁止新增 vendor 迁移**：不得在 patch 中向 `vendor/*/migrations/` 塞入新的迁移文件。当前清单中标为 `adds_vendor_migration: true` 的遗留项须按 `migration_remediation` 迁至仓根 `migrations/` 后方可合入 `main`。
4. **上游升级动作**：先跑回归测试判断哪些补丁已被上游修复可直接删除，仅对 `keep-minimal` 的核心发帖补丁做最小 rebase 并刷新摘要。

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
