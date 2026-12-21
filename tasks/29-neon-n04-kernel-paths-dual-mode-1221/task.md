# 施工包 N04　KernelPaths 与 Webman 双模装配入口（Neon 核心开发）

> 已获老板批准（INBOX-27：批准 Neon 执行 N01/N02/N03/N04/N06）。
> 严禁调用任何子代理；严禁擅自启 Docker/独立 MySQL/PG 容器做开发（仅自动化测试可用）；交付前必须跑通门禁并清理临时产物。

## 权威设计依据
请先完整阅读 `../design_contract.md`（Astra 6.3 独立深审定案）及仓内 `N00` 已冻结契约（`contract/openapi.yaml`、`contract/api-conventions.md`、`server/plugin/sandadmin/contract/kernel-api-surface.json`）。

## 本包范围与交付
独占范围：
- `server/plugin/sandadmin/src/Infra/KernelPaths.php`
- `server/plugin/sandadmin/src/Infra/BuildKind.php`
- 新增 `KernelLocationGuard`
- `server/support/bootstrap.php`、`server/config/process.php`（必要最小接线，不动 `composer.json` 把未发包内核塞进 `vendor/`）
- 配套单元测试

交付要求（严格对照 `../design_contract.md` 的 N04 与 P0-16/D04）：
1. 实现全仓唯一内核路径解析器 `KernelPaths` 与 `BuildKind`，消除硬编码路径。
2. 实现主进程启动守卫 `KernelLocationGuard`：禁止 `server/plugin/sandadmin/src/` 与 `vendor/` 双份内核并存，缺失或重复直接 fail-closed 报错。
3. 严格遵守 Webman 目录铁律与 D04：未发布代码绝不进入 `vendor/`，支持只读部署路径与配置/运行资源边界分离，预留正式发包模式适配接口。
4. 严禁修改 N01/N02/N03/N06 独占目录。

## 验收与提交流程
1. 跑通 `bash tools/pre-merge.sh --fast`（含 PHPUnit、PHPStan、deptrac 等）及本包新增全部测试，确保全部 PASS。
2. 清理所有临时缓存和产物，提交到分支 `feat/1x-n04-kernel-paths-dual-mode-1221`（带 DCO `Signed-off-by`）并推送到 `origin`。
3. 使用 `gh pr create --base main --head feat/1x-n04-kernel-paths-dual-mode-1221 --title "feat(kernel): 落地 N04 KernelPaths 与 Webman 双模装配入口"` 创建 PR（如果 `origin/main` 尚未包含 N00，请先基于含 N00 的基线创建 PR）。
4. 输出 PR 链接、改动文件列表、核心契约核对项与门禁实跑结果。
