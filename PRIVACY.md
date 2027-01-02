# 个人信息处理说明（框架初版）

本文按当前仓库真实实现说明 SandAdmin 1.x 框架默认会采集、存储哪些后台用户
个人信息，数据放在哪里，现有脱敏、审计、删除和清理能力到什么程度。它不是
面向最终用户的隐私政策模板，也不替代部署方自己的法律评估；部署方通常才是
决定处理目的和方式的责任主体。

本文只覆盖本仓库宿主框架。业务插件、二次开发页面、反向代理、监控平台、备份
系统和部署方自行接入的日志平台，都可能新增个人信息处理面，应由对应插件或
部署文档单独说明。

## 1. 角色与数据流向

- SandAdmin 是自部署后台框架。框架维护方不因为安装、登录或日常管理而天然
  接触部署实例里的后台用户数据。
- 默认个人数据主要保存在部署方自己的数据库、文件存储目录和本机日志目录。
- 当前 `server/plugin/sandadmin/src` 与 `contract/` 中未发现把下列个人字段默认上报给项目
  维护方的接口。插件市场、系统更新或第三方插件的出网对象由部署方配置和
  选择，部署方应单独评估网络出口、访问日志和插件数据处理行为。
- 框架内核不采集身份证号、人脸/指纹等生物识别信息、精确地理位置、银行卡号。
  当前只有 IP 地址和「到城市」的位置字段设计，不存街道地址或精确坐标。

## 2. 默认采集与存储清单

### 2.1 后台账号与组织资料

| 数据 | 当前真实字段 | 存储位置 | 说明 |
| --- | --- | --- | --- |
| 登录账号 | `username` | `sand_system_user` | 可空；空时用手机号登录。 |
| 手机号 | `phone` | `sand_system_user` | 必填，11 位手机号，同时可作登录账号。 |
| 姓名/昵称 | `nickname` | `sand_system_user` | 必填；库注释按“姓名”使用，是否填真实姓名由部署方决定。 |
| 邮箱 | `email` | `sand_system_user` | 可空。 |
| 头像 | `avatar_file_id` | `sand_system_user`、`sand_system_file` | 存文件编号；头像内容落在文件存储。 |
| 部门、岗位、角色 | `dept_id`、`post_id`、`sand_system_user_role` | 组织表与关联表 | 用于后台组织与权限。 |
| 账号状态与权限标记 | `status`、`is_super`、`is_admin`、`authz_version` | `sand_system_user` | 不直接标识自然人的敏感身份，但可反映内部权限。 |
| 最近登录时间 | `last_login_time` | `sand_system_user` | 当前接口会返回给有用户管理权限或本人接口的调用方。 |
| 创建/更新/删除时间与操作人 | `create_time`、`update_time`、`delete_time`、`created_by`、`updated_by` | 多张内核表 | 用于审计与软删除。 |
| 部门联系电话 | `phone` | `sand_system_dept` | 是部门联系电话，不是个人手机号字段；部署方仍应避免填入个人手机号，除非确有管理必要。 |

口令不明文落库：`sand_system_user.password_hash` 使用 PHP `PASSWORD_ARGON2ID`
生成哈希；修改密码接口只在内存中校验明文。口令策略、是否必须改密、改密时间
存 `password_policy_tier`、`must_change_password`、`must_change_reason`、
`password_changed_time`。这些信息不是口令本身，但仍是账号安全状态数据。

`sand_system_bootstrap_credential` 表结构也已存在，设计用于首次设置向导的
一次性口令：`user_id` 关联账号，`secret_hash` 存 Argon2id 哈希，另存失败次数、
过期、使用、吊销与创建时间；明文设计上只在终端显示一次、不落库。当前
`server/plugin/sandadmin/src` 与 `contract/openapi.yaml` 未见该表的 1.x 写入或验证链路，本文按
未接通表结构说明，不把它当作已运行采集能力。

### 2.2 登录会话、限流与验证码

