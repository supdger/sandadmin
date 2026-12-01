# [TASK-ID] 独立审校报告

## 最终裁决（Verdict）
- **结论**：APPROVE（通过，允许合并）/ REJECT（打回，需执行层返工）
- **门禁核验**：automated_gates 全部为 PASS 且附带有效终端输出？（是 / 否）

## 逐条断言核验（Semantic Assertions）

| 断言 ID | 核验结果 | 审校证据 / 发现的问题（精确到文件与行号） |
| :--- | :--- | :--- |
| ASSERT-01 | PASS / FAIL | ... |
| ASSERT-02 | PASS / FAIL | ... |
| ASSERT-03 | PASS / FAIL | ... |

## 边界漏洞与回归风险（挑刺区）
- **致命缺陷（Blocker，必须修复）**：
- **次要建议（Non-blocking，可记录不阻塞）**：

## 返工指令（仅当 Verdict 为 REJECT 时填写）
直接给执行 Agent 的精准修复指令，禁止重新发散需求：
- [文件路径:行号]：问题描述 -> 期望修改方式 -> 需重新运行的 GATE ID。
