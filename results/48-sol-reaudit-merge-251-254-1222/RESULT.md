# 核心地基 PR (#251/#254) Sol 复审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

**PR #251 `47f1714` · REJECT · P1。** 第 46 轮的双库回填问题已修复，旧 `installed` 插件保留执行资格，D01 冻结的 104 份 SQL 与主干逐字节一致。卸载恢复仍有阻塞：账本已提交 `uninstalled/disabled`、日志尚未写入 `unregistered` 时，若第一次恢复目录失败，程序会提示延期，却删除保存原启停状态的日志。无落盘故障注入确认了这一行为。后续即使找回目录，也无法用该快照恢复账本。见 `server/plugin/sandadmin/src/Module/Package/PackageJournal.php:120–159`、同目录 `PackageExecutor.php:185–195,215–247`。

**PR #254 `73c540c` · REJECT · P1。** 第 43 轮要求的发包前关闭 vendor 模式、拒绝缺失 `install-path`、核验加载器和类来源、宿主显式关闭优先，均已落地。启动链仍有两处阻塞：

- `server/plugin/sandadmin/src/Bootstrap/KernelApp.php:22–29` 挂载快照后调用框架入口，框架再次执行 `config/app.php`。`server/support/bootstrap.php:66–74` 又重新读取激活指针，主进程与 Worker 可能使用不同代次。现有主入口测试只调用 `loadAllConfig()`，未覆盖真实启动。见 `server/plugin/sandadmin/tests/Support/assembly-start-child.php:29–34`。[锁定的 Webman 启动源码](https://github.com/walkor/webman-framework/blob/263ef955d8ba6a0cb6fbc1bd0912589ed67c0c8d/src/support/App.php#L33-L45)
- 生产装配根只校验了路径，未落实只读条件。快照保存文件路径，执行配置和路由时仍从磁盘重新读取。见 `server/plugin/sandadmin/src/Infra/AssemblyIntegrityGuard.php:75–79,264–271`、同目录 `AssemblyConfig.php:62–70`。

相对本地 `origin/main` 的只读三方检查未发现文本冲突。两张 PR 的 `git diff --check` 和 77 个 PHP 文件及入口的语法检查通过。CI 全绿沿用你提供的结果，GitHub CLI 本轮未能独立刷新。未重跑真库或服务，未修改文件或执行合入。

主 Agent 实际为 `gpt-6.2-sol / high / openai`。子任务 `gpt62solhigh__n01`、`gpt62solhigh__n04` 均请求 `gpt-6.2-sol / high`，实际均为 `gpt-6.2-sol / high / openai`。
=== RUN COMPLETE ===
