# PR #261 八个 P1 阻断定点修复结果

## 提交与推送

- 仓库：`supdger/sandadmin`
- 分支：`feat/1x-n12-production-stability-runtime-closeout-1221`
- 追加提交：`3aeea1b0f8673b5ab6e21b5cd91bc787b7fd100f`
- 提交主题：`fix(runtime): close stability review blockers`
- DCO：包含 `Signed-off-by: supdger <supdger@163.com>`
- 推送结果：远端分支已从此前 `9832f323321bf302447e5baa3b2c29a4cd2838a9` 快进到 `3aeea1b0f8673b5ab6e21b5cd91bc787b7fd100f`
- 未新建 PR，未 force-push，未推送 `main/master`

## 本轮修复范围

1. `tools/build-release.sh` 在 Composer 安装前后同步保护 `server/webman` 与 `server/start.php`；`bin/migrate.php` 按外置安装布局加载 `.env` 并加载 `gssencmode.php`。
2. `SetupLockLossTest` 不再吞掉失败断言，强制失锁后的写入失败为连接类失败。
3. 进程连接引入语句租约与 DBAL Result 包装，回滚/收尾失败时整代作废外部存活 Statement/Result，再释放物理会话与预算槽位。
4. 会话校验、用户状态与权限码读取绑定主库强一致连接；心跳 0 行时向主库复核，已吊销会话立即拒绝。
5. 路由连接方言解析经主库账本/主库物理会话完成，不为方言解析先触发不可达副本。
6. 连接预算不可读、预算产物不可用或超预算归为确定性 `ConnectionBudgetException`，走停止 Master 的拒启路径；暂态数据库不可达仍保持未就绪语义。
7. Windows 生成脚本嵌入 server 根 `vendor/autoload.php` 绝对路径，并用数组命令传参，覆盖含空格路径。
8. `sand:install --reconfigure` 仅在显式重配置、同库四分项一致、目标可连、取得初始化锁且目标已安装时原子重写 env；保留密钥、部署项、install.lock 与 setup token。

## 实测结果

### 本地

- PHPUnit unit：`OK`，2004 tests / 11639 assertions；仅 5 个分支既有 PHPUnit doc-comment metadata deprecation。
- PHPUnit contract：exit 0，315 tests / 756 assertions，129 个既有 incomplete。
- 新增/修改测试单跑：30 tests / 103 assertions，全部通过。
- `git diff --check`：通过；新增未跟踪文件尾随空白补扫为 0。
- 命名自查（补齐 git 历史后按 `origin/main...HEAD`）：exit 0；3 条注释过长 WARN 均在分支既有文件 `ConnectionBudget.php` / `WorkerSnapshot.php`，非本轮新增。
- deptrac：0 violations。
- strict-types、TypePHP、dev-only refs、test-integrity、危险函数/输入禁令/出站 HTTP 扫描：通过。
- `tools/pre-merge.sh --fast`：除本机 PHPStan 步骤外全部通过；本机 PHP 8.4.18 下 PHPStan 对 3 个本轮未触碰测试文件中的匿名类 docblock 产生环境性误报。独立验收用对照实验证明同一候选内容在干净路径为 0 errors，且 CI 的 PHPStan 与完整 pre-merge 已通过。

### GitHub CI（run `51508435234`）

全部通过：

- `phpstan`：pass，27s
- `phpunit`：pass，28s
- `快档：pre-merge --fast（本地同一套门禁）`：pass，2m51s
- `security-regression`：pass，20s
- `test-integrity`：pass，14s
- `dependency-audit`：pass，1m4s
- `postgres-integration-pg15`：pass；integration `OK (383 tests, 3497 assertions)`
- `postgres-integration-pg17`：pass，2m52s
- `mysql-integration-mysql8.4`：pass；integration `OK (379 tests, 4415 assertions)`

CI 双库 integration 使用了预分配隔离测试库；本地未擅自启动 MySQL/PostgreSQL 容器或建库。

## 独立验收

独立验收子代理在未参与实现的上下文中判定 8/8 PASS，无候选引入的阻断问题。其附注仅记录既有边界或后续可选优化：裸 PDO 直持路径不经语句租约、验证码首个 SELECT 仍有既有熔断/回主重放路径、`localhost` 与 `127.0.0.1` 别名在同库判定中会保守拒绝。

## 未覆盖/后续事项

- Windows 实机行为未验证；本轮为静态断言、模板插值仿真与生成脚本 `php -l` 验证。
- 未构建完整真实 release 包做安装器端到端冒烟；本轮验证的是构建脚本顺序与迁移入口 env 加载证据测试。
- 未做真实生产部署和普通使用者视角全站验收；本任务范围是 PR 定点修复，且未获得部署授权。
- 推送后 GitHub 显示 PR 与最新 `main` 存在合并冲突，冲突文件为 `server/plugin/sandadmin/bin/migrate.php` 与 `server/plugin/sandadmin/src/Http/BizKernel.php`；因此新的 Devin Review check 标注为 `Skipped: resolve merge conflicts to get a review`。本任务按“定点修复、禁止改动无关文件”的边界未擅自把最新 `main` 合入 feature 分支。
