# RESULT — TASK-20261201-01 check-dev-refs 修补

## 结论

**通过**。快档不再因 `.specs/TASK-20261201-01/01_spec.md` 点名 `src/mocks/` 而失败；本地与仓库同一套 `tools/pre-merge.sh --fast` 已完整通过。

## 改动文件

仓库：`supdger/sandadmin`  
分支：`feat/goal-pilot-batch1-leftovers-1201`  
提交：`399c1164d278b732775c18e0c8f6e43470da6605`（`fix(ci): 将施工单目录登记为发布剔除`）  
远端确认：`git ls-remote origin refs/heads/feat/goal-pilot-batch1-leftovers-1201` 已指向同一提交。

只改了 1 个文件：

- `tools/dev-only-paths.txt`：新增 `rm .specs`，并注明施工单流水线契约与执行/审校证据是过程文档、发布包不携带。

未改动：

- 未改 5 个业务前端文件；
- 未改 `.specs/TASK-20261201-01/01_spec.md`；
- 未改 `02_acceptance.yaml` 的门禁断言；
- 未填写 `03_audit_report.md`；
- 未合并、未关闭 PR、未发布、未出生产包、未做审校。

## 验证结果

1. 单点门禁：
   - 命令：`php tools/check-dev-refs.php`
   - 结果：exit 0
   - 输出：`PASS 未发现未登记的 dev-only 引用（1788 个文件）`

2. 清单行为测试：
   - 命令：`cd server && vendor/bin/phpunit --testsuite unit --filter DevReleaseGateTest`
   - 结果：exit 0，`OK (15 tests, 50 assertions)`

3. 发布剔除口径抽查：
   - 方法：`git archive` 导出临时树后运行 `php tools/strip-dev.php <导出根目录>`
   - 结果：exit 0，`PASS 清单已应用（208 项）`，临时导出树中的 `.specs/` 已移除。

4. 完整快档：
   - 命令：`tools/pre-merge.sh --fast`
   - 结果：exit 0，结尾输出 `全部门禁通过`
   - 关键输出：
     - `PASS 未发现未登记的 dev-only 引用（1788 个文件）`
     - 前端：`Test Files 130 passed (130)`，`Tests 608 passed | 2 skipped (610)`
     - PHPUnit：`OK (1187 tests, 8535 assertions)`

说明：第一次本地快档曾因本机 `server/vendor` 依赖不完整而卡在 phpstan/deptrac；执行 `cd server && composer install` 补齐本地依赖后复跑，最终快档通过。composer 顺带覆盖的 `server/webman` 已恢复，未进入提交。

`dependency-audit` 按任务要求未处理，允许继续保持原基线失败。

## PR

https://github.com/supdger/sandadmin/pull/147
