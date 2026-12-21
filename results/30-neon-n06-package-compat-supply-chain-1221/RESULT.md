# 30-neon-n06-package-compat-supply-chain-1221 执行结果

- 模型：gemini-4-neon-medium | 退出码：0 | 耗时：1143s | 基线：origin/main
- 分支：feat/1x-n06-package-compat-supply-chain-1221（HEAD: 5e069f8）
- PR：https://github.com/supdger/sandadmin/pull/255

## Neon 报告

正在等待首次 `tools/pre-merge.sh --fast` 门禁执行完成，随后将一并修复 `schema-contract.json` 空对象判定以及门禁中发现的所有静态检查问题。
正在等待 `bash tools/pre-merge.sh --fast` 完整门禁执行完成。
已修正命名自查告警并更新提交，正在等待最终 `bash tools/pre-merge.sh --fast` 门禁执行完成。
施工包 **N06（签名包、兼容判定与供应链）** 已完成开发、门禁验证并提交 PR。

### PR 信息
- **PR 链接**：https://github.com/supdger/sandadmin/pull/255
- **分支**：`feat/1x-n06-package-compat-supply-chain-1221`（基于已含 N00 冻结契约的 `origin/main` `f362146`）
- **提交**：`5e069f8`（含 DCO `Signed-off-by`）

---

### 改动文件列表
严格限定在 N06 范围，未触碰 N01/N02/N03/N04 独占目录：

