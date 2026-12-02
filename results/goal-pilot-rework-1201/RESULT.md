# RESULT — TASK-20261201-01 第一次审校打回返工

## 最终状态

**按指令停在检查失败证据**。

按返工指令，`tools/dev-only-paths.txt` 已完整还原到基线 `21eadd4a7e75f807e020e4820e71e79bd89c74f6`；还原后 `php tools/check-dev-refs.php` 失败。返工指令明确规定这种情况为停止点：不得再改 `tools/**`、不得改施工单范围、不得改五项页面实现，只需保留失败命令、退出码和输出后停止。因此本轮没有继续重跑或回填 `GATE-01` 至 `GATE-05`，也没有自行审校。

完成时间：2026-12-01 21:23 PST。

## 分支、提交与推送

- 仓库：`supdger/sandadmin`
- 分支：`feat/goal-pilot-batch1-leftovers-1201`
- 开工头：`5c9c861f4ebf5e110c3df6be4a107b44aa1054f2`
- 返工提交：`a6fc6043806592d74a7f8e5161db2e39b9d244dd`（`revert(ci): 还原发布剔除清单越界改动`）
- 本地头：`a6fc6043806592d74a7f8e5161db2e39b9d244dd`
- 远端头：`a6fc6043806592d74a7f8e5161db2e39b9d244dd`（`git ls-remote origin refs/heads/feat/goal-pilot-batch1-leftovers-1201` 核对一致）
- PR：https://github.com/supdger/sandadmin/pull/147
- PR 目标分支：`feat/fe-batch1a-1129`
- PR 当前标题：`fix(web): 补齐部门与字典页遗留体验`

已推送；未合并、未关闭 PR、未发布、未出生产包。

## 实际改动

本次返工只改了 1 个文件并提交：

- `tools/dev-only-paths.txt`：从 `git show 21eadd4a7e75f807e020e4820e71e79bd89c74f6:tools/dev-only-paths.txt` 完整还原，移除此前越界加入的 `.specs` 发布剔除登记。

未改动：

- 未改 `web/src/pages/org/depts/DeptsPage.tsx` 的底栏实现；
- 未改三项页面实现和测试；
- 未改 `.specs/TASK-20261201-01/01_spec.md`；
- 未改 `.specs/TASK-20261201-01/02_acceptance.yaml`；
- 未改 `.specs/TASK-20261201-01/03_audit_report.md`；
- 未改 `web/e2e/menu-smoke.spec.ts`、`web/src/mocks/**`、`web/src/api/**`、`server/**`、`contract/**` 或其他未列明文件。

## 还原后范围核对

命令：

```bash
git diff --name-only 21eadd4a7e75f807e020e4820e71e79bd89c74f6 HEAD | sort
```

输出：

```text
.specs/TASK-20261201-01/01_spec.md
.specs/TASK-20261201-01/02_acceptance.yaml
.specs/TASK-20261201-01/03_audit_report.md
web/src/i18n/locales/zh-CN/dict.ts
web/src/pages/data/DictPage.test.tsx
web/src/pages/data/DictPage.tsx
web/src/pages/org/depts/DeptsPage.test.tsx
web/src/pages/org/depts/DeptsPage.tsx
```

`tools/dev-only-paths.txt` 与基线比较命令：

```bash
git diff --exit-code 21eadd4a7e75f807e020e4820e71e79bd89c74f6 -- tools/dev-only-paths.txt
```

退出码：`0`，无输出。即该文件已逐字节回到基线口径。

## 停止点证据：check-dev-refs 失败

在最终返工提交 `a6fc6043806592d74a7f8e5161db2e39b9d244dd` 的工作树执行：

```bash
php tools/check-dev-refs.php
```

真实退出码：`1`

完整终端输出：

```text
FAIL 发现未登记的 dev-only 引用：
  .specs/TASK-20261201-01/01_spec.md:src/mocks/@31
  .specs/TASK-20261201-01/03_audit_report.md:src/mocks/@21
  .specs/TASK-20261201-01/03_audit_report.md:src/mocks/@40
```

失败原因按现场证据只能陈述为：`.specs/` 不再被 `tools/dev-only-paths.txt` 整棵排除后，`check-dev-refs` 将施工单与审校报告中的 `src/mocks/` 字样按未登记 dev-only 引用拦截。按返工指令，本单不得再次修改 `tools/**`，也不得改施工单范围或五项页面实现；后续需要另走独立基础设施变更合入基线，或由规划层正式修订 `01_spec.md` 的 Blast Radius 与只读清单。

## PR 标题与正文

已把 PR #147 标题改为：

```text
fix(web): 补齐部门与字典页遗留体验
```

已把正文改为与实际改动一致：说明本 PR 含三项页面修正、施工单、验收门禁回填证据与独立审校报告；说明 `tools/dev-only-paths.txt` 已还原、当前 diff 不再含 `tools/**`；并明确记录还原后 `check-dev-refs` 的停止点，不再写「只交施工单、不进入实现阶段」。

## 未做事项与原因

- 未重跑 `GATE-01` 至 `GATE-05`，未更新 `02_acceptance.yaml` 的 `execution_proof`：因为还原后 `check-dev-refs` 已触发返工指令写明的停止点，指令要求保留证据后停止。
- 未做独立审校、未填写或改写 `03_audit_report.md`。
- 未处理 `dependency-audit`；它仍是既有基线失败，不属于本单返工范围。
- 未碰 #141、#142–#145、后 10 项或「一般 1、2、4」。
