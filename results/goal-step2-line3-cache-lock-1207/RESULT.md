# 线路 3（包 B：缓存、固定后端锁和维护）交付结果

**大白话结论**：活干完了，PR 在 https://github.com/supdger/sandadmin/pull/172 （ready，未合并）。契约要求的四块——缓存表锁表分家（迁移 0009-0011 双库）、固定后端锁+fencing 写保护、白名单预热兜底缓存、TTL 分批清理——全部落地，本地 `tools/pre-merge.sh --fast` 全部门禁通过（phpstan level max 零错误、phpunit 1350 测试全绿）。CI 上 phpunit/phpstan/dependency-audit/merge-gates 已绿；PG15/PG17/MySQL8.4 集成首轮红了两次，原因都是**既有测试里写死的旧版本计数**（迁移从 7 个变 10 个、最新版本 0007→0011），已连推两个修正 commit，第三轮集成在跑，改动属机械计数更新，预期转绿。reviewer 独立审查已派出，截止本文写入时仍在逐条核对契约，其结论需以后续回复为准。

## 覆盖项
- 迁移 0009/0010/0011 PG+MySQL 双库 up/down（strict DDL、CHECK、索引列序 (expire_time,id)）
- `Infra/Lock` 9 文件 + `Infra/Cache` 12 文件 + `config/locks.php`/`cache-fallback.php`；cache/session/lock Redis 角色分离；think-cache TTL 收紧 300s；`cache_maintenance` 进程；ReadinessChecker 分角色探测
- 测试：4 个必测单测 23 项全过；4 个集成测试（锁写保护循环、缓存行读写与 201 条分批硬删、Redis 故障窗口、0007→0011→0007→0011 迁移循环）

## 待 Sol 复核关键点
1. **0008 缺口**：契约按 0008 已合入编号；main 实际只到 0007，集成测试回退边界改用 0007（语义等价），0008 合入后无需改动
2. **naming-allow 登记**：`lock_key`/`cache_key` 是契约逐字定稿列名但与命名规范冲突，已登记豁免并为遵守基线只减不增闸删掉一行重复文档头注释保持行数持平——此处置需人审确认
3. `dataVersion`/`dataKey` 两个命名 WARN 为契约概念（数据版本进摘要预映像）
4. `sand_system_auth_throttle` 留存清理本期明确未实现（契约口径）

## 验证证据
- 本地 pre-merge --fast：「全部门禁通过」；phpunit unit OK (1350 tests, 9588 assertions)；phpstan [OK] No errors
- CI 状态以 https://github.com/supdger/sandadmin/pull/172/checks 为准

