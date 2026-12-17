# 站点规格工作流

1. 先读[现状](docs/spec/site-customizations.md)，按稳定行为 ID 核对源码、交付物和缺口。小修、勘误、无行为变化的重构不写 delta。
2. 跨版本、权限、数据或发布行为变更先在 `docs/spec/changes/` 写[增量提案](docs/spec/changes/flarum-2-site.md)。标明 Status、Date、Target Spec；按 ADDED、MODIFIED、REMOVED 列 ID、路径、取舍、迁移和回滚；Verification Scenarios 写正反例和预期。新行为分配新 ID，旧号不复用。
3. 实现 PR 逐项附脱敏证据，独立评审见证实际 diff 后，在同一 PR 对照评审结论回写现状、链接和提案状态。明确采纳才标 Accepted，不另设 PR 外审批；沉默、测试通过或合并不自动算验收。未决项保持 Proposed。
4. 运行 `node docs/spec/check.mjs` 检查结构、本地链接和 ID 覆盖。默认的 `flarum-2-site.md` 须覆盖全部现状；传入其他增量文件路径时只要求变更项有验证场景，保留空章节。ID 用大写字母加连字符和两位数字，每份文件仅在条目开头加粗声明一次，引用不加粗；新 ID 在 ADDED 声明。
5. 公开文档不写主机名、私有仓库、内部拓扑、凭据或运行数据。PR 验证与发布分离；先隔离现有自动触发，合并后仅在批准窗口手动按已验证镜像摘要晋级。
