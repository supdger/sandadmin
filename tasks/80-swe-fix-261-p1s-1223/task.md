# 本地免费 SWE 任务：定点修复 PR #261 的 Sol P1 与 Devin Review 5 项阻断

- 仓库：`supdger/sandadmin`（在临时目录克隆，切到分支 `feat/1x-n12-production-stability-runtime-closeout-1221`，绝不碰 `/Users/code`；完结后清理临时克隆目录）
- 关联 PR：https://github.com/supdger/sandadmin/pull/261
- 规则：在原分支追加 `git commit -s` DCO 提交并推送，禁止新建 PR，禁止 force-push，禁止改动无关文件。

## 必须修复的 P1 清单

1. **外置配置发布包闭环**：`tools/build-release.sh:71–80` 恢复被 Composer 覆盖的 `start.php`（与 `webman` 同步），并让独立迁移入口 `bin/migrate.php:15–17`、`MigrationCommand.php:65–82` 加载外置 `.env`。
2. **失锁测试断言修正**：修复 `SetupLockLossTest.php:89–94` 的 `catch (\Exception)` 吞掉失败断言的问题，确保双库验证旧安装者失锁后写库失败、无法落完成锁。
3. **回滚失败连接彻底释放**：修复 `ProcessPdoStatement.php:21–24,41–64` 与 `ProcessPdoConnection.php:43–52`，确保调用方仍持有 Statement/Result 时发生回滚失败也能真正断开旧物理会话并按实际释放时点归还预算。
4. **会话与授权读主库**：`SessionAuthenticator.php:31–59,69–75` 校验查询强制走主库且校验心跳更新受影响行数，主库已撤销时即使副本滞后也立即拒绝。
5. **副本故障不阻断登录**：`LoginService.php:44–48`、`SqlDialect.php:381–420` 避免获取验证码解析方言时先触发不可达副本导致登录失败，主库正常副本不可达时全新 Worker 可获取验证码并登录。
6. **连接超预算一次性拒启**：`RuntimeConfigGuard.php:42–53,97–129` 超预算时进入停止 Master 的配置拒启路径并明确诊断，不再导致 Worker 反复重启。
7. **Windows 外置路径启动**：`server/windows.php:38–48,76–78,122–126` 修正生成脚本的 `vendor` 绝对路径定位与含空格脚本路径传参。
8. **`--reconfigure` 允许更换同库账号**：`SandInstallCommand.php:102–118,135–142` 允许同库有效新账号原子更新配置（保留原密钥与业务数据，不重跑迁移和初始化，无效凭据时保留原配置）。

## 验收与交付

1. 跑通相关 PHPUnit、PHPStan 与 `git diff --check`。
2. 使用 `git commit -s` 追加提交并推送到 `feat/1x-n12-production-stability-runtime-closeout-1221`。
3. 清理临时目录，在 `RESULT.md` 中汇报提交 SHA 与实测结果。
