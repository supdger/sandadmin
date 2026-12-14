你是 Mac 本地免费 SWE-2.1 快速修复任务（严禁调用任何收费模型或收费子代理，主代理与全部子代理必须使用免费 swe-2-1-high）。

任务目标（小步快修，预计 3 到 5 分钟）：
修复 PR #202（分支 `feat/plugin-scaffold-and-docs-1213`）唯一失败的 CI 项 `dependency-audit`，让 PR #202 恢复 10/10 全绿。

步骤：
1. 在独立临时工作目录或 worktree 中检出 `supdger/sandadmin` 远端分支 `origin/feat/plugin-scaffold-and-docs-1213`（绝不污染已有脏工作区，绝不触碰封存 `0001-0007` SQL、`pet_retail`、进销存或旧 `sand-package`）。
2. 在 `server/` 目录运行 `composer audit --locked` 查看当前安全通告（已知涉及 `guzzlehttp/guzzle`、`guzzlehttp/psr7`、`nesbot/carbon`、`smalot/pdfparser` 等），执行最小范围安全版本升级更新 `server/composer.lock`（不改业务源码，不引入不兼容大版本）。
3. 验证 `cd server && composer audit --locked` 为 0 漏洞、`composer validate --strict --no-check-publish` 通过，并在仓库根目录跑通 `bash tools/pre-merge.sh --fast`。
4. 提交并正常推送至 `origin feat/plugin-scaffold-and-docs-1213`（严禁 force push、严禁合并 PR）。
5. 在本目录 `RESULT.md` 开头用 3 行写清：新 commit SHA、升级了哪几个包、`composer audit` 与 `pre-merge --fast` 结果。

完成后最后一行严格输出：
=== RUN COMPLETE ===
