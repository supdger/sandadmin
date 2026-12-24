# Astra 定点收口 MCP P0 (#279/#280) 结果（第 90 批）

- PR #279：pushed (b2028e089996cfa5a6e833311df26cec81a412e4)
- PR #280：pushed (72c3f2aaa1c200ee96bb3116213517b82149d0da)

**PR #279 的两处 P1 均已修复，独立复审通过，已签署提交。**

- **防快照回滚**：新增 `TrustedHistoryCheckpointInterface`，强制核对独立检查点的序列号和根摘要，拒绝完整旧快照、发布前旧空快照及过期缓存。
- **逐版全量校验**：逐份校验原始 JSON，逐对校验相邻版本演进。使用有效签名覆盖中间版本换字段 ID、清墓碑、降级 `secret_never` 三类回归。

| 验证项 | 结果 |
|---|---|
| 契约 PHPUnit | 76 项通过，289 个断言 |
| 全量单测 | 2,019 项通过，11,645 个断言，5 条弃用提示 |
| PHPStan max（含仓库规则） | 0 错误 |
| `git diff --check` | 通过 |
| Astra 独立复审 | 通过 |

**提交** `b2028e089996cfa5a6e833311df26cec81a412e4`  
DCO 已签署，工作区干净。未推送、未部署。

兼容性变更：签名清单升级至 v2，旧清单需重新签名，接入方须提供独立可信检查点来源。

**模型记录**  
主 Agent：`gpt-6.3-astra / high / openai`

子任务请求配置与实际记录均一致，provider 均为 `openai`。

| 子任务 | 请求及实际模型 |
|---|---|
| solhigh__history | gpt-6.1-sol / high |
| solhigh__regression | gpt-6.1-sol / high |
| solmedium__commit | gpt-6.1-sol / medium |
| astramedium__review | gpt-6-astra / medium |


**PR #280 的三处 P1 已修复，独立复验通过，已完成 DCO 签署提交。**

提交 `72c3f2aaa1c200ee96bb3116213517b82149d0da`，工作区干净。

| 修复项 | 验收结果 |
|---|---|
| TOCTOU 竞态 | 新建仅独占发布，取消覆盖式 `rename()` 回退。已有文件锁内核对目录句柄与目标状态，人工保存、删除、父目录替换回归通过 |
| 迁移查重 | 改用 `scandir()`，枚举失败拒写，方括号路径并发测试确认只落一份 |
| 凭据泄漏 | `DB_TYPE` 固定白名单，资源拒绝链接、越界及读取期间身份和内容变化，假凭据零泄漏回归通过 |

**最终验证**

- PHPUnit 单测 **2,003 项通过，12,591 个断言**，另有 5 条既有弃用提示。
- PHPStan 最高级别及 MCP 专项检查均零错误。
- 命名检查、`git diff --check`、pre-commit 均通过。
- 契约套件运行 315 项，其中 129 项为既有未完成用例。

**能力边界**：PHP 的 `flock` 属于协作锁，无法强制阻止绕过锁直接修改同一 inode 的外部进程。未推送、未部署、未进行线上验收。

**模型记录**：主 Agent 为 `gpt-6.3-astra / high / openai`。以下子任务请求与实际记录一致，provider 均为 `openai`。

| 子任务 | 请求及实际配置 |
|---|---|
| solmedium__branch | gpt-6.1-sol / medium |
| solmedium__gate | gpt-6.1-sol / medium |
| astrahigh__write | gpt-6-astra / high |
| solhigh__read | gpt-6.1-sol / high |
| astrahigh__write_review | gpt-6-astra / high |
| astramedium__read_review | gpt-6-astra / medium |


=== RUN COMPLETE ===
