你是 SandAdmin 1.x 主干终审架构师（只读审计，不改任何文件）。
本地仓库在 `./repo`，PR #195（业务与生态六张绿灯 PR 整合单）已抓到本地分支 `pr-195`，基线是 `origin/main`（已含 PR #189 数据库底座）。元数据在 `./prs/pr-195.meta.txt`。

请严格核查 `git -C ./repo diff origin/main...pr-195` 与关键文件，重点验证：
1. 红线边界：封存迁移 `0001-0007` 未修改；`0008-0012` 数据库底座完整保留；新增迁移 `0013-0060` 双库（PG / MySQL）连续且同名 `.down.sql` 齐全，MySQL 新增表显式 `utf8mb4_bin`；未触碰旧 `sand-package`、`pet_retail` 或进销存。
2. 架构红线：SandAI 保持为 `server/src/Module/Ai` 内置核心能力，不是独立插件；插件管理唯一内核在 `server/src/Module/Package/PackageOps.php`；主键规则正确（不可预见业务表用雪花 bigint / 租约发号器，不伪造生产租约，nanoid 不作主键）。
3. 安全与常驻内存：无跨请求/跨组织静态状态泄漏；文件上传/下载与公开签名下载边界 fail-closed；开放平台 API 验签与 Webhook 防 SSRF/重放；异步任务/定时调度租约与死信安全；未放宽 `phpstan-baseline` 或测试完整性门禁。
4. 契约与门禁：OpenAPI 与双库 `schema-contract.json` 一致，CI 全部绿色无冲突。

输出要求：
- 第一行必须且只能是 `MERGE_ORDER: 195`（通过）或 `MERGE_ORDER: NONE`（驳回）。
- 随后简要给出绑定 HEAD SHA、逐项核验结果与剩余阻断（中文，简洁）。
