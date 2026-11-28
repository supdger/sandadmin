# RESULT — hr1c-pubkey-kid-revoke-1128

## 1. 结论

- 已从 #127 分支续做 HR1-c 本轮指定范围，并对 `main` 打开未合并 PR：**https://github.com/supdger/sandadmin/pull/131**。
- 最终核实 PR 状态：`state=OPEN`、`mergedAt=null`、`mergeCommit=null`、`isDraft=false`。
- 没有合并、没有发布、没有产出生产包、没有运行 `tools/build-release.sh` 产包。
- 本 PR 从 #127 分支续做，因此包含 #127 已有提交，这是任务预期；#127 本身仍未合并。
- 制品签名保护信任根本身仍是发布安全链剩余缺口：当前发布链只有 SHA-256/SBOM/provenance，尚无内核制品签名与验签链。PR 文档与 PR 说明已如实写明，未把 SHA-256 或 provenance 冒充为制品签名。

## 2. PR、分支与基线

| 项 | 值 |
| --- | --- |
| PR | https://github.com/supdger/sandadmin/pull/131 |
| PR number | 131 |
| state | OPEN，未合并 |
| base | `main` |
| branch | `feat/hr1c-pubkey-kid-revoke-1128` |
| head / commit | `5a794a81fecb9e8ebaa247430bf230b1c9919e38` |
| 开工基线 SHA（#127 head） | `eab418359bbc5095713dfa899c5b2c18b961132d` |
| 工作树 | `/Users/supdger/agent-work/assistant/hr1c-pubkey-kid-revoke-1128/repo` |

开工/推送核对：

- 远端 `refs/heads/feat/plugin-trust-root-1128` 为 `eab418359bbc5095713dfa899c5b2c18b961132d`。
- `git merge-base --is-ancestor eab418359bbc5095713dfa899c5b2c18b961132d HEAD` exit 0，本分支确实叠在 #127 head 之上。
- 推送前查过开放 PR，没有只做本范围（公钥内嵌 + kid + 离线吊销 + 部署方 CLI 白名单审计）的仍开放 PR；因此新建 #131，没有重复开单。
- 远端 `refs/heads/feat/hr1c-pubkey-kid-revoke-1128` 现为 `5a794a81fecb9e8ebaa247430bf230b1c9919e38`。
- 普通 `git push -u origin feat/hr1c-pubkey-kid-revoke-1128`，exit 0；未强推、未 `--force-with-lease`、未 `--no-verify`。

## 3. 实际模型记录

- 本轮实际使用模型为 **`swe-2-1-high`**。
- 用户明确要求不要另开下级会话，本轮未派生子代理；因此没有子代理模型偏离问题。
- `~/.local/share/devin/cli/sessions.db` 中本任务两个会话（中断前 `pumped-burrito`、续跑 `evanescent-gondola`）assistant 消息的 `generation_model` 去重结果只有：`swe-2-1-high`。
- 未使用 Fable、Fusion、Opus、Ultrafast，也未使用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。

## 4. 实现内容

### 4.1 官方公钥内嵌与发行注入

涉及文件：

- `server/config/package-trust-root.json`
- `server/config/package-trust-test-keys.json`
- `server/src/Module/Package/PackageTrustFile.php`
- `server/src/Module/Package/PackageTrustKey.php`
- `server/src/Module/Package/PackageTrustSet.php`
- `server/src/Module/Package/PackageTrustStore.php`
- `tools/package-trust-root-check.php`
- `tools/build-release.sh`

实现口径：

- 信任根 schema 固定为 `version=1`、`keys`、`revoked_kids`，严格闭合；未知字段、坏 JSON、重复 kid、重复公钥、坏 base64、错误密钥长度、指纹不一致都使信任配置 fail-closed。
- 每把公钥带 `kid`、`alg=Ed25519`、base64 raw 32-byte public key 与 `sha256(raw public key)` lowercase hex 指纹；加载时重算指纹，不信任文件声称值。
- 仓内生产信任根 `server/config/package-trust-root.json` 保持 `keys=[]`：公开仓库不含正式官方公钥；空信任根不是放行，而是官方签名包因未知 kid fail-closed。
- 正式发布构建通过 `tools/build-release.sh --package-trust-root <path>` 注入受控信任根；注入前 `tools/package-trust-root-check.php --require-official` 校验 schema、kid 范围、密钥长度、base64、重复项、指纹，并要求至少一把未吊销正式 `official-` key。
- `server/config/package-trust-test-keys.json` 只含 development-only 测试 key；只有 `server/build-manifest.json` 严格为 `development` 时才并入受信集合，编译制品不接受 `official-test-` key。该文件已加入 `tools/dev-only-paths.txt`，发布包会剔除。

