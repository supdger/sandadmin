仓库：supdger/sandadmin
分支：feat/web-unified-1208（PR #197）

任务目标：修复 PR #197 在 `快档：pre-merge --fast`（`check-dev-refs`）与 `dependency-audit`（生产包残留免登录/dev 链符号）中仅剩的 1 处失败：`web/vite.config.test.ts` 里直接出现了 `mockServiceWorker` 和 `VITE_ENABLE_MOCKS`，导致未登记在 `tools/dev-only-paths.txt` 且未被发布打包脚本剥离。

修复要求：
1. 查看 `tools/dev-only-paths.txt` 与生产包剥离脚本，采取仓库规范做法（例如把测试迁入发布脚本自动剥离的测试目录，或保持在 `web/` 内遵循 `tools/dev-only-paths.txt` 规则，且不削弱 `VITE_ENABLE_MOCKS=true` 生产构建零残留的测试断言）。
2. 本地实跑 `bash tools/pre-merge.sh --fast`、`cd web && pnpm test && pnpm build` 与生产包剥离/符号扫描脚本，确保 0 失败。
3. 普通 `git push origin HEAD:feat/web-unified-1208`（严禁 force push、新建 PR 或合并 PR），在 `RESULT.md` 首段用 3 行写清提交 SHA 与门禁输出，末行输出 `=== RUN COMPLETE ===`。
