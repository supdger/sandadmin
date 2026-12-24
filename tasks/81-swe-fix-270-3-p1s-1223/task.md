# 本地免费 SWE 任务：定点修复 PR #270 的 3 处 Sol P1

- 仓库：`supdger/sandadmin`（在临时目录克隆，切到分支 `feat/1x-perf-and-chaos-suite-1221`，绝不碰 `/Users/code`；完结后清理临时克隆目录）
- 关联 PR：https://github.com/supdger/sandadmin/pull/270
- 规则：在原分支追加 `git commit -s` DCO 提交并推送，禁止新建 PR，禁止 force-push，禁止改动无关文件。

## 必须修复的 3 处精准 P1

1. **隔离与容器 ID 绑定 + 直连禁用代理**：
   - 定位：`chaos-orchestrator.php:158–175,281–301,363–367,440–477`、`IsolationGuard.php:133–149,325–345`、`HttpClient.php:23–36`。
   - 修复：所有实际使用的数据库连接在首次请求前必须经过隔离核验；容器故障与恢复动作全程绑定核验后的唯一容器 ID（不再按名称操作）；`HttpClient` 显式禁用继承的代理环境变量（如 `CURLOPT_PROXY => ''`），确保 HTTP 直连目标监听者。

2. **子进程回收防 PID 复用误伤与 reload PID 绑定**：
   - 定位：`LoadRunner.php:79–121,172–190`、`bench-orchestrator.php:375–428`、`WhitelistCommand.php:46–53`。
   - 修复：子进程收割后立即从回收集合移除；发信号前先核对进程身份/启动时间防 PID 复用误伤；收紧外层 fork 登记窗口；reload 使用的 PID 文件必须与核验过的 Master 绑定。

3. **恢复证据与 Redis 故障期原始样本复算**：
   - 定位：`ReportGenerator.php:444–507,527–534`、`chaos-orchestrator.php:457–469,528–537`。
   - 修复：真实演练严禁恢复标记字段缺失，Redis 必须由报告生成器复算故障期原始样本而非只信任汇总布尔值；证据缺失、恢复标记未清或样本与汇总冲突时门禁必须失败。

## 验收与交付

1. 跑通相关 PHPUnit、PHPStan 与 `git diff --check`。
2. 使用 `git commit -s` 追加提交并推送到 `feat/1x-perf-and-chaos-suite-1221`。
3. 清理临时目录，在 `RESULT.md` 中汇报提交 SHA 与实测结果。
