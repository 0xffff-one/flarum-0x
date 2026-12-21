# 环境变量与密钥分离配置模式（OPS-05）

- Status: Proposed
- Date: 2026-12-21
- Target Spec: [现状](../site-customizations.md)

## 公开可审计与私有密钥边界

本提案把「配置装配契约与校验逻辑」与「生产密钥真源」解耦：

- **公开可审计面（本仓持有）**：环境变量命名白名单（`FLARUM_*`）、`*_FILE` 文件密钥读取规则、必填项与格式 fail-closed 校验、启动期单文件编译到 `tmpfs` 内存盘的权限与原子落盘逻辑、OPcache 零请求期磁盘读取路径，以及纯合成占位值回归测试。
- **私有边界（不进入本仓）**：真实域名、主机名、桶名、账号标识、密钥文件与部署编排均留在私有部署层，本仓绝不包含默认密钥或真实运行拓扑。

## ADDED

- **OPS-05** `[目标载体：部署与容器层 + L1 入口]` 支持双模运行配置：默认保持现有文件模式（`/data/flarum/config.php`），向后兼容所有既有安装、测试与回滚路径；显式设置 `FLARUM_CONFIG_MODE=env` 时，容器启动期（`start-app.sh`）调用 `build/app/render-config.php` 从 `FLARUM_*` 环境变量与 `*_FILE` 密钥文件（如容器只读挂载的 `/run/secrets/*`）一次性编译生成单个纯 PHP 数组文件 `/run/flarum/config.php`（建议挂载 `tmpfs` 内存盘，权限 `0640`、原子替换、不落宿主机持久卷）。PHP-FPM 开启 `clear_env = no`，`site.php` 与 `extend.php` 在 `env` 模式下直接 `require /run/flarum/config.php`，经 OPcache（`validate_timestamps=0`）一次编译常驻共享内存，请求期零磁盘读取与零密钥文件 syscall。所有 `*_FILE` 读取去除首尾换行；缺少必填项（`FLARUM_URL`、数据库主机/库名/用户/密码）、`*_FILE` 指向不存在或不可读路径、非法 URL/端口、或 `FLARUM_CUSTOM_HEAD_FILE` 缺失时立即 fail-closed 退出且绝不在标准输出或错误输出中回显任何密钥值。

## MODIFIED

- **ASSET-03** `[目标载体：L2 站点代码]` 保持四项运行配置键契约不变；补充在 `img_proxy_base` 为空时跳过 `UrlBuilder::signed` 签名器初始化，避免未启用图片代理时因空凭据触发异常或多余构造。

## REMOVED

- 无。

## Verification Scenarios

1. **OPS-05**：运行 `php tests/site-php/render-config.php` 验证：① 完整合成 `FLARUM_*` + `*_FILE`（含尾部换行）+ `FLARUM_CUSTOM_HEAD_FILE` 可编译出合法 PHP 数组且输出文件权限为 `0640`；② 缺失必填项、缺失 `*_FILE` 路径或非法 URL/端口均以非零码 fail-closed 退出；③ 错误输出与 stdout 均不包含任何合成密钥值；④ 容器内以 `FLARUM_CONFIG_MODE=env` 启动时 `site.php` 与 `extend.php` 正常读取 `/run/flarum/config.php`，不依赖 `/data/flarum/config.php`，且默认文件模式回归（`tests/image/smoke.sh`）完全不变。
2. **ASSET-03**：验证 `img_proxy_base` 为空时 `FormatImgs` 跳过签名器初始化并原样透传图片 URL；`img_proxy_base` 非空时维持既有的 `Width(800)` / `Quality(90)` / `FIT` 签名行为。
