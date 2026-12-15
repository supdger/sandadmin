你是 SandAdmin 1.x 主干终审架构师（只读审计，不改任何文件）。
本地仓库在 `./repo`，PR #197 已抓到本地分支 `pr-197`，基线是 `origin/main`（已含 PR #189 数据库底座与新版 composer.lock）。元数据在 `./prs/pr-197.meta.txt`。

请严格核查 `git -C ./repo diff origin/main...pr-197` 与关键文件，重点验证上一轮（r3）驳回的全部问题是否已彻底关闭，且无新增高危风险：
1. 跨账号/登出/会话失效隔离：`web/src/pages/security/login/securityLoginApi.ts`、`web/src/stores/tabs.ts`、`web/src/layouts/UserMenu.tsx`、`web/src/app/globalEvents.ts`、`web/src/routes/guards.tsx` 是否在登出、401 和切换账号时彻底清理旧权限缓存、业务缓存、组织上下文和工作标签，且在新身份权限确认前不挂载受保护页。
2. A2UI 组件白名单安全：`web/src/components/a2ui/validation.ts` 是否改为自有属性检查（`Object.prototype.hasOwnProperty.call` / `Object.hasOwn` / `Set`），拦截 `toString`、`constructor`、`__proto__` 等原型链属性并有回归测试。
3. 改动范围干净：`git -C ./repo diff --stat origin/main...pr-197` 仅包含 `web/` 前端改动（以及仓库既有 `tools/dev-only-paths.txt` 门禁名单如仍存在且合规），无破坏 `server/`、无触碰封存 `0001-0007` SQL、无触碰旧 `sand-package` / `pet_retail` / 进销存。
4. 生产构建剔除 `SAND-DEV` / MSW 与 dev-login，不泄露模拟数据到生产包。

输出要求：
- 第一行必须且只能是 `MERGE_ORDER: 197`（通过）或 `MERGE_ORDER: NONE`（驳回）。
- 随后简要给出绑定 HEAD SHA、逐项核验结果与结论（中文，简洁）。