| 数据 | 当前真实字段 | 存储位置 | 说明 |
| --- | --- | --- | --- |
| 会话令牌 | `sand_system_session.token_hash` | 数据库 | 只存随机令牌的 SHA-256 十六进制，不存令牌原文。当前认证读取侧从 `sandadmin_session` Cookie 取令牌；`SessionCookie` 常量和注释要求写入方使用 HttpOnly、Secure、SameSite=Lax、Path=/，但 `server/plugin/sandadmin/src` 尚未找到写 `Set-Cookie` 的 1.x 登录链路。当前修改密码路径把新令牌放在响应 `data.token` 返回，因此 Cookie 安全属性不能当成已强制实施。 |
| 会话设备与网络 | `ip`、`location`、`user_agent`、`device_label` | `sand_system_session` | `location` 只设计到城市；当前改密签发会话路径实际写入 `ip` 与截断后的 `device_label`，`location`/`user_agent` 使用表默认值。 |
| 会话时间与吊销 | `create_time`、`last_active_time`、`expire_time`、`revoked_time`、`revoked_reason` | `sand_system_session` | 改密、重置密码、停用或删除用户时会吊销既有会话，但行不删除。 |
| 登录失败限流 | `subject_kind`、`subject_hash`、失败计数与时间 | `sand_system_auth_throttle` 或 Redis | 只存账号/设备/IP 的 SHA-256 摘要及计数，不存账号或 IP 原文；Redis 键也只存摘要。 |
| 点选验证码 | `answer_hash`、过期与使用时间 | `sand_system_captcha` | 表结构已存在，设计上只存答案 SHA-256、不存明文坐标；当前 `server/plugin/sandadmin/src` 没有该表写入/校验实现，`contract/openapi.yaml` 也没有 1.x 验证码端点（仅限流中间件预留相关路径），按未接通表结构看待。 |

`sand_system_login_log` 表结构已经存在，字段包括 `user_id`、
`username_input`、`succeeded`、`reason`、`ip`、`location`、`device_label`、
`user_agent`、`login_time`；其中 `username_input` 设计为保存登录输入原文，
包括可能输错或不存在的账号。当前 `server/plugin/sandadmin/src` 与 `contract/openapi.yaml`
尚未提供完整的 1.x 登录写入链路，本文不把它描述为已经接通完成的采集能力；
如后续接通或部署方启用旧链路，应按该表字段评估个人数据留存。

### 2.3 操作审计与运行日志

| 数据 | 当前真实字段 | 存储位置 | 说明 |
| --- | --- | --- | --- |
| 操作人 | `actor_type`、`actor_id`、`actor_name` | `sand_system_audit_log` | 后台用户操作的 `actor_name` 冗余保存姓名/昵称，用户删除后仍可读；系统/CLI 审计没有后台用户编号时，可记录部署方显式传入的操作人或操作系统用户名（如 `USER`/`USERNAME`），不是数据库账号或连接串。 |
| 操作对象与内容 | `module`、`action`、`action_text`、`target_type`、`target_id`、`target_label` | `sand_system_audit_log` | `action_text`、`target_label` 可能含用户姓名、公告标题等。 |
| 改前/改后差异 | `changes` | `sand_system_audit_log` | 写入前经 `AuditChangeRedactor` 处理，见第 3 节。 |
| 操作网络上下文 | `ip`、`location`、`device_label`、`request_id`、`create_time` | `sand_system_audit_log` | 用于追溯操作来源。 |
| 文件日志 | `time`、`level`、`channel`、`message`、`context`、`request_id`、`task_id` 等 | `server/runtime/logs/webman.log`、`security.log` | JSON 行格式。`context` 目前按调用方提供内容原样输出。 |

### 2.4 消息、偏好与使用行为

| 数据 | 当前真实字段 | 存储位置 | 说明 |
| --- | --- | --- | --- |
| 公告已读 | `announcement_id`、`user_id`、`read_time` | `sand_system_announcement_read` | 反映用户是否读过某公告。 |
| 个人消息 | `user_id`、`source_code`、`text`、`link`、`ref_type`、`ref_id`、`create_time`、`read_time` | `sand_system_notification` | `text` 是面向个人的一句站内消息，可能由宿主或插件写入并含对象名称。 |
| 界面偏好 | `theme`、`density`、`tabs_enabled`、`sider_open`、`locale`、`extra` | `sand_system_user_preference` | 跟账号走；`extra` 是零散界面偏好的 JSON。 |
| 工作台快捷入口 | `user_id`、`menu_key`、`sort` | `sand_system_user_shortcut` | 反映用户常用或手动选择的页面。 |
| 页面访问统计 | `user_id`、`menu_key`、`visit_date`、`visit_count` | `sand_system_page_visit_daily` | 按用户、页面、日期记录访问次数，用于自动快捷入口。 |
| 公告内容 | `title`、`content`、发布/过期时间、操作人 | `sand_system_announcement` | 标题和富文本正文由管理员填写，可能被人为写入个人信息；框架不假定其一定含个人信息。 |

