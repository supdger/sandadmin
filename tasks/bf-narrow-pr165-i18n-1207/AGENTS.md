# 任务运行约束
- 全程只允许使用免费模型 `swe-2-1-high`，唯一允许的子代理是本目录下的 `reviewer`。
- 严禁调用任何收费模型（Opus/Fable/Astra/Sol/Carbon/Neon/Fusion），严禁调用 ChatGPT CLI 或 Antigravity CLI。
- 严禁触碰 `pet_retail`、进销存、已下线旧 `sand-package` 或 `server/phpstan.neon.dist`、`tools/` 等 CODEOWNERS 受保护路径。
- 完成后在 RESULT.md 首段用 3 句大白话写清结论与 PR 链接，末行单独输出 `=== RUN COMPLETE ===`。
