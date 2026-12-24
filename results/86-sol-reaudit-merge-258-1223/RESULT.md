# 根部 PR #258 Sol 终审与合入主干结果（第 86 批）

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

复审了 PR #258 的 `59e270818d05` 与已含 #268 的 `origin/main` `a090a0651b4f`。三方检查确认有冲突，且仍有 P1 阻断。

1. **三方合入失败。** `admin-web/src/api/v1/contract.generated.ts:4` 和 `server/plugin/sandadmin/config/route.generated.php:8` 的源哈希发生内容冲突。#268 删除了 `server/plugin/sandadmin/tests/Contract/Generated/AiContractTest.php`，#258 修改了该文件第 8 行。最低验收：保留 #268 的 AI 清退结果，按合并后的契约重新生成产物，三方合入和 `contract-build --check` 均通过。
2. **第 74 批 P1 未通过｜正式发行与带插件升级。** `tools/build-release.sh:167` 固定生成零插件 `host_baseline`。`deploy/release-artifact.sh:90,224,239` 未迁入已装插件，也未调用实例装配重编便启动新版。`server/plugin/sandadmin/src/Contract/Build/AssemblyManifest.php:582` 会拒绝非空安装账本。现有用例 `tests/release-assembly-e2e.sh:115` 手工放入夹具、传入插件名单，只检查指针和装配模式。最低验收：从正式升级入口读取真实非空账本，保留插件载荷，完成签名、验签和激活，启动与重启均就绪。
3. **第 74 批 P1 通过｜`.publish` 归档权限。** `tools/build-release.sh:170,194` 在归档前删除并拒收残留目录。`tests/release-assembly-e2e.sh:67,72` 对解包结果设有断言，重新发布时租约目录统一为 `0755`。
4. **第 74 批 P1 通过｜离线外部签名。** `tools/contract-build:124,240,275` 支持仅传 `--signing-command` 和 KID，构建进程只向外部签名器交付规范化载荷。`server/plugin/sandadmin/src/Contract/Build/AssemblyBuilder.php:243,261` 在发布前按受信公钥验签。
5. **新 P1｜签名或激活失败会破坏旧代次的可重启性。** `tools/upgrade-assembly.sh:90,107` 先覆盖现役生成物，再签名并比较前置代次。失败后旧指针仍指向原代次，但 `server/plugin/sandadmin/src/Contract/Build/AssemblyManifest.php:629` 会因文件摘要变化拒绝启动。最低验收：签名失败及并发激活冲突后，旧指针和受验文件逐字节保持原样，旧代次能重启。
6. **新 P1｜正式 Docker 镜像缺少签名装配。** `deploy/docker/Dockerfile.server:36,49,77` 标记 `compiled` 后直接启动，镜像没有生成或携带签名装配。`server/plugin/sandadmin/src/Bootstrap/ContractIntegrityGuard.php:64` 会拒绝启动。最低验收：官方 Compose 镜像携带可验签的装配，首装、带插件升级和重启均就绪。
7. **新 P1｜构建与启动使用不同的插件集合。** `server/plugin/sandadmin/src/Contract/GeneratedIntegrity.php:46` 在启动时扫描磁盘上全部插件契约，构建则按安装账本筛选。旧网页卸载会保留插件文件，见 `server/plugin/sandadmin/src/Module/Package/PackageOps.php:541`，这类残留会导致已签装配拒启。最低验收：用同一受管集合完成构建和启动校验，保留已卸载插件的契约目录时仍能启动和重启。

本轮未修改仓库。`git diff --check`、4 个 Shell 脚本和 77 个 PHP 文件的语法检查通过。发行端到端和数据库升级未在本轮重跑。

主 Agent 为 `gpt-6.2-sol / high / openai`。两个子任务均请求继承父配置。`signing_runtime_review` 的实际记录为 `gpt-6.2-sol / high / openai`，`release_upgrade_review` 的实际配置未能独立核实。
=== RUN COMPLETE ===