### 2.5 文件、导出、任务与幂等记录

| 数据 | 当前真实字段 | 存储位置 | 说明 |
| --- | --- | --- | --- |
| 文件元数据 | `original_name`、类型、大小、SHA-256、`storage_key`、可见性、用途、`uploader_id`、时间 | `sand_system_file` | 文件内容默认在本机文件存储；`original_name` 与内容都可能含个人信息。 |
| 文件用途 | `subject_type`、`subject_id`、`label` | `sand_system_file_usage` | `label` 会写「公告《标题》」等使用方说明。 |
| 用户导出 | 导出 CSV 含姓名、手机、登录账号、部门、岗位、状态 | 本机文件存储 + `sand_system_file` | 当前导出文件名是 `用户列表.csv`，`purpose=export`、`visibility=private`，内容含明文手机号。 |
| 后台任务 | `type`、`payload`、`result`、`error_message`、`created_by`、`idempotency_key`、执行时间 | `sand_system_task_run` | `created_by` 是发起人；当前只有 `payload` 在投递前做口令、令牌、密钥类键拒绝检查，`result` 只校验可 JSON 编码和大小上限；二者都没有通用个人信息识别。 |
| 幂等记录 | `user_id`、`key`、`request_hash`、`response`、`create_time`、`expire_time` | `sand_system_idempotency_key` | `response` 是首次响应快照；若原响应含个人资料，快照也会含同样内容。 |
| 生命周期申请 | `requested_by`、`request_id`、目标插件/版本、错误信息 | `sand_system_lifecycle_request` | 记录哪位超级管理员发起安装、升级或卸载。 |

## 3. 脱敏与最小化现状

已实现：

1. 口令不明文落库，只存 Argon2id 哈希；已签发的会话令牌只存 SHA-256；
   登录限流主体只存 SHA-256 摘要。
2. 审计 `changes` 写入前经 `AuditChangeRedactor`：任何模块的口令、令牌、密钥、
   Cookie、Authorization 等凭据键替换为 `[已脱敏]`；仅用户对象上下文里的
   `nickname`、`name`、`email`、`phone` 改前/改后值替换为 `[已脱敏]`。
3. 任务 `payload` 在投递前对明显凭据键做拒绝写入检查。
4. 开发用 MCP 读取日志或命令输出时会做一层日志脱敏。

未实现或不得误认为已实现：

1. **业务接口响应不做手机号/邮箱通用掩码**：用户列表、详情、本人资料、用户导出
   目前按权限返回明文 `phone`/`email`。
2. **审计证据链不脱敏**：`actor_name`、`action_text`、`target_label`、`ip`、
   `device_label` 按当前审计口径保留可读信息。
3. **普通文件日志没有统一脱敏过滤器**：`JsonLogFormatter` 原样输出调用方
   `context`。开发 MCP 的脱敏只作用于 MCP 返回内容，不等于落盘前全量脱敏。
4. **任务 `result` 没有凭据键拒绝检查**：执行结果当前只校验 JSON 合法性和大小
   上限；任务处理器若把令牌、口令或个人信息放入 `result`，会随任务记录落库。
5. **历史审计数据不回写清洗**：脱敏规则落地前已经写入的明文差异不追溯改写。
6. **插件不受宿主字段级脱敏保证**：插件写入审计、通知、任务或自有表时，必须
   自行遵守最小化与脱敏要求。

## 4. 保留期限与清理现状

已实现：

- 文件日志按 `server/config/log.php` 的 `retention` 配置滚动清理：普通通道默认
  183 天，安全通道默认 184 天；`log_retention` 进程启动时和每 24 小时清理过期
  滚动文件。安全类低于 6 个自然月下限会拒绝启动。
