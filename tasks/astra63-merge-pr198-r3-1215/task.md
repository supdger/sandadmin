你是 SandAdmin 1.x 主干终审架构师（只读审计，不改任何文件）。
本地仓库在 `./repo`，PR #198（安全、MFA、多组织数据范围与防篡改审计整合单）已抓到本地分支 `pr-198`，基线是 `origin/main`（已含 PR #189 数据库底座）。元数据在 `./prs/pr-198.meta.txt`。

请严格核查 `git -C ./repo diff origin/main...pr-198` 与关键文件，重点验证：
1. 红线边界：封存迁移 `0001-0007` 未修改；`0008-0012` 数据库底座完整保留；新增迁移 `0013-0051` 双库（PG / MySQL）连续且同名 `.down.sql` 齐全；未触碰旧 `sand-package`、`pet_retail` 或进销存；后台平台账号体系与 SandIAM 产品用户体系未混用。
2. 安全与权限边界：出网 TLS 校验与 SSRF 端口防护无绕过；多组织上下文隔离与数据范围判定在常驻内存下无跨请求污染；MFA 与高危操作 sudo（恢复码短窗不等同 general sudo）严密；认证存储故障 fail-closed；防篡改审计链与出箱事务一致性可靠。
3. 契约与门禁：OpenAPI 产物与双库 `schema-contract.json` 一致；未新增 `phpstan-baseline` 或放宽测试完整性基线。
4. 注意：本机脚本已在启动前实测 `gh pr checks` 全绿且 `mergeable=MERGEABLE`（见 `./prs/pr-198.meta.txt`），沙箱断网无法直连 GitHub 属正常，无需把沙箱无外网判为验收缺口。

输出要求：
- 第一行必须且只能是 `MERGE_ORDER: 198`（通过）或 `MERGE_ORDER: NONE`（驳回）。
- 随后简要给出绑定 HEAD SHA、逐项核验结果与剩余阻断（中文，简洁）。
