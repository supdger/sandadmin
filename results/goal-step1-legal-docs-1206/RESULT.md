完成了 N-j/N6 的 DCO 贡献规则、MIT 口径与真实版本线 CHANGELOG，也完成了 N-n/N13 的个人信息合规初版。两项合开一张 ready PR：https://github.com/supdger/sandadmin/pull/166 ，没有合并。最终本地快档、文档命名词表检查和 GitHub merge-gates 都通过，reviewer 第一轮指出事实口径问题、返工后复审总结论 PASS。PR 上仍有一个 `dependency-audit` 重复检查结果因既有 `phpmailer/phpmailer` 新公开漏洞告警失败，另一次同工作流通过；这不是本次纯文档改动引入，但合并前需要单独分流。

## 交付物

- PR：<https://github.com/supdger/sandadmin/pull/166>（ready/open，未合并）
- 分支：`docs/step1-legal-compliance-1206`
- 最终提交：`9904b770fa58408ea0861f1cc108b11844074e03`
- 最终 diff 只含：
  - `A CONTRIBUTING.md`
  - `M CHANGELOG.md`
  - `A PRIVACY.md`

## N-j/N6：DCO、贡献指南、CHANGELOG

已完成：

- 新增 `CONTRIBUTING.md`：
  - 采用 Developer Certificate of Origin 1.1，不采用单独 CLA；
  - 写清每个提交必须 `git commit -s` 生成 `Signed-off-by`；
  - 放入 DCO 1.1 原文；
  - 写清 MIT inbound=outbound、第三方署名与 NOTICE 口径；
  - 写清分支、开发、测试、PR、评审、安全报告和变更记录要求。
- 重写 `CHANGELOG.md`：
  - 按 Keep a Changelog 通用结构组织 `[Unreleased]`、版本号、日期、Added/Changed/Fixed/Security/Removed 和比较链接；
  - 只使用真实版本线 `0.1.0-rc.1`、`0.1.0`、`0.1.1`、`0.2.0`、`0.2.1`、`0.2.2`、`0.2.3`、`0.2.4`；
  - 未编造 1.0 或未发布版本号；`[Unreleased]` 只作为后续登记区，不虚构条目。

## N-n/N13：个人信息合规文档

已新增 `PRIVACY.md`，按当前 `server/src`、`server/database/migrations` 与 `contract/openapi.yaml` 的真实实现写初版，覆盖：

- 后台账号与组织资料：`username`、`phone`、`nickname`、`email`、头像文件编号、部门/岗位/角色、账号状态、最近登录时间、创建/更新/删除操作人等；
- 口令安全数据：Argon2id 哈希、口令策略、必须改密标记、改密时间；
- 首次设置一次性口令表 `sand_system_bootstrap_credential`：只按“表结构已存在、1.x 链路未接通”说明；
- 会话表：令牌 SHA-256、IP、城市级 location、user_agent、设备名、过期与吊销；
- 登录失败限流：账号/设备/IP 的 SHA-256 摘要与计数，不存原文；
- 点选验证码表：只按“表结构已存在、1.x 链路未接通”说明；
- 登录日志表：`username_input` 会保存输入原文的设计口径，同时明确当前 1.x 登录写入链路未完整接通；
- 操作审计：操作人、对象、动作文本、改前/改后差异、IP/设备上下文；补清 CLI/system 审计可记录部署方指定操作人或操作系统用户名；
- 文件日志：JSON 行格式和 `context` 原样输出现状；
- 公告、通知、界面偏好、快捷入口、页面访问统计；
- 文件元数据、用户导出 CSV、后台任务、幂等响应快照、生命周期申请；
- 删除用户当前只是软删除、清部门、清部门负责人并吊销会话，不是完整注销闭环。

文档明确区分了已实现和未实现：

- 已实现：口令/会话令牌/限流主体哈希化，审计 `changes` 对凭据键和用户上下文姓名字段写前脱敏，任务 `payload` 凭据键拒绝检查，文件日志滚动留存清理，幂等记录同键读取时局部过期清理。
- 未实现或不得误认：接口响应对手机号/邮箱做通用掩码、普通落盘日志统一脱敏、任务 `result` 凭据键检查、库表到期清理任务、导出文件自动删除、用户删除后的匿名化/硬删除/级联清理、个人信息主体请求处理流程、插件个人信息强制登记。
- 会话 Cookie 的 HttpOnly/Secure/SameSite=Lax 只按读取侧和设计常量说明；当前没有找到 1.x 写 `Set-Cookie` 登录链，改密链路会把新令牌放在响应 `data.token` 返回，因此没有把 Cookie 属性写成已强制实施。

## 验证证据

- 免费模型核对：开工前已在 `~/agent-work/assistant/models.txt` 核对 `swe-2-1-high` 标为 Free；全程未使用收费模型、ChatGPT CLI 或 Antigravity。
- 文档命名词表：最终 HEAD 上
  `git diff -U0 origin/main...HEAD | python3 tools/naming_check.py terms tools/naming-terms.tsv --allow naming-allow.txt --diff -`
  exit 0。
- 文档注释/命名 notes 检查：最终 HEAD 上
  `git diff -U0 origin/main...HEAD | python3 tools/naming_check.py notes --diff -`
  exit 0。
- 本地快档：最终 HEAD 上 `PHPRC=/tmp/sandadmin-php-ini tools/pre-merge.sh --fast` 通过，结尾“全部门禁通过”；PHPUnit unit `OK (1303 tests, 9432 assertions)`。该 PHPRC 只在仓库外临时把本机 PHP CLI `memory_limit` 从 128M 调到 512M，不改仓库配置。
- GitHub Actions：最终 HEAD `9904b77` 的两套 merge-gates 检查均通过，包括快档、phpunit、phpstan、security-regression、PostgreSQL 15/17 集成、MySQL 8.4 集成。
- `dependency-audit`：同一 HEAD 出现一个 pass 和一个 fail；失败原因是 `phpmailer/phpmailer` 新公开 advisories。未改 lockfile/依赖，且本任务边界只许改文档。
- 工作区最终干净；最终 diff 经核对只有 `CHANGELOG.md`、`CONTRIBUTING.md`、`PRIVACY.md` 三个文档。

## reviewer 结论

reviewer 第一轮结论 REJECT，指出五处事实口径问题：任务 `result` 没有凭据键拒绝检查、Cookie 安全属性不能写成契约强制事实、验证码链路未接通、遗漏 `sand_system_bootstrap_credential`、审计 `actor_name` 的 system/CLI 来源不完整。已逐项返工并推送 `9904b77`。

reviewer 复审结论：范围 PASS、DCO/贡献指南 PASS、CHANGELOG PASS、PRIVACY PASS、验证证据 PASS，总结论 **PASS**。

## 边界确认

- 只改文档；未改业务代码、配置实现、迁移、契约或 lockfile。
- 未建数据库。
- 未触碰 PR #95/#121/#147/#148/#149 的路径。
- 未触碰 pet_retail 和进销存。
- 未 force push，未使用 `--no-verify`，未合并 PR。
- 未使用除本目录 reviewer 外的任何子代理。

## 后续注意

- `dependency-audit` 的 PHPMailer advisories 是独立依赖问题，合并前需要按仓库依赖流程分流或修复；本次未越界改 lockfile。
- `PRIVACY.md` 是“当前实现初版”，后续实现登录/验证码/首次设置链路、库表清理、统一脱敏、注销匿名化或导出文件自动删除时，必须同步更新，避免文档过期。

## 待申请收费模型

无。本任务没有因模型能力缺口而需要申请收费模型的环节。

=== RUN COMPLETE ===
