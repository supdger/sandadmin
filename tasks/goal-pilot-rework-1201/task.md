/goal 按独立审校返工指令处理 TASK-20261201-01：把越界改动的 tools/dev-only-paths.txt 还原到基线，更新门禁证据和改动单说明。不要改已经通过的三项页面实现。

严格按 .specs/<TASK-ID>/01_spec.md 编码，严禁修改 Blast Radius 之外的文件。编码完成后，必须逐条运行 02_acceptance.yaml 中的所有 command，将真实退出码和终端输出摘要回填至 execution_proof。任一 Gate 未通过前，禁止宣告任务完成。

角色：你是执行层，这是同一 TASK-ID 的第一次审校打回返工。只执行下面「返工指令」原文，禁止重新发散需求。只可回填 02 的 execution_proof，不得改写门禁断言、不得改 01_spec.md、不得改 03_audit_report.md、不得自己做审校。

## 仓库与分支

仓库：supdger/sandadmin。在已有分支 feat/goal-pilot-batch1-leftovers-1201 上继续，从当前头 5c9c861f4ebf5e110c3df6be4a107b44aa1054f2 开工（这是回填 REJECT 审校报告的提交；它的父提交是 399c1164d278b732775c18e0c8f6e43470da6605，再往上是实现 94fe97c30bf2faa74dbb2997f23c82ae5f2d0097、规划层 72ded6e44862fac111f8e8791d1c83cd032767f4，基线 21eadd4a7e75f807e020e4820e71e79bd89c74f6）。不要另开分支，不要从 main 开，不要更新 feat/fe-batch1a-1129 本身，不要改 #141，不要给 #142–#145 改基线，不要 rebase 这些旧头。把结果推到同一分支，沿用已开的 PR https://github.com/supdger/sandadmin/pull/147（目标分支是 feat/fe-batch1a-1129，不是 main）。不要合并、不要关 PR、不要发布、不出生产包。

## 审校结论（已核实）

独立审校已填进 .specs/TASK-20261201-01/03_audit_report.md，结论是 REJECT。审校对照头是 399c1164d278b732775c18e0c8f6e43470da6605。打回只因一条：执行层改了施工单列为只读的 tools/dev-only-paths.txt（把 .specs 登记进发布剔除），越出允许修改的 5 个文件。ASSERT-02、ASSERT-03、ASSERT-04、ASSERT-05、ASSERT-06 均已通过；五个门禁证据齐全。dependency-audit 仍是原来的基线失败，不作为打回理由，不必为它返工。

## 返工指令（从 03 原文转录，必须按此执行）

- `tools/dev-only-paths.txt`：越界修改了 `01_spec.md` 禁止触碰的 `tools/**` 文件 -> 将该文件完整还原至基线 `21eadd4a7e75f807e020e4820e71e79bd89c74f6`，确保本分支除 `.specs/TASK-20261201-01/` 外仅包含施工单允许的 5 个文件。若还原后发布剔除或同类检查失败，把失败证据交回，**禁止**再次修改 `tools/**`；须另走独立基础设施变更合入基线，或由规划层先正式修订 `01_spec.md` 的 Blast Radius 与只读清单后再做。不要在本单里「顺便」改门禁或施工单断言。
- `web/src/pages/org/depts/DeptsPage.tsx` 的底栏实现**不要改**。首次加载和空结果已经走无底栏分支，不存在「共 0 条」的首次加载漏洞；不要为这条误判再加一层重复守卫，也不要改查询参数、拖拽、删除、状态切换、权限判断或表格列。
- 不要修改 `01_spec.md`、`02_acceptance.yaml` 中的门禁定义和断言，不要改 `web/e2e/menu-smoke.spec.ts`、`web/src/mocks/**`、`web/src/api/**`、`server/**`、`contract/**` 或其他未列明文件。
- 返工完成后，必须在最终提交上重新执行全部 5 项门禁（`GATE-01` 至 `GATE-05`），并更新 `02_acceptance.yaml` 的 `execution_proof` 为最新真实终端输出摘要；同时把 PR 标题和正文改成与实际改动一致。

## 试点约束

全程只用 swe-2-1-high，不调 Fable、Opus 或其他收费子代理。你本身就是这个会话，不许再开下级会话。不使用 Cursor。不建库。不碰后 10 项，不碰 #142–#145。一般 1、2、4 不要做。不上云端。只占 1 个本地进程。不要填写或改写 03。

## 停止与交付

先完成还原并推到同一分支，同时把 PR 标题和正文改成与实际改动一致（已含三项页面改动、施工单和审校报告，不再写「只交施工单、不进入实现阶段」）。然后在最终头上重跑 GATE-01 至 GATE-05，回填 02 的 execution_proof。

若还原后 check-dev-refs 或同类发布剔除检查失败：不要再改 tools/**，不要改施工单范围，不要改五项页面实现；在 RESULT.md 里完整保留失败命令、退出码和输出，然后停止。这仍算本单应按指令完成的停点，不是自行发挥去修门禁。

写死最多 8 轮、最长 45 分钟；到上限必须停止并写明卡在哪。结束必须写明通过、没通过或按指令停在检查失败证据，并在工作目录写 RESULT.md。这一单做完就停，不要自己做审校，不要合并。