- 幂等记录默认写 96 小时有效期；读取同一个 `user_id + key` 时，会删除该键已到期
  且创建满 72 小时的旧行。

表结构或注释中写有目标期限，但当前 `server/plugin/sandadmin/src` **尚未找到对应库表清理执行器**，
一律按待实现看待：

- `sand_system_login_log`：目标 180 天；
- `sand_system_audit_log`：目标 180 天；
- `sand_system_notification`：目标 90 天；
- `sand_system_page_visit_daily`：目标 35 天；
- `sand_system_schedule_run`：目标 180 天；
- `sand_system_auth_throttle` 过期行、`sand_system_captcha` 过期挑战；
- `sand_system_session` 过期或已吊销会话行；
- 幂等记录的全局过期清理（当前只有同键读取时的局部兜底，未访问的旧键可能滞留）。

文件清理也有限制：附件删除会先软删元数据并尽力删除本机对象；管理员点「清理」
（`POST /files/cleanup`）后，后台任务软删登记过用途、已无引用且上传超过 30 天的附件并删除
本机对象，同时补删此前已软删但没删掉的对象。该清理只由人工触发，不会定时运行；没有登记过
用途的附件不在清理范围内。用户导出文件没有已实现的到期自动删除能力。

## 5. 账号删除、注销与导出口径

当前只有管理员用户管理里的 `DELETE /api/admin/v1/users/{user_id}` 删除能力，
没有面向最终用户或后台用户的自助“注销账号”流程。

管理员删除用户时，当前实现是：

- `sand_system_user.delete_time` 写入删除时间，`dept_id` 置空；
- 该用户担任部门负责人的 `leader_id` 清空；
- 该用户未吊销会话写入 `revoked_time`，原因为 `user_deleted`；
- 写一条操作审计。

当前实现**不做**以下事情，不能把“删除用户”当成完整注销或删除权闭环：

- 不清空或匿名化 `username`、`phone`、`nickname`、`email`；
- 不硬删除用户行，不级联清理角色关联、偏好、快捷入口、页面访问、消息、已读记录；
- 不删除或匿名化审计日志里的 `actor_name`、操作文本、目标名称和 IP/设备上下文；
- 不删除该用户上传的文件、头像文件或已生成的用户导出 CSV；
- 不清理任务记录、幂等响应快照、生命周期申请里的发起人编号；
- 不提供个人信息副本导出、删除请求工单、匿名化或恢复审查流程。

因此，账号注销/删除清理能力仍是 **待实现**。在实现前，部署方如收到删除、
更正、导出或注销请求，只能由管理员结合数据库、文件存储、日志、备份和插件
数据做人工评估处理，并应自行记录处理依据。

## 6. 部署方最低注意事项

1. 只收集后台管理确有需要的信息；不要把 `nickname` 强制理解为法定真实姓名，
   也不要在部门电话、公告、文件名、通知文本里填入无关个人信息。
2. 按角色最小化用户管理、导出、附件、审计和插件安装权限；定期检查导出文件
   下载与共享范围。
3. 备份、数据库副本、日志采集、错误追踪和对象存储都包含上述个人数据副本，
   保留期限和删除请求不能只看在线库。
4. 插件上线前要求插件作者列清自有表、字段、日志、出网与删除口径；不要默认
   插件遵守本文。
5. 对公开部署或生产实例，另行准备面向用户的隐私政策、权限清单、数据保留
   与注销流程；本文只是框架现状说明。

## 7. 明确待实现清单

以下能力在本文版本对应源码中尚未完成，不得对外承诺已实现：

- 用户注销/删除后的匿名化、硬删除或分表级联清理设计；
- 审计、登录、通知、页面访问、会话、验证码、限流、定时任务执行记录等库表
  到期清理任务；
- 用户导出文件的到期自动删除；
- 幂等响应快照的全局过期清理与敏感内容最小化策略；
- 普通落盘日志的统一脱敏过滤器；
- 面向个人信息主体的查询、复制、更正、删除请求处理流程；
- 插件个人信息清单的强制登记与安装期提示。
