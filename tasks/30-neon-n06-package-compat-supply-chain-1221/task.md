# 施工包 N06　签名包、兼容判定与供应链（Neon 核心开发）

> 已获老板批准（INBOX-27：批准 Neon 执行 N01/N02/N03/N04/N06）。
> 严禁调用任何子代理；严禁擅自启 Docker/独立 MySQL/PG 容器做开发（仅自动化测试可用）；交付前必须跑通门禁并清理临时产物。

## 权威设计依据
请先完整阅读 `../design_contract.md`（Astra 6.3 独立深审定案）及仓内 `N00` 已冻结契约（`contract/openapi.yaml`、`contract/api-conventions.md`、`server/plugin/sandadmin/contract/kernel-api-surface.json`）。

## 本包范围与交付
独占范围：
- `server/plugin/sandadmin/src/Module/Package/PackageArchive.php`
- `server/plugin/sandadmin/src/Module/Package/PluginPackageManifest.php`
- `server/plugin/sandadmin/src/Module/Package/PackageSignature.php`
- `server/plugin/sandadmin/src/Module/Package/PackageTrustStore.php`
- 新增 `PluginCompatibility` 等校验类及配套单测

交付要求（严格对照 `../design_contract.md` 的 N06 与 P0-08/P0-14/D02）：
1. 支持 D02 标准发行 ZIP 载荷（`plugin/<app>/`、`plugin\...` 命名空间）与真实迁移声明（解除原有的 `PLUGIN_MIGRATIONS_FORBIDDEN` 阻断，改为受控白名单与校验）。
2. 沿用 `databases` 字段并补齐 `database_requirements`（PG/MySQL 版本下限、必选与可选扩展如 `pgvector`）、依赖版本与反向依赖校验。
3. 强制保留命名空间禁止清单（`Sandadmin\`、`Webman\`、`Workerman\`、`support\`、`app\` 等）及对象前缀/未登记载荷拦截（禁止插件自报前缀取得删表权）。
4. 包摘要、Ed25519 签名、SBOM 与 lockfile 校验；所有拒绝路径零副作用。
5. 严禁修改 N01/N02/N03/N04 独占目录。

## 验收与提交流程
1. 跑通 `bash tools/pre-merge.sh --fast`（含 PHPUnit、PHPStan、deptrac 等）及本包新增全部测试，确保全部 PASS。
2. 清理所有临时缓存和产物，提交到分支 `feat/1x-n06-package-compat-supply-chain-1221`（带 DCO `Signed-off-by`）并推送到 `origin`。
3. 使用 `gh pr create --base main --head feat/1x-n06-package-compat-supply-chain-1221 --title "feat(package): 落地 N06 签名包、数据库兼容判定与安装闸"` 创建 PR（如果 `origin/main` 尚未包含 N00，请先基于含 N00 的基线创建 PR）。
4. 输出 PR 链接、改动文件列表、核心契约核对项与门禁实跑结果。
