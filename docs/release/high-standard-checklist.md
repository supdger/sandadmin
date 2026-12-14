# SandAdmin 1.x 高标准成熟框架核验清单

本清单是发版门禁的机器核验口径，配套脚本：

```bash
php tools/release-gate/check-high-standard.php
bash tools/release-gate/run-all.sh
```

清单只认仓库内可复查证据：源码、迁移、契约、锁定文件、测试与门禁输出。口头说明、截图、人工承诺都不算通过；尚未合入 `main` 的能力必须标成“待激活”，不得写成已通过。

## 一、对标口径

对标对象不是单一框架的某个卖点，而是 Go/Java 一流框架在工程化上的共同底线：

| 能力面 | Gin / go-zero / Kratos | Spring Boot / Spring Cloud | Vert.x / Quarkus | SandAdmin 1.x 必须具备的落点 |
| --- | --- | --- | --- | --- |
| 常驻运行 | Go 服务天然常驻，请求态靠作用域隔离 | Servlet/Bean 生命周期清晰，请求态不入单例 | 事件循环常驻，对阻塞与内存泄漏极敏感 | 常驻 worker 请求间零状态污染，收尾断言、事务断言、内存水位重启 |
| 数据迁移 | 迁移版本化、可审计 | Flyway/Liquibase 生态成熟 |  schema 版本与启动检查 | PostgreSQL 15+ 与 MySQL 8.4 双库一致，封存迁移哈希锁定 |
| 编号体系 | 分布式 ID 与自增边界清楚 | 雪花/UUID/序列按场景选择 | 高并发写入避开热点 | 数量可预见表用自增，高增长日志/会话/票据类用应用层雪花 bigint |
| 插件契约 | go-zero/Kratos 有明确扩展边界 | Spring Boot starter 生命周期清楚 | Quarkus 扩展有构建期契约 | 插件目录、签名、摘要、安装/升级/卸载/中断恢复与契约冲突检查闭环 |
| 供应链 | Go module 校验与漏洞扫描 | Maven/Gradle 依赖审计与 SBOM | 制品构建与依赖锁定 | MIT 许可证、NOTICE、composer.lock 许可证准入、`composer audit --locked` 零漏洞 |
| 安全基线 | 中间件、鉴权、限流、CSRF/SSRF 防护 | Spring Security 体系化 | 响应头、CORS、密钥管理成熟 | 登录、会话、越权、注入、XSS、脱敏、隔离、审计、防爆破、错误不泄露全量复查 |
| 测试诚信 | 集成测试用真实依赖 | Testcontainers 真实数据库 | 原生/事件循环测试不造假 | 集成测试 0 假替身、0 静默跳过；豁免只减不增并最终清零 |
| 性能韧性 | 高压吞吐、超时、熔断 | 连接池、bulkhead、弹性生态 | 非阻塞、高并发、低内存 | 真实双库压测、故障演练、内存浸泡、平滑重启门禁化 |

## 二、机器核验红线

`check-high-standard.php` 输出 JSON 与 Markdown。任何“必过”项失败，脚本退出码为 2。

| 编号 | 必过红线 | 机器核验口径 | 失败含义 |
| --- | --- | --- | --- |
| H1 | 常驻内存无状态污染 | `RuntimeGuardMiddleware` 全局挂载；`ResidentStateRule` 进 PHPStan；`server/src` 无函数内 `static $` 状态 | worker 可能把上一请求状态带给下一请求，禁止发版 |
| H2 | 双库迁移一致性与封存 | `0001-0007` PostgreSQL/MySQL 两套 SHA-256 锁定；版本集合一致；同名迁移触达表一致；0004 起有 down 文件 | 任一历史迁移被改动或双库漂移，禁止发版 |
| H3 | 雪花 ID 与自增表边界 | 雪花发号器、运行挂载与节点配置齐备；登录日志、审计日志、任务运行、计划运行、会话等高增长表不得用数据库自增 | 高增长表仍有自增热点或编号方案未落地，禁止发版 |
| H4 | 插件清单与生命周期契约 | `catalog.json` 字段、唯一性、摘要格式完整；`PackageExecutor` 有安装/升级/卸载/中断恢复、摘要与签名验证链 | 插件供应链或生命周期不可信，禁止发版 |
| H5 | MIT 与第三方许可证合规 | 根 LICENSE 保留 MIT 与 saithink 双版权；NOTICE 存在；`composer.lock` 许可证均在准入名单；LGPL 组件必须在制品中保留原始许可证文本 | 许可证据链不完整，禁止发版 |
| H6 | 无硬编码凭据与默认弱口令 | 生产后端/前端源码和配置不得出现默认弱口令、占位密钥，不得关闭 TLS 校验 | 存在凭据或传输校验红线，禁止发版 |
| H7 | 测试防造假 | 集成测试与本安全套件中 `markTestSkipped` / `markTestIncomplete` / PHPUnit 替身 / Fake、Stub、InMemory 替身计数必须为 0 | 测试结论不可信，禁止发版 |