### 4.2 kid 选钥与签名侧车

涉及文件：

- `server/src/Module/Package/PackageSignature.php`
- `server/src/Module/Package/PackageExecutor.php`
- `tools/package-ops`

实现口径：

- 签名侧车必须是严格 JSON 信封 `{ "kid": "...", "alg": "Ed25519", "sig": "..." }`，不多字段、不缺字段。
- `alg` 必须严格等于 `Ed25519`，`sig` 必须是 base64 解码后 64 字节签名。
- 验签按侧车 `kid` 从信任根、development 测试 key（仅 development 构建）与本地白名单合并后的受信集合选钥。
- 无 kid、kid 格式非法、未知 kid、不在信任根/白名单、坏信封、旧裸签名/base64 过渡格式、签名与包字节不符，全部验签失败。
- `tools/package-ops` 的 `--pubkey` 逐次传入任意公钥入口已退役；测试断言传入 `--pubkey` 按未知参数 exit 2。
- 验签仍先于 zip inspect/unpack；`PackageExecutor::applyPackage` 顺序为构建闸 → 验签 → 解包前检查 → 后续写入。

### 4.3 离线吊销与轮换窗口

- `revoked_kids` 随信任根文件下发并按 kid 生效。
- `PackageTrustSet::key()` 对命中吊销表的 kid 直接返回无钥；`PackageSignature` 在查钥前先判吊销，因此即使同名公钥仍在 `keys` 中也拒绝。
- 多把未吊销受信公钥可以并存；测试覆盖轮换窗口内两把 official key 分别签名均可通过，吊销其中一把后只有另一把仍通过。
- 白名单文件禁止携带 `revoked_kids`；本地部署方不能用白名单文件吊销官方 key。

### 4.4 部署方 CLI 白名单与审计

涉及文件：

- `server/src/Module/Package/PackageTrustAddition.php`
- `server/src/Module/Package/PackageTrustAudit.php`
- `tools/package-ops`

实现口径：

- 新增 `php tools/package-ops trust-add <kid> <pubkey-file>` 与 `php tools/package-ops trust-list`。
- 后台界面没有新增、修改、删除部署方公钥入口，也没有新增 HTTP 写入口。
- 部署方 kid 不得使用 `official-` 前缀，防止冒充官方 key。
- 白名单文件为 `server/runtime/package-trust/whitelist.json`（runtime 不进 git）；缺失按空白名单，损坏 fail-closed。目录/文件尽量 0700/0600，候选文件同目录写入后 rename 生效。
- `trust-add` 顺序为锁定白名单 → 暂存候选 → 写审计 → rename 生效；审计失败、数据库不可用或白名单损坏都不激活 key。
- 审计复用 `sand_system_audit_log`：`actor_type='system'`、`actor_id=null`、`actor_name` 来自 `SAND_PACKAGE_OPS_ACTOR` 或操作系统用户名（截断）、`module='plugin'`、`action='package_trust_add'`；target/changes 记录 kid、公钥指纹、动作、时间，不记录公钥全文、私钥、DSN 或连接串。
- `trust-add` 不接受 `--registry memory`，没有无库绕过口；`trust-list` 只输出 kid 与指纹，不输出公钥材料。

### 4.5 编译版、环境变量与 `signature_verified`

