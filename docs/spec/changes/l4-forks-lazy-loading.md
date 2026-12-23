# L4 Fork 按需资源加载

- Status: Proposed
- Date: 2026-12-23
- Target Spec: [站点定制规格](../site-customizations.md)

## ADDED

无新增规格 ID；本提案细化已有稳定 ID 的资源加载契约。

## MODIFIED

- **ASSET-06**：允许 L4 前端扩展以交互触发的动态 `import()` 分离重组件；MathRen 仅在公式节点出现时插入 KaTeX CSS，URL 通过 `flarum-assets` 磁盘生成，重复渲染不重复插入。目标载体：L4 Fork；无需数据迁移；回滚为恢复原 CSS 装配和静态组件导入。
- **FEATURE-04**：Passkey 安全设置 UI 与别名弹窗按需加载独立论坛 chunk，同时保留 `flarum.reg.onLoad` 延迟挂载和防重复绑定。目标载体：L4 Fork；无需数据迁移；回滚为恢复静态导入。
- **FEATURE-05**：Diff 修订列表与对比弹窗按需加载独立论坛 chunk。目标载体：L4 Fork；无需数据迁移；回滚为恢复静态导入。
- **FEATURE-06**：KaTeX CSS 的公开 URL 由 `flarum-assets` 磁盘解析，实际出现公式节点时插入 link 并防止重复。目标载体：L4 Fork；无需数据迁移；回滚为恢复全局 CSS 注入。

## REMOVED

无移除项。

## Verification Scenarios

1. **ASSET-06 / FEATURE-06**：无公式页面不插入 KaTeX stylesheet link；首次加入 `.mathren-block` 或 `.mathren-inline` 节点后插入一个 stylesheet，重复节点和重渲染仍只有一个 link，且 URL 来自 ForumResource 的磁盘解析值。
2. **FEATURE-05**：Diff 首页未打开编辑历史时不加载列表和对比 chunk；打开编辑历史后能显示修订列表，点击可见修订后能打开对比弹窗。
3. **ASSET-06 / FEATURE-04**：Passkey 冷启动仍通过 `flarum.reg.onLoad` 注册安全页扩展；进入安全设置时加载管理 UI，注册凭据后按需加载别名弹窗，重复安全页加载不重复挂载。
4. 三个扩展的 `forum.js` 与新增 chunk 均由 Flarum 2 资产编译链构建并可读取；现有 Passkey、管理端和 MathRen 回归脚本通过。
