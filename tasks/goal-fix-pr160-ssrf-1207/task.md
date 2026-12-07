# 目标任务：按安全核验打回意见整改 PR #160（出网 TLS 校验与 SSRF 端口边界，纯免费 SWE）

先读取本机旧核验记录：
`/Users/supdger/agent-work/assistant/q/results/goal-step1-misc-1206/RESULT.md`

核对 `~/agent-work/assistant/models.txt` 确认 `swe-2-1-high` 为 Free。本任务全程只用免费 `swe-2-1-high` 和本目录 `reviewer`，严禁调用任何收费模型、ChatGPT CLI 或 Antigravity。

## 目标与交付（直接更新现有 PR #160，不合并）
1. 切到 PR #160 的分支，先合并最新 `origin/main`（#162 已合入），禁止 force push。
2. 逐条修复此前独立安全 reviewer 打回的全部漏洞：
   - host 规范化与百分号编码绕过；
   - 非规范 IPv4（十进制整数、八进制、十六进制、短格式）与 IPv6 映射/ISATAP 绕过；
   - TLS 静态扫描边界问题；
   - 端口范围校验与过宽的回环端口例外。
3. 为每一类绕过向量补齐负向单测，跑 `tools/pre-merge.sh --fast` 和安全回归测试。
4. 调用本目录 `reviewer` 做独立对抗式复审，直到 PASS。
5. 推送到原分支更新 PR #160，**不合并**。

## 结果要求
- 在 `RESULT.md` 首段用大白话说明 PR #160 的安全漏洞修复项、新增对抗用例、检查与 `reviewer` 结论。
- 末行单独输出 `=== RUN COMPLETE ===`。