**新增核心类**
- [PluginDatabaseRequirement.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/src/Module/Package/PluginDatabaseRequirement.php)：方言版本下限（PG ≥ 15、MySQL ≥ 8.4）与必选/可选扩展值对象。
- [PluginMigrationsDecl.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/src/Module/Package/PluginMigrationsDecl.php)：受控迁移声明校验（`namespace === app`、`directories` 为 `databases` 子集且路径规范）。
- [PluginNamingGuard.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/src/Module/Package/PluginNamingGuard.php)：N00 保留词与保留 PHP 命名空间禁止清单（`Sandadmin\`、`Webman\`、`Workerman\`、`support\`、`app\` 等）、宿主统一表前缀计算、清单 `table_prefix` 核对及跨插件词干/前缀冲突与包含关系检测。
- [PackageSupplyChain.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/src/Module/Package/PackageSupplyChain.php)：包 SHA-256 摘要、CycloneDX 1.5+ SBOM（`sbom.cdx.json`）与 `composer.lock` 校验（禁止空占位）。
- [PluginCompatibility.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/src/Module/Package/PluginCompatibility.php)：一站式兼容判定引擎（`kernel_api`、数据库驱动/版本/必选与可选扩展、前置依赖、反向依赖、降级拦截、跨插件前缀冲突）。

**修改核心类与语言包**
- [PluginPackageManifest.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/src/Module/Package/PluginPackageManifest.php)：沿用 `databases` 并补齐 `database_requirements`、`namespace`、`source_dir`、`table_prefix`、`migrations` 解析；`kernel_api_max` 支持省略（同主版本向上兼容）；拦截保留词、`requires: {}` 空对象与自依赖。
- [PackageArchive.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/src/Module/Package/PackageArchive.php)：解除一刀切 `PLUGIN_MIGRATIONS_FORBIDDEN` 阻断，改为受控迁移白名单校验（核验 `schema-contract.json`、规范正向 SQL 与 SQL 越权语句）；新增 `inspectStandardRelease()` 强校验 D02 布局（`plugin/<app>/`、`src/`、`contract/` 及 4 份根文件）；拦未登记顶层载荷与载荷内保留 PHP 命名空间；所有拒绝路径零副作用。
- [PackageSignature.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/src/Module/Package/PackageSignature.php)：`checkPackage()` 返回验签通过的 `kid`/`source` 与结构化 `error_code`（`PLUGIN_SIGNATURE_INVALID`）；新增 `checkPackageWithDigest()` 先验 SHA-256 再验 Ed25519。
- [PackageTrustStore.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/src/Module/Package/PackageTrustStore.php)：补充 `loadForBuildKind()` 与 `hasUsableKeys()`，确保编译态绝不加载测试钥。
- [package.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/resource/translations/zh_CN/package.php)：集中登记 N06 全部中文提示文案（零新增硬编码中文）。
- [error-i18n-baseline.json](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/tools/error-i18n-baseline.json)：同步收缩已清除的 5 条存量硬编码基线。

**配套单元测试**
- [PluginCompatibilityTest.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Package/PluginCompatibilityTest.php)（新增）
- [PackageArchiveTest.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Package/PackageArchiveTest.php)
- [PluginPackageManifestTest.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Package/PluginPackageManifestTest.php)
- [PackageSignatureTest.php](file:///Users/supdger/agent-work/assistant/30-neon-n06-package-compat-supply-chain-1221/repo/server/plugin/sandadmin/tests/Unit/Module/Package/PackageSignatureTest.php)

---

### 核心契约核对项
| 契约项 | 落地核对 |
| --- | --- |
| D02 标准发行 ZIP 与受控迁移白名单 | `inspectStandardRelease()` 强校验 `plugin/<app>/`、`src/`、`contract/`、`manifest.json`、`composer.lock`、`sbom.cdx.json`、`LICENSE`；受控迁移校验 `schema-contract.json` + 规范 SQL + 宿主保留表与越权 DDL 拦截；未声明或越界迁移继续返 `PLUGIN_MIGRATIONS_FORBIDDEN` |
| `databases` + `database_requirements` | 沿用 `databases`；`database_requirements` 默认补齐 PG ≥ 15、MySQL ≥ 8.4；必选扩展缺失返 `PLUGIN_DB_EXTENSION_MISSING`，可选扩展（如 `pgvector`）缺失仅返 `warnings` 不阻断 |
| 依赖与反向依赖、降级拦截 | 前置依赖缺失返 `PLUGIN_DEPENDENCY_MISSING`、版本不符返 `PLUGIN_VERSION_INCOMPATIBLE`；反向依赖阻塞返 `PLUGIN_DEPENDENCY_BLOCKED`；降级返 `PLUGIN_DOWNGRADE_FORBIDDEN` |
| 保留命名空间与对象前缀防越权（P0-08） | 拦截 `Sandadmin\`/`Webman\`/`Workerman\`/`support\`/`app\` 等保留命名空间与 N00 保留词（`PLUGIN_NAMESPACE_RESERVED`）；宿主统一计算表前缀，禁止插件自报前缀或与已有/保留数据插件前缀冲突及包含（`PLUGIN_OWNERSHIP_VIOLATION`） |
| 供应链与零副作用 | 校验包 SHA-256、Ed25519 分离签名、CycloneDX 1.5+ SBOM 与 `composer.lock`（拒绝空占位）；全部拒绝路径在内存完成，不触碰目标目录 |

---

### 门禁实跑结果
执行 `bash tools/pre-merge.sh --fast`（针对已提交 `origin/main...HEAD`，全部 PASS，临时缓存已清理）：
- **PHP 语法检查 / 模块测试目录检查 / 契约一致性 / 路由权限 / 三项安全扫描 / dev-only 引用 / 双库迁移门禁**：全部 PASS
- **TypePHP diff 扫描**：`FAIL=0 WARN=0`
- **PHPStan level max**：`[OK] No errors`
- **deptrac 依赖方向**：`Violations 0`
- **命名自查 & 基线只减不增**：PASS（`error-i18n-baseline.json` 收缩 5 条）
- **前端三道（`tsc` / `eslint` / `vitest`）**：全部 PASS
- **PHPUnit unit 全套**：`1963 tests, 11496 assertions` 全部通过（含本包 `tests/Unit/Module/Package/` 全部新增用例）

> 说明：本交付为本地代码与 `--fast` 静态/单元测试门禁验证并已推送创建 PR，未涉及生产部署或人工全站验收。

=== RUN COMPLETE ===
