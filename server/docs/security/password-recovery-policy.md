# 找回密码与密码定期更换

适用范围：SandAdmin 1.x 平台后台账号；SandIAM 产品用户不属于本链路。

## 数据契约

增量迁移 `0012_add_password_recovery_policy` 同时提供 PostgreSQL 15+ 与 MySQL 8.4+ 两份脚本及测试库回退脚本。新增三张表：

- `sand_system_recovery_ticket`：找回票据。邮件高熵令牌只存 SHA-256 十六进制摘要；短信 6 位验证码只存 Argon2id 摘要，验过后才签发高熵票据。15 分钟有效；`used_time` 原子核销；`revoked_time` 表示被新申请替换、错试锁定或重置成功后作废。明文只出现在邮件或短信正文。
- `sand_system_recovery_outbox`：找回申请与投递共用的持久加密出箱。`ticket_id` 为空表示待解析的加密申请，非空表示某张票据的投递行；联系方式、验证码与票据明文只放在 sodium 加密信封里，状态、重试次数、下次重试时间和发送时间都有上界。
- `sand_system_password_history`：历史密码的 Argon2id 摘要。只用于改密防复用，不存明文。

既有 `sand_system_user.password_changed_time` 是密码最后修改时间，对应需求里的 `password_changed_at` 语义；仓库统一时间列命名是 `*_time`，不再重复加同义列。`must_change_reason` 增加 `expired`，表示定期更换到期。

## 找回密码链路

公开接口位于 `/api/admin/v1/auth/recovery/`：

1. `GET capability` 只返回已配置渠道。
2. `POST email-links` 申请邮件链接；`POST sms-codes` 申请短信验证码。账号存在、账号不存在、未绑定对应联系方式、投递失败，成功受理时响应 shape、message 都一致，不能用响应判断账号是否存在；申请接口不查账号、不生成票据、不直连 SMTP/短信网关，只做与账号无关的固定校验和加密申请写入。专用 `recovery_delivery` 进程异步解析申请、查找账号、生成票据并投递，账号分支时间差不回到 HTTP 响应；SMTP/短信网关的阻塞网络 I/O 也只发生在该进程。公开找回端点走共享 IP 桶以及 10 次/IP/分钟、20 次/账号/小时的独立 recovery 敏感桶。
3. `POST verifications` 只校验不核销。邮件流程用 `token` 校验；短信流程用 `account+code` 校验，首次验过后服务端把验证码原子换成高熵票据并把明文返回给当前请求；票据只存摘要，验证码不能重复换票，响应丢失时只能重新申请短信。验证码错试 5 次后该次找回票据作废。
4. `POST password` 校验并原子核销高熵票据，更新密码，记录历史摘要，吊销该账号全部旧会话并写入不含敏感值的审计行；响应不签发新会话，用户必须重新登录。

`second_factor` 请求对象和 `Sandadmin\Module\Auth\RecoverySecondFactor` 是双因素校验关口。`DatabaseRecoveryFactor` 在 MFA 结构就绪后校验已绑定账号的真实 TOTP 或一次性恢复码；强制绑定但尚未绑定的账号不能自助绕过，只能走管理员代人重置这一受控人工恢复通道。MFA 结构未安装的过渡环境保持找回可用。

邮件链接把令牌放在 URL fragment（`#token=...`），浏览器不会把 fragment 发给后端或写入服务端访问日志；前端落地页读取后立即清理地址栏。短信流程不走 URL，票据只保存在当前页面内存。令牌、密码、验证码不得进入日志、分析工具或无关响应体。

## 定期更换与历史防复用

设置每次从 `sand_system_setting` 现读，不在 Workerman 常驻进程内缓存，避免跨请求状态泄漏：

| key | 默认值 | 含义 |
| --- | ---: | --- |
| `security.password_rotation_enabled` | `false` | 密码定期更换开关，默认关 |
| `security.password_expire_days` | `90` | 超过多少天视为过期，允许 1–3650 |
| `security.password_history_count` | `5` | 禁止复用并保留最近多少次密码摘要，0 表示不启用且清空历史，最多 50 |

过期不踢掉当前会话，也不另开页面状态机：同步为既有 `must_change_password=true`、`must_change_reason=expired`，用户走现有强制改密通道；关闭开关或放宽天数后，只解除 `expired` 造成的强制标记，不动临时密码等其他原因。`/me` 与 `/auth/password-policy` 进入时同步该状态；数据库会话认证器也在认证时同步，供完整登录链接入后复用。

改密、管理员重置和找回重置都会把新 Argon2id 摘要写入历史表，并按当前保留数量裁剪。历史校验使用 `password_verify`，不比较明文。含口令或令牌的请求正文统一走 `RequestBody` 解析，绕开 Workerman `post()` 的进程内原文缓存。

启用任一找回通道前必须配置 `SAND_RECOVERY_QUEUE_KEY`（base64 编码的 32 字节），PHP 运行时需要带 sodium 扩展。HTTP worker 只把加密申请写入有界持久出箱，库里不出现联系方式、验证码或重置票据明文；`recovery_delivery` 进程固定周期小批量先解析申请、再投递票据信封，进程重启后把超时 `sending` 行收回 `pending` 继续重试。缺少或写错密钥时找回通道按未配置隐藏，避免明文降级。

## 投递配置

邮件通道需要 `SAND_RECOVERY_SMTP_HOST`、`SAND_RECOVERY_EMAIL_FROM` 和 `SAND_SITE_ORIGIN`。生产站点地址必须是 `https://`；回环 `http://localhost` / `http://127.0.0.1` 只供本机开发。SMTP 密码只能来自部署环境变量，不写入仓库、数据库或日志。

短信通道是通用 HTTPS 网关：`SAND_RECOVERY_SMS_ENDPOINT` 接收 POST JSON `{phone, text}`，2xx 视为受理；可选 `SAND_RECOVERY_SMS_BEARER_TOKEN` 只进 Authorization 请求头。生产网关地址必须是 `https://`；不要把密钥写进网关 URL，避免随访问日志或错误输出泄漏。
