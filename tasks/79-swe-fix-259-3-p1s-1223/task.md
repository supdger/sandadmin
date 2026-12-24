# 本地免费 SWE 任务：定点修复 PR #259 的 3 处 Sol P1

- 仓库：`supdger/sandadmin`（在临时目录克隆，切到分支 `feat/1x-n08-plugin-execution-runtime-stream-1221`，绝不碰 `/Users/code`；完结后清理临时克隆目录）
- 关联 PR：https://github.com/supdger/sandadmin/pull/259
- 规则：在原分支追加 `git commit -s` DCO 提交并推送，禁止新建 PR，禁止 force-push，禁止改动无关文件。

## 必须修复的 3 处精准 P1

1. **统一活动代次装配与发布入口**：
   - 定位：`SetupService.php:67–78`、`SandInstallCommand.php:129–140`、`tools/package-ops:29,290–306`、`PackageExecutor.php:391–397`。
   - 修复：网页安装、命令行安装和 `tools/package-ops` 全部复用与 Worker 一致的宿主配置和活动代次发布逻辑，不得漏掉流式/任务/文件绑定或漏调发布回调。
   - 验收：同一制品在不同目录启动代次一致；存量升级、全新安装和包操作后，当前代次可开流，旧代次被拒绝。

2. **CLI 与 Web 消费链共用权威状态与活动代次检查**：
   - 定位：`PluginExecutionScope.php:389–413`、`TaskExecutor.php:82–109`。
   - 修复：移除/收口 CLI 跳过权威状态与代次检查的旧注册表分支；Web 与 CLI 认领任务时必须核对活动代次，旧代次 Worker 绝不能认领或把代次不匹配的任务写成终态 `handler_failed`。
   - 验收：旧 Worker 不改变任务行，当前 Worker 能完成任务，认领后停用的插件处理器不再执行。

3. **全局审计权限转授防越权全入口闭环**：
   - 定位：`RoleService.php:172–210,229–256,343–363`、`UserService.php:519–542`。
   - 修复：所有能转授 `system:audit:global-read` 的入口（保存、角色复制、删除替换、用户角色分配）执行同一授权判断，缺少该权限的角色管理员不得转授，合法授权仍能经权限树完成。

## 验收与交付

1. 跑通相关 PHPUnit、PHPStan 与 `git diff --check`。
2. 使用 `git commit -s` 追加提交并推送到 `feat/1x-n08-plugin-execution-runtime-stream-1221`。
3. 清理临时目录，在 `RESULT.md` 中汇报提交 SHA 与实测结果。
