# 本机自动巡检审合最新快照

- 更新时间：2026-12-30 11:45:22 EST
- 本轮合入主干：无
- 本轮退回/未合：#258(Sol_reject)

## Sol 批次 (258)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR #258（`83202c7469ab`）终审未通过，有两项 P1。** `origin/main`（`b4b291198f16`）是该提交的祖先，GitHub 也确认可无冲突合并。阻断来自以下两条生产部署路径。 [PR #258](https://github.com/supdger/sandadmin/pull/258)

1. **P1 — MySQL 和 PostgreSQL 的生产 Docker 镜像均无法启动。** `deploy/docker/Dockerfile.server:36,49–58` 将镜像标为 `compiled`，却未生成或复制装配。两套 Compose 也只挂载 `runtime`。`ContractIntegrityGuard.php:58–74` 因缺少默认的 `assembly/current.json` 拒绝启动。**最低验收**要求两套 Compose 均能用签名有效、只读且已激活的装配完成首装和存量升级，`/health/ready` 返回 200，并保留缺失或篡改装配时的拒启行为。 [Dockerfile](https://github.com/supdger/sandadmin/blob/83202c7469ab/deploy/docker/Dockerfile.server#L36) · [启动守卫](https://github.com/supdger/sandadmin/blob/83202c7469ab/server/plugin/sandadmin/src/Bootstrap/ContractIntegrityGuard.php#L58)
2. **P1 — 已装插件的裸机实例使用默认发行包升级，会在停服并切换 `current` 后失败。** `tools/build-release.sh:285–321` 默认生成空插件的 `host_baseline`。`deploy/release-artifact.sh:210–252` 在停服前未按插件账本核对候选装配，切换后直接迁移、权限对账和启动。`AssemblyManifest.php:587–597` 明确拒绝已装插件的实例使用该基线。**最低验收**要求现有升级入口在停服前核对插件账本、插件文件和候选签名装配，并在 MySQL 和 PostgreSQL 上验证已有插件的实例升级后就绪、不兼容包在停服及迁移前被拒绝。 [出包脚本](https://github.com/supdger/sandadmin/blob/83202c7469ab/tools/build-release.sh#L285) · [升级入口](https://github.com/supdger/sandadmin/blob/83202c7469ab/deploy/release-artifact.sh#L210) · [插件集合校验](https://github.com/supdger/sandadmin/blob/83202c7469ab/server/plugin/sandadmin/src/Contract/Build/AssemblyManifest.php#L587)

已核对实际 Git diff 和源码。签名、权限、发布并发及双库迁移账本路径未发现其他 P0/P1。该提交的 MySQL 8.4、PostgreSQL 15/17 集成检查及发行 tar 包启动检查均已通过。两项阻断均由源码调用链确认，本轮未启动服务、修改仓库、合并或部署。 [合并门禁](https://github.com/supdger/sandadmin/actions/runs/52791948851) · [发行包检查](https://github.com/supdger/sandadmin/actions/runs/52791948895)

主 Agent 为 `gpt-6.2-sol / high / openai`。子任务 `sol_high__pr258_migration`、`sol_high__pr258_runtime`、`sol_high__pr258_release` 均请求 `gpt-6.1-sol / high`，实际记录均为 `gpt-6.1-sol / high / openai`。

=== RUN COMPLETE ===
