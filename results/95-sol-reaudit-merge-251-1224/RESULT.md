# 1 号根部 PR #251 Sol 终审与合入主干结果（第 95 批）

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

PR #251（`0550a27`）仍有两处 P1，暂缓合并。

- **旧版卸载中断后，升级会卡住恢复。** 旧版在移走插件目录后、写入卸载账本前中断，原 `recover` 可以还原备份。升级后账本仍为 `enabled`，候选会拒绝这类无代次日志，插件目录无法恢复，同名生命周期操作也会被阻塞。已用候选代码复核拒绝分支。[旧版恢复逻辑](https://github.com/supdger/sandadmin/blob/ed2511ab50a6a208228d442a76b9394a5f43a597/server/plugin/sandadmin/src/Module/Package/PackageJournal.php#L105-L121) · [候选判定](https://github.com/supdger/sandadmin/blob/0550a2755c789a70dcf2a2b400c256209972810c/server/plugin/sandadmin/src/Module/Package/PackageJournal.php#L387-L400)
- **自定义 `--plugin-dir` 的启用校验检查了错误的目录。** `enable` 从自定义目录读取 manifest，契约生成与校验却固定扫描 `server/plugin`。默认目录的产物一致时，自定义目录中的本次插件即使未进入生成物，账本仍可转为 `enabled`。[启用逻辑](https://github.com/supdger/sandadmin/blob/0550a2755c789a70dcf2a2b400c256209972810c/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php#L89-L115) · [契约扫描目录](https://github.com/supdger/sandadmin/blob/0550a2755c789a70dcf2a2b400c256209972810c/server/plugin/sandadmin/src/Contract/Build/ContractBuild.php#L328-L367)

新格式日志的同版及新版重装、连续两次 `recover`、旧快照防重放，以及默认路径首装和重装后从 `disabled` 启用、失败可重试，均有第 93 批同提交回归证据。本轮未重跑真实 CLI 文件系统回归。OpenAPI 与生成物逐字节比对通过，`#268` AI 清退完整保留，与本地 `origin/main@ed2511a` 三方合并无冲突，`0015–0040` 的 104 份迁移零变更。

`./repo` 未修改。远端 CI 与审批未核验。主 Agent 实际为 `gpt-6.2-sol / high / openai`。子任务 `recovery`、`enable`、`merge_base` 均请求继承配置，实际线程记录均与主 Agent 相同。
=== RUN COMPLETE ===
