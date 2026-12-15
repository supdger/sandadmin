# 高标准成熟框架机器核验报告

- 生成时间：2026-12-15T05:03:36+00:00
- 总结果：FAIL

| 核验项 | 必过 | 结果 | 证据 |
| --- | --- | --- | --- |
| 常驻内存无状态污染 | 是 | FAIL | server/src/Task/TaskRuntime.php 含函数内 static 变量 |
| 双库迁移一致性与 0001-0007 封存 | 是 | PASS | 0001-0007 双库主迁移与 0004-0007 回退脚本 SHA-256 全部命中锁定值，版本、触达表与回退配对一致 |
| 雪花 ID 与自增表边界 | 是 | FAIL | pg sand_system_login_log 仍使用数据库自增而非应用层雪花发号<br>pg sand_system_audit_log 仍使用数据库自增而非应用层雪花发号<br>pg sand_system_task_run 仍使用数据库自增而非应用层雪花发号<br>pg sand_system_schedule_run 仍使用数据库自增而非应用层雪花发号<br>pg sand_system_session 仍使用数据库自增而非应用层雪花发号<br>mysql sand_system_login_log 仍使用数据库自增而非应用层雪花发号<br>mysql sand_system_audit_log 仍使用数据库自增而非应用层雪花发号<br>mysql sand_system_task_run 仍使用数据库自增而非应用层雪花发号<br>mysql sand_system_schedule_run 仍使用数据库自增而非应用层雪花发号<br>mysql sand_system_session 仍使用数据库自增而非应用层雪花发号 |
| 插件清单与生命周期契约 | 是 | PASS | catalog.json 登记完整，安装/升级/卸载/中断恢复、摘要与签名验证链齐备 |
| MIT 与第三方许可证合规 | 是 | PASS | 根 MIT 许可证、NOTICE 与 composer.lock 许可证准入名单核验通过<br>LGPL 组件需随制品保留原始许可证文本：phpmailer/phpmailer(LGPL-2.1-only)、smalot/pdfparser(LGPL-3.0) |
| 无硬编码凭据与默认弱口令 | 是 | FAIL | server/config/plugin/tinywan/storage/app.php:35 命中默认口令/占位密钥<br>server/config/plugin/tinywan/storage/app.php:67 命中默认口令/占位密钥<br>server/.env.example:12 命中默认口令/占位密钥 |
| 测试防造假：0 假替身与 0 静默跳过 | 是 | FAIL | memory-double=1<br>test-skip=33 |
