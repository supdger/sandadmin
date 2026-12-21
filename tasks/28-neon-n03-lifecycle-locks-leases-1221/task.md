# 施工包 N03　生命周期锁、租约与并发协议（Neon 核心开发）

> 已获老板批准（INBOX-27：批准 Neon 执行 N01/N02/N03/N04/N06）。
> 严禁调用任何子代理；严禁擅自启 Docker/独立 MySQL/PG 容器做开发（仅自动化测试可用）；交付前必须跑通门禁并清理临时产物。

## 权威设计依据
请先完整阅读 `../design_contract.md`（Astra 6.3 独立深审定案）及仓内 `N00` 已冻结契约（`contract/openapi.yaml`、`contract/api-conventions.md`、`server/plugin/sandadmin/contract/kernel-api-surface.json`）。

## 本包范围与交付
独占范围：
- `server/plugin/sandadmin/src/Infra/Lock/`
- `server/plugin/sandadmin/config/locks.php`
- 新增生命周期执行权协调类及配套并发/故障测试

交付要求（严格对照 `../design_contract.md` 的 N03 与 P0-03）：
1. 不修改 N02 拥有的 `MigrationLock.php`，通过冻结接口协作。
2. 实现全局执行租约、可靠续租、fencing 校验、执行者接管、执行器失联判断与发布锁/L0-L4 锁顺序检查。
3. 明确禁止的行为与边界检查（不把租约当 MySQL DDL 事务替代品），覆盖 32 并发单飞、CLI 与网页竞争、租约失效、旧执行器恢复运行等测试。
4. 严禁修改 N01/N02/N04/N06 独占目录。

## 验收与提交流程
1. 跑通 `bash tools/pre-merge.sh --fast`（含 PHPUnit、PHPStan、deptrac 等）及本包新增全部测试，确保全部 PASS。
2. 清理所有临时缓存和产物，提交到分支 `feat/1x-n03-lifecycle-locks-leases-1221`（带 DCO `Signed-off-by`）并推送到 `origin`。
3. 使用 `gh pr create --base main --head feat/1x-n03-lifecycle-locks-leases-1221 --title "feat(lock): 落地 N03 生命周期锁、租约与并发协议"` 创建 PR（如果 `origin/main` 尚未包含 N00，请先基于含 N00 的基线创建 PR）。
4. 输出 PR 链接、改动文件列表、核心契约核对项与门禁实跑结果。
