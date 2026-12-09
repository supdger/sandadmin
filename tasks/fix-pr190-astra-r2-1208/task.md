在仓库 supdger/sandadmin 上，目标分支 `feat/anti-slacking-ci-gates`（PR #190，当前 HEAD `5c00e473`）。

Astra 6.2 终审已确认范围与 CI 全部通过，仅剩 2 处精准漏洞，请只修这两处，不要破坏已有通过项：

1. **集成测试替身扫描补齐 PHPUnit 原生替身方法**（`tools/check-test-integrity.php:55-70`）：
   - 除 `Fake*` / `Stub*` 类名与 `markTestIncomplete` / `markTestSkipped` 外，新增拦截 PHPUnit 原生替身调用：`createStub`、`createConfiguredStub`、`createMock`、`createPartialMock`、`getMockBuilder`（真实代码调用，注释和字符串仍放行）。
2. **修复 `ALLOWLIST` 表达式绕过与 `main` 推送基线**（`tools/check-test-integrity.php:313-314`、`.github/workflows/merge-gates.yml:87`）：
   - `tools/check-test-integrity.php` 提取 `ALLOWLIST` 常量时，不再读完首个数组就停止：要求 `ALLOWLIST` 必须是单一字面量数组（若出现 `array_merge`、`+` 合并、函数调用或任何非字面量数组表达式直接 fail-closed 报错拒绝），并完整提取该数组内全部条目；
   - `.github/workflows/merge-gates.yml` 传入基线 ref 时，在 `push` 到 `main` 事件使用 `${{ github.event.before }}`（首个 commit 除外回退 `HEAD~1`），在 `pull_request` 事件使用 `origin/${{ github.base_ref }}`（或 `origin/main`），确保 `main` 推送也能识别当次新增豁免。
3. **补齐 3 项回归单测**：
   - `Integration` 中调用 `$this->createStub(...)` 被拦截；
   - `ALLOWLIST` 用 `array_merge([...], [...])` 或 `[...] + [...]` 试图加豁免被拒绝；
   - 基线对比逻辑在 `push`（旧 SHA -> 新 SHA）场景下能识别新增豁免。

### 纪律
- 只改上述门禁脚本、工作流与单测，不触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。
- 跑通 `bash tools/pre-merge.sh --fast`、对应单测、`python3 tools/naming_check.py code`。
- 普通 `git push origin feat/anti-slacking-ci-gates`（严禁 force push），不新建 PR，不合并 PR。
- 结果写入 `RESULT.md`，首段写 3 行要点，末行输出 `=== RUN COMPLETE ===`。
