# Mac 历史任务产物清理与自动回收规则落地结果

- **总计释放空间**：`100.97 GB`
  - `/Users/supdger/agent-work/assistant`：103.02 GB -> 1.99 GB（释放 `101.03 GB`，清理历史目录 `393` 个，文字记录均已保留）
  - `/Users/supdger/.tmp`（phpstan + node-compile-cache）：3.98 GB -> 4.04 GB（释放 `0.00 GB`；phpstan: 清理 0 项; node-compile-cache: 清理 0 项）
- **长效自动回收规矩**：已为 runjob.sh 写入完结自动回收临时代码副本/worktree 钩子（原件备份为 runjob.sh.bak-1222，bash -n 校验通过）
- **安全边界确认**：未触碰 `/Users/code`，未删除顶层调度脚本与记录（`runjob.sh`、`qwatch.sh`、`tokens.sh`、`usage.log`、`.maxslots`、`.paused` 等）。

## 完整保留未动的目录（共 25 个）
- 37-swe-oa-03b051-03b053-project-preliminary-1221 (24h内修改)
- 38-sol-audit-neon-wave2-n01-n06-1221 (24h内修改)
- 39-fix-mac-lulu-baidu-bt-1221 (24h内修改)
- 39b-fix-mac-lulu-baidu-bt-1221 (24h内修改)
- 39c-check-bt-ips-lulu-clash-1221 (24h内修改)
- 40-sol-audit-merge-green-independent-1221 (24h内修改)
- 41-sol-audit-neon-wave3-n05-n09-n12-n07-1222 (近期/今日任务,24h内修改)
- 42-bench-opus56-vs-neon-core-1222 (近期/今日任务,24h内修改)
- 42b-read-bench-report-1222 (近期/今日任务,24h内修改)
- 43-sol-reaudit-merge-251-252-254-1222 (近期/今日任务,24h内修改)
- 44-opus56-fix-251-254-252-1222 (近期/今日任务,24h内修改)
- 45-sol-reaudit-merge-268-269-1222 (近期/今日任务,24h内修改)
- 46-sol-reaudit-merge-251-1222 (近期/今日任务,24h内修改)
- 47-sol-reaudit-merge-270-259-1222 (近期/今日任务,24h内修改)
- 48-sol-reaudit-merge-251-254-1222 (近期/今日任务,24h内修改)
- 49-swe-oa-pr9-finish-1222 (近期/今日任务,24h内修改)
- 50-swe-oa-03b009-03b013-doc-directory-1222 (近期/今日任务,进程运行中,24h内修改)
- 51-sol-reaudit-merge-270-259-261-1222 (近期/今日任务,24h内修改)
- 52-swe-oa-merge-and-boot-shdemo-1222 (近期/今日任务,进程运行中,24h内修改)
- 53-mcp-step1-3flagships-ideation-1222 (近期/今日任务,24h内修改)
- 54-mcp-step1-carbon-astra-1222 (近期/今日任务,24h内修改)
- 55-mcp-step2-4flagships-formal-plans-1222 (近期/今日任务,进程运行中,24h内修改)
- 56-mac-cleanup-history-and-autoclean-1222 (近期/今日任务,进程运行中,24h内修改)
- q (顶层保留)
- queue (顶层保留)

=== RUN COMPLETE ===