- 编译版/生产宿主仍禁止 install/upgrade/uninstall；这比“编译版禁止安装未签名包”更强，签名有效也不能安装。
- 构建形态仍只认 `server/build-manifest.json` 的 `build_kind`；`APP_ENV`、`SAND_COMPILED`、`SAND_PACKAGE_OPS` 不参与判定。
- `signature_verified` 只在真实 Ed25519 验签通过时为 true；`--allow-unsigned` 只豁免完全缺失签名且结果必须为 false。
- malformed signature、legacy 裸签名、未知 kid、吊销 kid 均不能被 `--allow-unsigned` 放行。
- 未新增任何 `signature_verified` 硬编码 true；最终成功路径使用 `PackageSignature::checkPackage()` 返回的真实布尔值。

### 4.6 文案与文档

- 本轮新增 CLI/验签/白名单/信任根校验用户可见文案集中在 `server/resource/translations/zh_CN/package.php`，代码经 `PackageText::message()` 读取；1.0 只提供 zh-CN。
- 未扩大 #127 既有的 PackageOps 中文问题串硬编码面；那部分属于既有安装器实现，本轮按“不借机大范围重构”约束未整体迁移。
- `server/docs/plugin-signing-keys.md` 已更新实现现状，明确哪些已一致、哪些仍是缺口；没有把制品签名保护写成已完成。

## 5. 验收覆盖矩阵

| 验收点 | 证据 |
| --- | --- |
| 内嵌官方测试钥可按 kid 验签通过 | `PackageSignatureTest::testEmbeddedTestKeyVerifiesInDevelopment` |
| 无 kid 失败 | `PackageSignatureTest::testSidecarWithoutKidIsRejected` |
| 未知 kid / 不在信任根或白名单失败 | `testUnknownKidIsRejected`、`testDeploymentKeyNeedsWhitelist`、`PackageExecutorTest::testInstallRejectsSignatureWithoutTrustedKey` |
| 吊销表命中该 kid 时，即使公钥仍内嵌也拒绝 | `PackageSignatureTest::testRevokedKidIsRejectedEvenWhenKeyRemains` |
| 轮换窗口：两把未吊销受信公钥均可验签 | `PackageSignatureTest::testRotationWindowAcceptsLiveKeysAndRejectsRevokedOne` |
| 吊销其中一把后只有未吊销的通过 | 同上 |
| 部署方公钥未经 CLI 白名单不得受信 | `PackageSignatureTest::testDeploymentKeyNeedsWhitelist` 先断言空信任集合失败，再加入白名单后通过 |
| CLI 白名单写入操作人、时间、kid、指纹审计 | `PackageTrustAdditionTest::testAddWritesWhitelistAndAuditFields` 断言 `actor_type/actor_id/actor_name/module/action/target_id/target_label` 与 changes 中 `kid/fingerprint/action/time` |
| 审计失败不激活 key | `PackageTrustAdditionTest::testAuditFailureDoesNotActivateKey` |
| `official-` 前缀不得进部署方白名单 | `PackageTrustAdditionTest::testOfficialPrefixIsRejected` |
| 编译版仍拒绝未签名包 | `PackageExecutorTest::testCompiledManifestRefusesUnsignedInstallEvenWhenEnvLooksOpen` |
| 编译版连有效签名安装也拒绝 | `PackageExecutorTest::testCompiledManifestRefusesSignedInstall` |
| `signature_verified` 不假 true | `testInstallSucceedsWithValidSignature`、`testInstallAllowsUnsignedOnlyWithFlag`、`testAllowUnsignedDoesNotRescueBadSignature` 等覆盖 true/false 边界 |
| 测试 key 不得充当正式信任根 | `PackageSignatureTest::testRepositoryTrustRootHasNoProductionKeyAndTestKeyIsMarked`；仓内 root `keys=0` |
| 仓库不得混入生产私钥或正式官方公钥 | root `keys=0`；HR1-c diff 未出现 PEM/private key 类标记；测试种子只在 `server/tests/Support/PackageSigningKit.php`，用于 development-only 测试签名 |

## 6. 本地验证命令、退出码与关键输出

