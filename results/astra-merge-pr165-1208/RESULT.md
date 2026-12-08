# 第一步尾巴 PR #165 Astra 6.2 终审与审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

绑定 HEAD `4f7ba5b279637b359e489e768fd5a1c82f919406`。裁决 **REJECT**。上一轮 3 项阻断已核销 2 项，扫描器仍同时存在误报和漏报。

1. **硬编码扫描范围：未核销。** 单测已证明普通注释及含“源哈希／请勿手改”的构建文件头不会触发门禁。但扫描器仍将 `TaskCli.php:33` 的“配置加载失败”纳入基线，该文案由 `task-show.php:24` 写入标准错误。只读复核还确认，多行日志中的中文会被误报，同一行含 `error_log` 字样的接口文案则会漏报。**必须修复**扫描范围和按整行跳过的判断，并为两种情况补回归测试。[文件头单测](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.diff:2018) · [扫描逻辑](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.diff:2172) · [误收基线](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.diff:2969) · [CLI 输出](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/repo/server/bin/task-show.php:24)
2. **Domain 反向依赖：已核销。** `SessionExpiredException`、`UnauthenticatedException`、`FileException` 均已移除对 `Application\Error\ErrorText` 的依赖。两个鉴权异常的默认文案由 `ErrorResponder::domainMessage()` 按码解析，文件异常由 `FileHttp::resolveFileMessage()` 解析。文件 404 单测同时断言领域异常消息为空、HTTP 响应显示“文件不存在”。[领域异常差异](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.diff:972) · [鉴权响应](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.diff:301) · [文件响应](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.diff:734) · [404 断言](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.diff:1897)
3. **两项 Semi Design 补丁：已核销。** 完整差异共 51 个文件。`web/` 唯一改动是 `web/src/api/v1/contract.generated.ts:4` 更新契约源哈希，Semi 组件、样式及交互代码均无差异。[完整前端差异](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.diff:3007)

**其余必须修复项**

- **落实基线只减不增。** 当前检查只比较同一提交的源码和基线，同时扩大两者仍可通过。首次登记后，CI 应对照目标分支，逐文件、逐文案拒绝新增条目或计数增长。[当前比较逻辑](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.diff:2263) · [现有基线保护清单](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/repo/tools/pre-merge.sh:160)
- **移除对开发专用符号的特殊编码。** 基线生成器专门转义 `McpController` 等名称，现有 `check-dev-refs.php` 按原文匹配，因此识别不到解码后仍存在的引用。应显式界定审计元数据的检查范围，保留对实际源码的检测。未发现开发登录能力因此进入生产的证据。[特殊编码](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.diff:2246) · [原文匹配](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/repo/tools/check-dev-refs.php:93)
- **保留三个异常原有的公开调用方式。** 两个鉴权异常删除了首个 `string $message` 参数，旧调用传入自定义提示会触发 `TypeError`。`FileException::invalid()` 也移除了自定义提示参数。仓内未找到使用旧参数的调用，但公开签名已改变。应保留自定义提示与异常链，仅对默认提示按码翻译，并补兼容用例。[鉴权构造签名](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.diff:980) · [文件异常签名](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.diff:1019)

**CI 与禁区通过。** 所给 HEAD 快照中 **16/16** 项 CI 全部成功，含两次 `dependency-audit`。PHPMailer 锁定 `v7.4.1`，工作流执行 `composer audit --locked`。完整差异未触碰 `pet_retail`、进销存、旧 `sand-package` 或双库封存的 `0001–0007` SQL，未发现新增 PHPUnit 跳过标记。本轮为只读终审，未重跑整套 CI。[CI 快照](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/prs/pr-165.meta.txt:1) · [锁定版本](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/repo/server/composer.lock:3247) · [审计命令](/Users/supdger/agent-work/assistant/astra-merge-pr165-1208/repo/.github/workflows/dependency-audit.yml:40)

模型记录：主审 `gpt-6.2-astra / high / openai`。子审请求与实录一致：`solhigh__scanner`、`solhigh__response` 均为 `gpt-6.1-sol / high`，`solmedium__scope` 为 `gpt-6.1-sol / medium`，provider 均为 `openai`。

=== AUDIT REPORT END ===
=== RUN COMPLETE ===
