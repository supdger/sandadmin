# 任务运行约束
- 全程只允许使用免费模型 `swe-2-1-high`，唯一允许的子代理是本目录下的 `reviewer`。
- 严禁调用任何收费模型（Opus/Fable/Astra/Sol/Carbon/Neon/Fusion），严禁调用 ChatGPT CLI 或 Antigravity CLI。
- 严禁建真实生产库、执行真实生产迁移、触碰 `pet_retail` 或进销存、触碰 `#95/#121/#147/#148/#149` 路径、泄露密码/token、force push 或 `--admin` 合并。
- 全部完成后在 RESULT.md 首段用 3-5 句大白话写清结论与 PR 链接，末行单独输出 `=== RUN COMPLETE ===`。