| 命令 | 退出码 | 关键输出 |
| --- | ---: | --- |
| `cd server && vendor/bin/phpunit --testsuite unit --no-coverage` | 0 | `OK (765 tests, 7088 assertions)` |
| `cd server && vendor/bin/phpunit --no-coverage tests/Unit/Module/Package/PackageSignatureTest.php tests/Unit/Module/Package/PackageTrustFileTest.php tests/Unit/Module/Package/PackageTrustAdditionTest.php tests/Unit/Tools/PackageTrustBuildTest.php` | 0 | `OK (26 tests, 118 assertions)` |
| `cd server && vendor/bin/phpunit --no-coverage --filter 'CompiledManifestRefuses\|InstallSucceedsWithValidSignature\|InstallRejectsMissingSignatureByDefault\|InstallAllowsUnsignedOnlyWithFlag\|AllowUnsignedDoesNotRescueBadSignature' tests/Unit/Module/Package/PackageExecutorTest.php` | 0 | `OK (7 tests, 42 assertions)` |
| `cd server && vendor/bin/phpstan analyse --no-progress` | 0 | `[OK] No errors` |
| `bash tools/pre-merge.sh --fast` | 0 | `全部门禁通过`；其中 PHPUnit unit `OK (765 tests, 7088 assertions)`，前端 vitest `125 passed (125)` / `536 passed \| 2 skipped (538)`，PHPStan `[OK] No errors` |
| pre-merge 内 TypePHP diff 扫描与命名自查 | 0 | TypePHP diff 扫描 `FAIL=0 WARN=0 豁免=0`；命名自查无 FAIL/WARN，仅输出 INFO 注释占比 |
| `python3 tools/naming_check.py terms tools/naming-terms.tsv --allow naming-allow.txt <本任务变更文件>` | 0 | 无输出 |
| `git diff --check eab418359bbc5095713dfa899c5b2c18b961132d..HEAD` | 0 | 无输出 |
| `git diff --exit-code eab418359bbc5095713dfa899c5b2c18b961132d..HEAD -- server/composer.lock` | 0 | 无输出 |
| `git diff --name-only eab418359bbc5095713dfa899c5b2c18b961132d..HEAD -- web sandadmin-artd` | 0 | 无输出 |
| `git diff --name-only eab418359bbc5095713dfa899c5b2c18b961132d..HEAD -- server/database` | 0 | 无输出 |
| `php -r` 读取信任根配置 | 0 | `root_keys=0 revoked=0`；测试 key `official-test-hr1c-v1`，指纹 `1b0fb128e7e3367299c56e0b6f62daa0c78d6967c6c2a64862f837180dbbf147` |

说明：`tools/pre-merge.sh --fast` 是在最终提交内容对应工作树上跑完后才提交；提交后又重新跑了完整 unit 与 PHPStan，二者均 exit 0。完整 pre-merge 日志保留在 `premerge-final.log`。

额外整文件命名扫描（非仓库门禁的 diff 模式）exit 0，但有以下 WARN；逐条说明如下：

- `server/src/Module/Package/PackageExecutor.php:24 DATA_POLICIES`、`:68 $dataPolicy`、`:412 $dataRemoved`、`server/tests/Unit/Module/Package/PackageExecutorTest.php:275 testUninstallDeletePolicyReportsPendingDataRemoval`：这些标识在开工基线 `eab418359bbc5095713dfa899c5b2c18b961132d` 已存在，属于 #127 既有卸载数据策略契约；本轮未新增，改名会扩大内部 API/测试 churn，按“不借机大范围重构”未处理。
- `tools/build-release.sh:93 m`、`:93 n`：这是开工基线已有的一行 Node 版本检查内联变量，不是本轮新增；本轮只改信任根注入参数与注入步骤，未重写无关发布脚本逻辑。

## 7. GitHub checks 当前真实状态

截至 RESULT 写入时，**不能写成“全部通过”**：

| workflow / check | event | 结果 | 说明 |
| --- | --- | --- | --- |
| `merge-gates` / 快档 `pre-merge --fast` | push | SUCCESS | run `46168913841`，2m42s |
| `merge-gates` / 快档 `pre-merge --fast` | pull_request | SUCCESS | run `46168953743`，3m51s |
| `merge-gates` / phpunit | push + pull_request | SUCCESS | 两个事件均通过 |
| `merge-gates` / phpstan | push + pull_request | SUCCESS | 两个事件均通过 |
| `merge-gates` / security-regression | push + pull_request | SUCCESS | 两个事件均通过 |
| `dependency-audit` | pull_request | SUCCESS | run `46168953764` |
| `dependency-audit` | push | FAILURE | run `46168913836`，`composer audit --locked` 在分支自身旧 lock 上发现 `symfony/http-kernel` / `twig/twig` 10 条 advisories |

