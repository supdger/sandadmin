# 发版四道关最新核验报告

- 生成时间：2026-12-15T05:05:10+00:00
- 总结论：不能发版
- 安全能力矩阵：已落地实测 6 项，待前置合入 7 项

## 四道关结论

| 关卡 | 当前状态 | 口径 |
| --- | --- | --- |
| 高标准成熟框架清单机器核验 | 未通过 | tools/release-gate/check-high-standard.php |
| 安全稳定审计项闭环 | 通过 | composer audit、测试完整性、命名检查、合并前快门禁 |
| 真实双库压测与故障演练 | 待激活 | 等待 tools/perf/gate.php 随压测 PR 合入 main 后自动激活 |
| 独立安全清单复查 | 待激活 | tests/release-gate/SecurityChecklistTest.php |

## 命令执行清单

| 检查 | 结果 |
| --- | --- |
| 高标准成熟框架清单机器核验 | 未通过 |
| 独立安全红线自动化复查 | 通过 |
| 导出安全能力矩阵 | 通过 |
| 测试完整性与豁免只减不增 | 通过 |
| 命名规范机器检查 | 通过 |
| Composer 锁定依赖安全审计 | 通过 |
| 合并前快门禁 | 通过 |
| 真实双库压测与故障演练门禁 | 待激活 |

## 高标准清单明细

| 核验项 | 结果 | 证据 |
| --- | --- | --- |
| 常驻内存无状态污染 | FAIL | server/src/Task/TaskRuntime.php 含函数内 static 变量 |
| 双库迁移一致性与 0001-0007 封存 | PASS | 0001-0007 双库主迁移与 0004-0007 回退脚本 SHA-256 全部命中锁定值，版本、触达表与回退配对一致 |
| 雪花 ID 与自增表边界 | FAIL | pg sand_system_login_log 仍使用数据库自增而非应用层雪花发号<br>pg sand_system_audit_log 仍使用数据库自增而非应用层雪花发号<br>pg sand_system_task_run 仍使用数据库自增而非应用层雪花发号<br>pg sand_system_schedule_run 仍使用数据库自增而非应用层雪花发号<br>pg sand_system_session 仍使用数据库自增而非应用层雪花发号<br>mysql sand_system_login_log 仍使用数据库自增而非应用层雪花发号<br>mysql sand_system_audit_log 仍使用数据库自增而非应用层雪花发号<br>mysql sand_system_task_run 仍使用数据库自增而非应用层雪花发号<br>mysql sand_system_schedule_run 仍使用数据库自增而非应用层雪花发号<br>mysql sand_system_session 仍使用数据库自增而非应用层雪花发号 |
| 插件清单与生命周期契约 | PASS | catalog.json 登记完整，安装/升级/卸载/中断恢复、摘要与签名验证链齐备 |
| MIT 与第三方许可证合规 | PASS | 根 MIT 许可证、NOTICE 与 composer.lock 许可证准入名单核验通过<br>LGPL 组件需随制品保留原始许可证文本：phpmailer/phpmailer(LGPL-2.1-only)、smalot/pdfparser(LGPL-3.0) |
| 无硬编码凭据与默认弱口令 | FAIL | server/config/plugin/tinywan/storage/app.php:35 命中默认口令/占位密钥<br>server/config/plugin/tinywan/storage/app.php:67 命中默认口令/占位密钥<br>server/.env.example:12 命中默认口令/占位密钥 |
| 测试防造假：0 假替身与 0 静默跳过 | FAIL | memory-double=1<br>test-skip=33 |

## 独立安全清单能力矩阵

| 安全项 | 状态 | 证据或缺口 | 激活条件 |
| --- | --- | --- | --- |
| 登录认证 | 待前置 PR 合入后自动激活 | 契约未登记登录建立会话端点，生产身份提供者也未落地 | 登录端点、真实口令校验、失败锁定与会话签发进入 main 后自动激活 |
| 会话隔离 | 待前置 PR 合入后自动激活 | 只有请求上下文隔离原语，生产会话身份提供者尚未落地 | 生产 Authenticator/PrincipalProvider 与会话存储进入 main 后自动激活 |
| 权限越权防护 | 待前置 PR 合入后自动激活 | 契约与控制器权限检查已在仓，但生产身份提供者尚未落地，不能宣称端到端越权防护通过 | 生产身份链与越权矩阵进入 main 后自动激活 |
| CSRF 防护 | 已落地实测通过 | CsrfMiddleware 用真实请求实测跨源写拒绝、同源标记写放行 |  |
| SSRF 防护 | 已落地实测通过 | OutboundAddressGate 实测私网/回环/非 HTTP 目标拒绝 |  |
| SQL 注入防护 | 已落地实测通过 | 生产源码扫描未见请求输入拼接进 SQL；内部方言插值均为固定字面量 |  |
| XSS 防护 | 已落地实测通过 | ContentSanitizer 与安全响应头中间件真实执行通过 |  |
| 敏感字段脱敏 | 已落地实测通过 | AuditChangeRedactor 对口令、密钥、用户个人信息实测脱敏 |  |
| 多组织隔离 | 待前置 PR 合入后自动激活 | 框架当前只有单组织上下文，跨组织越权矩阵尚无生产入口 | TenantContextProvider 与双组织越权矩阵随 SandIAM/多组织前置 PR 合入后自动激活 |
| 审计日志防篡改 | 待前置 PR 合入后自动激活 | 当前只有写前脱敏与审计写入点，未见哈希链或 WORM 证据 | 审计哈希链/WORM 外送实现合入 main 后自动激活 |
| 管理后台与 SandIAM 账号硬隔离 | 待前置 PR 合入后自动激活 | main 未安装 SandIAM 运行载荷，无法实测账号边界 | SandIAM 二期账号隔离契约与测试夹具合入 main 后自动激活 |
| 限流防爆破 | 待前置 PR 合入后自动激活 | 限流中间件已在仓，但登录端点未合入，不能宣称防爆破链路实测通过 | 登录端点与数据库/Redis 共享计数集成环境就绪后自动激活 |
| 错误响应不泄露堆栈 | 已落地实测通过 | ErrorMiddleware 用真实异常实测内部细节不外泄 |  |

pending 不代表通过；四道关任一未通过或待激活时，本门禁退出非零。
