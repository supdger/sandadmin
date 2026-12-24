# 合入 #259 + Sol 终审合入 #261 结果（第 97 批）

- Sol(#261) 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：#259(checks_not_green)

---

MERGE_ORDER: NONE

- **合并基线缺少 #259。** `pr-261`（`53e1236`）与本地 `origin/main`（`ed2511a`）的只读三方比对无冲突。已核对 #268/#279 的主干变更，以及 #261 的外置 `.env` 和鉴权读主库路径。#259 的快档检查失败，未进入该主干，当前候选也缺少它的迁移后装配回调和插件注册变更。
- **P1，回滚失败后仍可能残留物理会话。** PG/MySQL 回归覆盖了持有语句和结果时释放旧会话与锁，但 `LeasedPdoStatement.php:132–134` 直接返回原生迭代器。本机 PHP 8.4.18 的实现确认，该迭代器会继续持有底层语句和 PDO。调用方保留迭代器时，连接预算已经归还，旧会话和事务锁仍可能存活。双库用例未覆盖此路径。

本轮未修改 `./repo`、未执行合并或重跑测试。10/10 沿用你提供的结果，未能在线复核。

模型记录（provider 均为 `openai`）。主 Agent 为 `gpt-6.2-sol / high`。子 Agent `solhigh__integration` 和 `solhigh__database` 的请求与实测均为 `gpt-6.1-sol / high`。
=== RUN COMPLETE ===
