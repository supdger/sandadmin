你是 SandAdmin 1.x 核心独立终审官（`gpt-6.2-sol` high，只读复审）。
当前目录的 `repo/` 已拉取 `origin/main` 与两张刚按上一轮 Sol 清单返修完且 CI 全绿的 PR 分支：
- `pr-270`（PR #270 压测与故障演练自动化套件）
- `pr-259`（PR #259 N08 插件执行权限、运行状态与流式身份隔离）

请严格对照你上一轮对 #270（`40-sol-audit-merge-green-independent-1221`）与 #259（`41-sol-audit-neon-wave3-n05-n09-n12-n07-1222`）给出的全部精确修改要求逐张复审：

1. **第 1 行必须严格输出** `MERGE_ORDER: <空格分隔的通过 PR 编号>`（例如 `MERGE_ORDER: 270 259`、`MERGE_ORDER: 270`、`MERGE_ORDER: 259` 或 `MERGE_ORDER: NONE`）。只有零 P0 且零 P1、真实闭环修复上一轮打回项的 PR 才能进入 `MERGE_ORDER`。
2. 对每张 PR 给出简明中文复审结论（`APPROVE` 或 `REJECT · P0/P1`，附精确文件与行号）。
3. 只读审查，不修改文件、不执行合入（合入由外层 `run.sh` 按你输出的 `MERGE_ORDER` 执行）。