`dependency-audit` 失败解释：#125（`fix/dep-audit-http-kernel-twig-1128`）已在 main 合并，main 当前 lock 中 `symfony/http-kernel v7.4.25`、`twig/twig v3.31.1`；pull_request 事件按与 main 的合并结果审计因此通过。任务明确禁止把 #125 合进本分支或 cherry-pick，所以分支自身 push 事件仍审计旧 lock 并失败。本 PR 未改 `server/composer.lock`。

PR `mergeStateStatus` 查询值曾为 `UNSTABLE`，原因即上述 push 事件 dependency-audit 失败；这不是合并动作，PR 仍 OPEN 且未合并。

## 8. 范围与禁区核对

- 前端 tracked 文件：未改（`web/`、`sandadmin-artd/` diff 为空）。
- `server/composer.lock`：未改。
- `server/database/`：未改。
- 数据库：未建库、未启库。
- integration tests：未运行。
- 慢档 PostgreSQL 测试：未修、未跑。
- 豁免/检查白名单/baseline：未新增条目；`naming-allow.txt` 行数在 pre-merge 中保持 6 -> 6，PHPStan baseline 0 -> 0，strict-types baseline 29 -> 29。
  - 注意：`tools/dev-only-paths.txt` 增加了 `server/config/package-trust-test-keys.json` 与 `tools/package-trust-root-check.php` 的发布剔除项；这是开发专用文件不进入生产包的实现组成部分，不是依赖审计/检查豁免、白名单或 baseline。
- #125：未合并、未 cherry-pick；`1d6d424b19b1dcc0be0662bfe8575869bd73d7c4` 不是 HEAD ancestor。
- #126：未合并、未 cherry-pick；`e32beec69c82d1da4e40be06b6ab99b8403f5f7b` 不是 HEAD ancestor。
- #128：未合并、未 cherry-pick；`5900de1e0792cc5e263ce8f6a45812735a2e47c9` 不是 HEAD ancestor；未改 SafeFs，未重做隔离目录。
- #127：未合并；仅以其分支为基线续做。
- 未合并本 PR，未执行 `gh pr merge`。
- 未发布、未出生产包、未运行 `tools/build-release.sh`。
- 未改 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`、12h/12i/fe-i18next 等其他作业目录工作树。
- 未读取秘密；未提交私钥、`.env` 或正式官方公钥。
- 未启动本地服务；未使用端口。

## 9. 卡点与剩余缺口

1. **内核制品签名保护未闭合**：目标仍是“信任根公钥随内核制品一起受签名保护”；当前发布链尚无制品签名与验签链。本 PR 只实现信任根内嵌/受控注入机制与 schema 校验，不声称制品签名完成。
2. **正式官方 key 的受控签发/保管流程需在真实发布链执行**：公开仓库按约束不含正式官方公钥，因此本地只能验证注入机制、schema 与 development-only 测试 key。
3. **push 事件 dependency-audit 失败**：原因是本分支按任务禁止合入已修复依赖的 #125，分支自身 lock 仍旧；pull_request 合并视角 dependency-audit 已通过。
4. **真实安装闭环未做**：按任务约束未建库、未启库、未跑 integration tests。
5. **拒绝降级、反向依赖缺失未做**：按任务明确留给后续。
6. **文件 rename 与数据库审计插入无法真正跨系统原子**：若审计成功而 rename 失败，命令按失败返回、公钥不激活，但可能留下一条审计记录；文档已写明需运维按审计复核。

## 10. 最终状态

- PR #131 OPEN 且未合并：https://github.com/supdger/sandadmin/pull/131
- 本地工作树在验证后保持干净。
- 分支 head 与远端一致：`5a794a81fecb9e8ebaa247430bf230b1c9919e38`。
- 本地要求项 unit、phpstan、`tools/pre-merge.sh --fast`、naming 已跑通；GitHub checks 已按真实状态记录，未写成全部通过。
