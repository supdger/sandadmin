# 第三步业务与生态六单整合 PR #195 Astra 6.2 最终审放（HEAD 6813be4a）

你是独立终审官（GPT-6.2 Astra），只读核对 PR #195（https://github.com/supdger/sandadmin/pull/195 ，分支 `feat/step3-business-unified-1208`，HEAD `6813be4a`）。

## 本轮只读核对清单
1. **整合完整性与并发/安全边界**：重点核对六大业务生态子系统（异步任务队列/定时调度/死信重试、安全分片上传/站内通知、配置字典导入导出中心、开放平台 API 验签/Webhook 安全投递、插件生态清单/依赖矩阵/生命周期钩子、SandAI 内置核心运行层）的真实实现与高危安全边界（验签防重放、Webhook SSRF 与熔断、上传拓扑/路径防穿越、CSV 公式防注入、调度并发抢占与幂等、SandAI 权限与内置边界）。
2. **迁移号与防偷懒**：确认迁移号落在约定区间 `0030-0039`、未修改封存 `0001-0007` SQL、集成测试无 Fake/Stub/跳过标记、无私加 phpstan 豁免。
3. **CI 与范围**：直接读取 `../prs/pr-195.meta.txt` 确认 HEAD `6813be4a` 的 GitHub Actions 18/18 全绿（0 失败、0 挂起），无需联网调用 `gh`；确认未触碰 `pet_retail`、进销存或旧 `sand-package`。

## 输出硬要求
第一行必须严格输出以下两者之一（不要加任何前缀或 markdown 符号）：
MERGE_ORDER: 195
或
MERGE_ORDER: NONE

随后用简洁中文给出逐项只读核对结论，末行输出 `=== AUDIT REPORT END ===`。
