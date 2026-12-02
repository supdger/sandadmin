/goal 修好 TASK-20261201-01 这张改动单上快档里剩下的一处失败：施工单提到开发期路径，被 check-dev-refs 拦住。

## 现状（已核实，不要重做实现）

- 仓库：supdger/sandadmin
- 分支：feat/goal-pilot-batch1-leftovers-1201，从当前头 94fe97c30bf2faa74dbb2997f23c82ae5f2d0097 继续（父提交应仍是 72ded6e44862fac111f8e8791d1c83cd032767f4，再往上是基线 21eadd4a7e75f807e020e4820e71e79bd89c74f6）。不要另开分支，不要从 main 开，不要更新 feat/fe-batch1a-1129 本身，不要改 #141，不要给 #142–#145 改基线。
- 沿用已开的 PR https://github.com/supdger/sandadmin/pull/147（目标分支是 feat/fe-batch1a-1129，不是 main）。不要合并、不要关 PR、不要发布、不出生产包。
- 执行层已通过：5 个 automated gates 均为 PASS，业务只改了施工单写死的 5 个前端文件，并回填了 02 的 execution_proof。不要重做这 3 项页面改动，不要改那 5 个业务文件，不要改 02 的门禁断言，不要填写 03_audit_report.md，不要自己做审校。

## 失败原因

本单快档（pre-merge --fast）失败，不是业务测试红。前端 130 个测试文件通过，phpunit 1187 项通过。唯一未过项是：

```
FAIL 发现未登记的 dev-only 引用：
  .specs/TASK-20261201-01/01_spec.md:src/mocks/@31
FAIL: check-dev-refs
```

对应检查：https://github.com/supdger/sandadmin/actions/runs/46750661664/job/143012540370
施工单第 31 行在禁止改动清单里写了 `src/mocks/` 这类开发期路径，被 tools/check-dev-refs.php 当未登记引用。dependency-audit 仍是原来的基线失败，不抬门槛，不必为它返工。

## 改法

施工单是文档，不是业务代码。正确做法是让 `.specs/` 这类施工单不按业务源码来扫：优先在 dev-only 清单里按目录把 `.specs/` 从生产包剔除（门禁对 rm 条目会整棵跳过），这样以后施工单再点名禁止改的开发期路径也不会误伤；如果剔除不合适，就按现有说明文档的办法，把 `.specs/` 加进 check-dev-refs 的文档豁免，并写清理由。不要削弱对真实源码的扫描。不要为过门禁去改施工单原意，也不要改那 5 个业务文件。

## 验收与停止

改完后在本分支重跑本单快档（与仓库同一套 pre-merge --fast），确认 check-dev-refs 通过，快档不再因这一处失败。dependency-audit 允许仍失败。把修补推到同一分支。结束必须写明通过、没通过或被停，并在工作目录写 RESULT.md：改了哪些文件、快档结果、PR 链接。全程 swe-2-1-high，不调 Fable、Opus，不开下级会话，不使用 Cursor，不建库。这一单做完就停，不要合并，不要做审校。
