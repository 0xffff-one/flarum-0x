# 站点规格与定制工作流

1. **分类与 ID 单一真源**：[`docs/spec/site-customizations.md`](docs/spec/site-customizations.md) 是全站定制分类与 ID 前缀的唯一真源（每个 H2 章节绑定唯一大写前缀：`ASSET` / `FEATURE` / `SEC` / `CORE` / `OPS`）。先读现状按稳定 ID 核对源码、交付物和缺口；小修、勘误、无行为变化的重构不写 delta。
2. **增量提案**：跨版本、权限、数据或发布行为变更先在 `docs/spec/changes/` 写[增量提案](docs/spec/changes/flarum-2-site.md)。标明 Status、Date、Target Spec；按 ADDED、MODIFIED、REMOVED 列 ID、行为契约、目标载体层、迁移和回滚；Verification Scenarios 写正反例和预期。新行为沿用真源已声明的 5 组前缀递增编号，旧号不复用，禁止私造新前缀。
3. **行为契约与实现载体分离**：`docs/spec/` 只声明行为不变量、安全边界与验收场景，不把 vendor 文件行号或 diff 细节写死为需求。具体实现按阶梯选型，优先使用 Flarum 官方出口：
   - **L1 · 配置与官方 Extender**：根 `extend.php`、`resources/extend.php` 与 `config.php` 驱动的声明式装配；
   - **L2 · 站点代码（无条件加载）**：放在仓根 `src/`（按 `Asset/`、`Feature/`、`Security/`、`Core/` 模块化并通过根 `extend.php` 无条件注册，确保永远在所有扩展之后启动且不能在后台被误关），通过服务容器重绑、装饰器、模型事件或监听器替换承载，不修改 `vendor/`；站点自有迁移放仓根 `migrations/`（分 `pre-core/` 与 `post/`），不塞入 `vendor/*/migrations/`；
   - **L3 · 最小 Vendor Patch（`patches/`）**：仅当 L1 / L2 无法触及（例如核心 Eloquent 模型内部方法无官方 hook）时允许使用。每个 `.patch` 必须在 [`patches/manifest.json`](patches/manifest.json) 登记 Spec ID、不可替代理由、退出条件与验证入口；**禁止在 patch 中向 `vendor/*/migrations/` 塞入新迁移文件**；
   - **L4 · 第三方托管 Fork（`packages/<vendor>/*`）**：仅用于上游停止维护或长期无目标版本适配的第三方扩展；每包须带 `UPSTREAM.md` 说明来源、差异与退场条件，绝不混入站点私有业务逻辑；
   - **部署与容器层**：`Dockerfile`、`build/`、Nginx 反代与发布流水线，不与应用层 PHP 代码混写。
4. **外部扩展管理**：Packagist 上游包以 `composer.json` + `composer.lock` 精确锁版本为真源。凡通过 Composer 升级核心或第三方扩展，须先审计目标版本 changelog 与关键 diff（迁移脚本、配置键变更、移除的类/路由、以及与本站 L1–L4 定制的重叠或替代关系），并在 PR 描述或增量提案中留痕，再进入验证与合并。纯上游扩展无站点契约变化时不进 `docs/spec/`；被站点 L1–L4 耦合或出现能力重叠的上游扩展升级时须同步清理冗余定制并跑对应 Spec ID 的回归验证。
5. **验收与校验**：实现 PR 逐项附脱敏证据，独立评审见证实际 diff 后，在同一 PR 回写现状与提案状态（明确采纳才标 Accepted）。每次改动运行 `node docs/spec/check.mjs`，强制校验分类前缀真源、章节前缀一致、链接、ID 覆盖以及 `patches/manifest.json` 与磁盘补丁一致。
6. **公开仓边界**：公开文档不写主机名、私有仓库、内部拓扑、凭据或运行数据。PR 验证与发布分离，合并后仅在批准窗口手动按已验证镜像摘要晋级。
