# 独立核心第 3 批 PR (#250/#273/#275/#277/#278) Sol 终审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

## PR #250 `a9a806db` · 退回返修

PostgreSQL 15、17 和 MySQL 8.4 的迁移与安全套件均通过。候选与当前 `main` 有实际三方冲突，与 #278 也在用户服务、角色服务及契约生成物上冲突。源码另有以下 P1。 [GitHub Actions](https://github.com/supdger/sandadmin/actions/runs/51033313735)

- `Http/OrgController.php:60–62、120–125` 与 `Module/Org/UserService.php:193–240、613`：通用编辑可以变更角色，但只检查用户编辑权限，且普通角色变更未检查 sudo。角色集合变化时统一执行角色分配权限和 sudo 校验。验收要求缺任一条件时，角色关系、授权版本和会话均不变，普通资料编辑仍可保存。
- `Module/Org/RoleService.php:350–365、418–510`：角色启停和权限保存缺少对目标角色当前权限及数据范围的完整校验。把现有角色、拟保存权限和受影响持有人的授权检查放在事务内。验收要求低权限管理员无法覆盖或停用超出自身权限或范围的角色。
- `Module/Org/RoleService.php:240–271`：批量替换允许绑定超管角色，却未同步 `is_super` 和 `is_admin`。禁止超管角色用于批量替换，或复用正式分配角色的事务。验收要求映射、用户标记、数据范围和会话状态一致。
- `admin-web/src/lib/adminClient.ts:210–211`、`admin-web/src/app/globalEvents.ts:15`：后台收到 `SUDO_REQUIRED` 后只有事件，缺少确认入口。接通二次验证和原操作重试，实际走通角色授权、角色分配、密码重置和用户导出。
- 将候选接到 `f362146d` 或更新的 `main`，从合成后的 `contract/openapi.yaml` 重新生成路由、权限和测试产物。验收要求三方合并无冲突，三版本数据库矩阵在合成候选上通过。

## PR #273 `f750453e` · 退回返修（仅合入门禁）

代码终审通过。`LoginPage.tsx:103–151` 的提交锁在请求前生效并在 `finally` 释放。`UsersPage.tsx:256–272、411–419` 清理旧筛选选择，并再次排除本人和超管。24 个变更文件均为前端页面和测试，未发现 P0/P1 或双库回归。与 #278 的七个交叠文件无文本冲突，三版本数据库检查已通过。 [GitHub Actions](https://github.com/supdger/sandadmin/actions/runs/50997563279)

最小补齐项为对最后一次提交取得有效审批。GitHub 当前仅有机器人 `COMMENTED`，未满足 `.agents/skills/sandadmin1x-ai-loop/references/delivery-loop.md:99–107` 的审批门禁。审批齐备且候选提交及检查结果保持一致后，可单独合入。 [PR 审查记录](https://github.com/supdger/sandadmin/pull/273)

## PR #275 `3d45470` · 退回返修

- **P1 存量字典被混写，或初始化在两种数据库上整体回滚。** `Module/Auth/AdminInitializer.php:37–49、374–422` 在识别已有超管之前补种，并按编码或中文名称命中字典组。它会往同名异码的自建组插入系统项，也可能插入第二个默认项，触发 PostgreSQL 基线 `0001_baseline_1_0_0.sql:346–347` 和 MySQL 基线同名文件 `:369–370` 的唯一约束。
- 最小返修是在 `AdminInitializer.php:374–423` 按稳定编码和系统归属识别可补种的组，保留自建组和已有默认项。修正 `AdminInitializerTest.php:139–159` 对混写的正向断言，在 `InitialAdminIntegrationTest.php:70–92` 补存量场景。验收要求三版本上首次安装种子齐全，重复初始化成功，既有字典、默认项和角色授权保持原值。

## PR #277 `5ce488c` · 退回返修

- **P1 私有附件可绕开下载鉴权。** 新手册 `docs/deploy-production.md:254–259` 要求直接复制模板。`docs/deploy/nginx-sandadmin.conf:61–71` 和 `docs/deploy/baota-sandadmin.conf:39–48` 会静态发布整个 `runtime/files`，绕过 `FileHttp.php:193–204` 的权限检查。移除默认直出，公开文件使用隔离目录或鉴权后的内部转发。验收要求匿名和无权访问被拒，授权下载正常。
- **P1 Docker 生产启动及 MySQL 首装未闭环。** `docker-compose.prod.yml:87–91` 缺发号见证所需的只读凭据挂载，手册 `:194–204、371–377` 却要求启用该生产配置。同一编排 `:164–178` 强制 MySQL TLS，手册 `:94、284` 已确认初始管理员创建失败。补齐见证凭据挂载并实测生产就绪与发号。MySQL 生产首装入口须在能全程保持 `verify-full` 并从空库走到管理员登录后启用。
- **P1 持久日志缺容量保护。** `docker-compose.prod.yml:8–12、87–91` 的限额覆盖容器标准输出，`server/config/server.php:24–25` 和 `server/config/log.php:29–36、54–60` 仍写持久文件。`docs/deploy/logrotate-sandadmin.conf:9–17` 只在调度检查时触发轮转。为持久文件补容量保护，验收持续高输出下占用有界，应用及数据库仍能正常写入。

## PR #278 `2042819` · 退回返修

- **P1 用户和角色写入口仍有授权缺口。** `Module/Org/UserService.php:130–138、164–185、533–554` 校验角色引用和启用状态，缺目标范围、可授予权限和高危操作校验。`Module/Org/RoleService.php:209–230、625–645` 的角色替换仅检查新角色已启用，且只重算 `is_admin`。与 #250 的安全修复显式合成。验收要求越界写入被拒，合法替换后角色映射、两个管理员标记和会话一致。
- **P1 登录日志的筛选结果泄露被掩码的信息。** `Module/Audit/AuditLogQueryService.php:41–43、58–71、275–286` 按原始账号筛选并返回精确计数，最后才掩码。`useLogQueryState.ts:31–55` 还会把搜索词保留在地址栏。让普通日志读者的匹配和计数只取决于可见字段，移除敏感词的地址栏持久化。验收覆盖三版本数据库上的响应、计数及 HTTP 401/403。
- **P1 并发移动和删除可能留下孤儿菜单。** `Module/Menu/MenuService.php:221–232、239–280` 在共用锁之外检查子项、父级和版本。统一结构写入的事务锁，在锁内重读版本和父级。验收要求同版本并发写入只成功一次，两库的交错移动与删除均不产生孤儿或错误排序。

本轮固定基线为 `origin/main` `f362146d`。五组 `git diff --check`、112 个变更 PHP 文件及两个部署脚本的语法检查均通过。数据库运行依据对应候选的 GitHub Actions，本地未重跑数据库、部署或浏览器验收。`./repo` 保持干净，无提交、合并或部署。

主 Agent 实际为 `gpt-6.2-sol / high / openai`。六个子任务 `solhigh__pr250`、`solhigh__pr273`、`solhigh__pr275`、`solhigh__pr277`、`solhigh__pr278`、`solhigh__merge` 均请求继承父配置，实际记录均为 `gpt-6.2-sol / high / openai`。
=== RUN COMPLETE ===
