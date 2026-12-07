PR 已开出并保持 ready 未合并：https://github.com/supdger/sandadmin/pull/170 。本 PR 实现了雪花 fixed/lease 配置、窗口许可、租约命令、fake witness、worker 装配、受控 CLI 与 ready 低敏检查，并修复了 waiting_clock 续租误熔断、token 可被 var_export 泄露、测试时钟锚点错误和安全回归启动问题。证据：PHPUnit 1369 tests/9074 assertions 通过，PHPStan 单独运行为 0 errors；CI 的 phpunit、phpstan、PG15/PG17、MySQL 8.4、dependency-audit、security-regression 均已通过，pre-merge 在最后一次仅调整豁免行号后仍需以最新运行结果为准；本地完整快档最后一次已跑到 PHPUnit 全绿，但 PHPStan 曾因本机内存配置中断，已按任务许可改用临时 PHPRC 重跑。独立 reviewer 对最终关键修复项给出 PASS；另两名较早 reviewer 对 moving snapshot 给出 REJECT，其中已修复 token 导出与 waiting_clock 问题，剩余 witness 协议/恢复/启动预算/真实双库故障证据分歧未完全消解，不能把本轮说成无保留全量通过。

待申请收费模型：租约并发抢占、witness reserve/seal 结果 DTO 与控制面身份、切主/回档恢复协议、12 秒启动预算的跨数据库证明、真实 PG/MySQL 双库故障演练和同节点相邻窗口跨进程防重，需要 Sol 后续独立复核或修订契约后再验收；这些已超过本切片用 fake witness 能证明的范围。

=== RUN COMPLETE ===
