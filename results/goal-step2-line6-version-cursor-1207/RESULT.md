# 线路 6 结果：部门版本、消息分页与整批契约

## 大白话结论

PR 已就绪但未合并：https://github.com/supdger/sandadmin/pull/188 （分支 `feat/step2-line6-version-cursor-1207`，HEAD `4359b57c`）。本线路完成了三件事：部门编辑/删除/负责人清理全部换成真实 `version` 乐观锁（冲突 409、严格模式缺失 422、双库 `0015` 迁移含 down）；消息中心上了 HMAC 签名游标分页（15 分钟过期、跨用户/筛选/页大小复用一律 422、无总数 SQL），前端统一翻页组件并在部门/消息页面落地；整批 `.env.example`、OpenAPI、契约产物与数据访问盘点文档收口。GitHub Actions 16/16 全绿（phpunit、phpstan、security-regression、dependency-audit、PG15/PG17/MySQL 8.4 集成、pre-merge fast 各两批），本地 unit 1333/1333、Playwright 真实界面 8/8 通过。本目录 reviewer 经三轮审查（前两轮 REJECT 返工）最终给出 **PASS**。

## 验证证据

- `php tools/contract-build`：PASS（20 产物，104 operation）
- `cd server && vendor/bin/phpunit --testsuite unit`：OK（1333 tests，9521 assertions）
- `vendor/bin/phpstan analyse`：无错误；`pnpm typecheck`/`pnpm lint`：PASS
- 授权双库集成（CI）：并发版本谓词、负责人清理推进版本、严格模式 422、同秒同 id 跨源游标、`>2^53` ID、EXPLAIN 索引路径、无 COUNT/OFFSET
- Playwright `web/e2e/cursor-pagination.spec.ts` 8/8：390/768 翻页；1280×800/1366×768/1440×900 矩阵覆盖空页、错误（真实 422+`fields.cursor`、重试不带旧游标且逐字回到第一页）、翻页、部门编辑冲突（另一写者真实推进版本触发、草稿保留）
- `tools/pre-merge.sh --fast` 本地与 CI 均 PASS

## reviewer 结论

第三轮 PASS（HEAD `4359b57c` 与远端一致）。第一轮 REJECT 5 项（schema 清单证据、版本盘点失实、真实界面矩阵缺失、严格模式/503 测试缺失、越界文件）与第二轮 REJECT 2 项（盘点逐操作事实、游标回第一页断言空心化）均已返工并经复审逐条核验属实。

## 待整批 Sol 复核的关键点

1. **schema-contract 重采**：两库 `schema-contract.json` 的 `0015` 快照内容与迁移一致，但属派生快照（evidence 已如实标注）；权威导出器与 `0008–0014` 链在前置未合入线路，前置合并后须在授权参考库用权威生成器重采并核对 `0015.down → 0014` 终态。
2. **三处接缝文件待追认**：`DeptDeleteCheck.php`（删除预检返回版本的唯一载体）、`DeptStaleVersionException.php`（删除路径同层异常体系）、`web/src/lib/adminClient.ts`（`If-Match` 唯一可发送入口）——均为契约功能条款倒逼的最小接缝，已在 PR 说明披露。
3. **盘点文档可补全操作粒度**：字典删除、菜单 reset 等同档操作行可在整批时补入（非阻断）。
4. **MySQL 公告索引激活**：利用 CHECK 约束保证的 `pinned IN (0,1)` 恒真条件 + `FORCE INDEX` 复用既有发布索引（游标排序不含置顶，该索引前导列为 pinned），EXPLAIN 实测命中。
5. **兼容窗开关**：`DB_REQUIRE_DEPT_VERSION=false` 期间仍接受旧 `base_version`，旧写入端排干后切 `true` 再激活新 UI；`DB_CURSOR_HMAC_KEY` 为 32 字节 base64、仅环境注入、不热改。

未合并 PR，未触碰生产库与禁触路径，全程仅用免费 `swe-2-1-high` 与本目录 reviewer。

=== RUN COMPLETE ===
