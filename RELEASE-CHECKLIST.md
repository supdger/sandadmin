# 发布验收清单

本文档记录发布前必须完成的书面验收清单。每项按实际执行勾选，并保留对应证据；未执行或证据缺失的项不得计为通过。

## 新用户验收关卡

以从未接触过本仓库的新用户身份，在全新环境中走完整安装链路：

- [ ] 在全新目录克隆 `main`，不复用任何已有工作目录或缓存配置。
- [ ] 准备一个一次性 PostgreSQL 数据库（如 `createdb sandadmin_gate`），验收结束后可整体丢弃。
- [ ] 确认运行环境不携带 `PGGSSENCMODE`；启动命令统一使用 `env -u PGGSSENCMODE` 前缀，不在 shell 环境或 `.env` 中手动设置。
- [ ] 严格按 README 默认流程执行：`server/` 下 `composer install`，随后 `php start.php start`；不设置 `COMPOSER_AUTH`、不改任何 composer 配置、不添加手动环境变量。
- [ ] 按 README 走安装向导：访问 `/core/install`，填入控制台输出的安装令牌、数据库连接信息和管理员账号，完成初始化并进入后台。
- [ ] 市场对 SandAI 只点击一次「直接安装」，确认无需额外用户操作即自动带入 SandIAM 及前后端依赖；安装完成后 SandAI 页面可正常打开。
- [ ] 检查 `server/runtime/logs/workerman.log`（或实际日志路径），确认无 `exit status 11`。
- [ ] 模拟一次依赖安装失败（如断网或临时指向不可达源）：界面给出通俗的失败原因，点击一次「重试」后安装成功；失败现场无残留锁文件与 `host-*.json`。
- [ ] 清理：停止前端与 Webman 进程，`dropdb` 一次性数据库，删除整个验收目录。
- [ ] 每一步留存证据：关键请求/响应摘要、对应日志行、各步骤耗时；证据随验收记录归档，不写入仓库。

## AI 自描述验收（条件触发）

全新 AI 会话盲测，完整流程、冻结项、输入隔离与通过判定见
`.agents/skills/sandadmin1x-ai-loop/references/ai-blind-test.md`，验收记录按
`.agents/skills/sandadmin1x-ai-loop/references/ai-blind-test-record-template.md`
填写。它不是每个业务 PR 的常规合并门禁，命中以下任一条件时必须执行：

- 仓库根 `AGENTS.md` 内容变化；
- `.agents/skills/` 下任何 skill 内容变化；
- 交付门禁（合并前门禁清单、CI 必过 check、本地合并前脚本）变化；
- 开发期 MCP 工具面变化；
- 1.x 发布候选验收（每个发布候选一次，本节即该次落点）。

- [ ] 本次发布核对触发条件：命中则已按 `ai-blind-test.md` 执行盲测，验收记录（含证据包 sha256、token 统计、通过判定）归档并可复核；未命中任何条件则在此写明「未触发」及理由，不许静默跳过。
- [ ] 已执行的盲测：人工实现提示次数为 0，改动全部落在冻结的允许目录白名单内，适用门禁全部通过；规范或工具缺陷修复后已重开全新会话复测，无原会话提示词补丁冒充通过。

## 安全与合规

- [ ] 仓库根 `SECURITY.md` 存在且含漏洞报送条款（《网络产品安全漏洞管理规定》2 日报送义务、补丁发布前不公开细节）；缺失或条款不全不放行。
- [ ] `server/public/.well-known/security.txt` 的每个 Contact 都是当前可用渠道；新增安全邮箱等联系方式必须先填真实地址再发布，发布物不得携带占位联系方式。
- [ ] 已指定《网络产品安全漏洞管理规定》要求的工信部漏洞报送责任人（剩余项：未指定前不得勾选）。
- [ ] `SECURITY.md` 的报送条款与披露政策表述已经法务复核（剩余项：未复核前不得勾选）。

## CI 门禁与发布产物

- [ ] 合并前必过 check（名称一字不差，分支保护按此清单配置）：`phpunit`、`phpstan`、`dependency-audit`、`security-regression`。
- [ ] 发布产物文件名核对：`sandadmin-<版本>.tar.gz`、`sandadmin-<版本>.sbom.json`（CycloneDX 1.5）、`sandadmin-<版本>.provenance.json`。
- [ ] SBOM 与 provenance 已由 `dependency-audit` job 经 `build-release.sh --self-check` 产出，并以 artifact `release-metadata` 上传，可下载核对。
- [ ] 正式出包给齐 `--package-trust-root`、`--assembly-signing-key-file`、`--assembly-signing-key-id`，并用同一脚本跑过 `bash tests/release-assembly-e2e.sh`（`dependency-audit` job 内执行首装前启动与重启）。
- [ ] `deploy-assembly-pg` 与 `deploy-assembly-mysql` 已通过：Compose 首装与升级、装配缺失或篡改拒启、裸机带插件升级和不匹配包停服前拒绝。
- [ ] 免登录入口断言已随 `build-release.sh --self-check` 生效：`tools/check-no-dev-login.php` 对全包（含 vendor/plugin 与前端产物）扫描 dev-login 路由、DevPrincipal 等 dev 链符号，命中即判红；发布包中不应存在任何免登录入口。
- [ ] M-27 核对项：`server/composer.json` 的 `require.php` 为 `>=8.4` 且 `config.platform.php` 为 `8.4.x`；composer.lock 的 `platform` 与 `platform-overrides` 与之一致；CI 全部 `setup-php` 使用 `8.4`。