## 三、独立安全红线复查

`tests/release-gate/SecurityChecklistTest.php` 覆盖以下安全项：

1. 登录认证；
2. 会话隔离；
3. 权限越权防护；
4. CSRF 防护；
5. SSRF 防护；
6. SQL 注入防护；
7. XSS 防护；
8. 敏感字段脱敏；
9. 多组织隔离；
10. 审计日志防篡改；
11. 管理后台与 SandIAM 账号体系硬隔离；
12. 限流防爆破；
13. 错误响应不泄露堆栈。

矩阵只有两种状态：

- **已落地实测通过**：当前 `main` 已有生产实现，并且 `SecurityChecklistTest::PROOF_METHODS` 指向的专用证明测试真实执行通过；
- **待前置 PR 合入后自动激活**：契约、端点、插件或运行环境尚未进入 `main`，或能力虽已出现但专用证明测试尚未补齐；报告写明缺口和激活条件。

pending 不是 pass。`run-all.sh` 汇总时，只要矩阵仍有 pending，独立安全清单这一关就是“待激活”，不能发版。

## 四、发版四道关

| 关卡 | 通过标准 | 当前自动化入口 |
| --- | --- | --- |
| 1. 高标准成熟框架清单 | H1-H7 全部 PASS，无空项 | `php tools/release-gate/check-high-standard.php` |
| 2. 安全稳定审计闭环 | `composer audit --locked` 零漏洞；测试完整性、命名检查、合并前快门禁全过 | `composer audit --locked`、`php tools/check-test-integrity.php`、`python3 tools/naming_check.py code`、`bash tools/pre-merge.sh --fast` |
| 3. 真实双库压测与故障演练 | PostgreSQL/MySQL 真实压测、故障演练、内存浸泡和平滑重启全过 | `php tools/perf/gate.php`（待压测 PR 合入 `main` 后自动激活） |
| 4. 独立安全清单复查 | 安全矩阵全部 active 且 PHPUnit 实测通过 | `cd server && vendor/bin/phpunit --bootstrap tests/bootstrap.php ../tests/release-gate/SecurityChecklistTest.php` |

一键入口：

```bash
bash tools/release-gate/run-all.sh
```

入口会依次实跑各项检查，生成：

- `docs/release/high-standard-report.json`
- `docs/release/high-standard-report.md`
- `docs/release/security-checklist-matrix.json`
- `docs/release/latest-gate-report.md`

只要任一关未通过或待激活，入口退出非零。这个结果是“不能发版”的客观信号，不代表脚本本身失效。

## 五、复查纪律

- 不修核心业务代码来“迁就”门禁；发现红线缺口应先开专门修复 PR。
- 不删除、改名或改写 `0001-0007` 封存迁移；哈希变化一律视为事故信号。
- 不用注释、跳过测试、假替身、空实现或写死结果制造通过。
- 新增依赖先看许可证和 `composer audit --locked`；lockfile 变更必须能解释每个包为什么变。
- 压测与故障演练只认真实数据库、真实进程、真实流量；同机回环等环境限制必须写进报告，不能隐藏。
