# 前端统一整合 PR #197 Astra 6.3 终审与审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

## PR #197 终审裁决

- **HEAD** `9cd109a58f744c059a883e7819a87ad57887d9c9`
- **基线** `fc085b52313171b4d633d0f0e27797ec7647c515`
- **分支** `feat/web-unified-1208`
- **裁决** **REJECT**

### 一、关键核验项

| 核验项 | 结果 | 证据 |
|---|---|---|
| 仅修改 `web/` | ❌ | PR 实际变更157个文件，其中156个属于 `web/`，另有 `tools/dev-only-paths.txt:84` |
| 后端及封存边界 | ✅ | 75个 `server/` 差异全部来自主线，PR 未修改后端、pet_retail、进销存、旧 sand-package 或封存 SQL |
| 生产构建剥离 | ✅ | `web/vite.config.ts:15–80`、`web/src/main.tsx:20–25`、`tools/build-release.sh:97–109` |
| A2UI 组件白名单 | ❌ | `web/src/components/a2ui/validation.ts:191–204,215–216` |
| 危险协议及 XSS 防护 | ✅ | `web/src/components/a2ui/A2uiRenderer.tsx:177–182,217–252`，仅允许 HTTP(S)，文本经 React 转义 |
| 角色成员只读 | ✅ | `web/src/pages/rbac/members/RoleMembersPage.tsx:28–83`，无成员增删操作 |
| 无权路由拦截 | ⚠️ | `web/src/routes/guards.tsx:61–87`，正常路径进入403，换账号存在旧权限缓存窗口 |
| 登出清缓存 | ❌ | `web/src/layouts/UserMenu.tsx:29–40`、`web/src/app/globalEvents.ts:29–36`，未完整清除工作标签状态 |
| 离线 Service Worker | ✅ | `web/src/main.tsx:30–32`，仅生产环境注册 |
| CI 与合并冲突 | ✅ | `prs/pr-197.meta.txt`，19/19 SUCCESS，OPEN、MERGEABLE，双方实际变更路径零交集 |

### 二、合并前必须修复

1. **P1 — 会话与权限缓存隔离不完整。**  
   `web/src/pages/security/login/securityLoginApi.ts:28–33` 换账号仅写入新令牌，可能沿用旧账号的权限、业务缓存和组织上下文。`web/src/stores/tabs.ts:24–46` 还会保留上一账号的访问标签。须统一处理登出、会话失效及身份切换，清除旧状态，等待新身份权限确认后再挂载受保护页面，补充跨账号回归测试。

2. **P2 — A2UI 白名单判定不严。**  
   `web/src/components/a2ui/validation.ts:191–204,215–216` 使用 `in` 判断普通对象成员，继承属性可能被误认作合法组件，导致 `.has()` 校验异常。须改为自有属性白名单判断，未知组件安全拒绝，补充异常卡片及危险协议独立测试。

3. **范围门禁 — 存在 `web/` 外修改。**  
   `tools/dev-only-paths.txt:84` 新增了 Vite 测试文件剥离规则，目的合理，但违反本轮限定。须将测试迁至现有剥离规则覆盖的 `web/src/` 路径并恢复清单，或明确批准该范围例外。

### 三、证据边界

本轮为只读 Git 源码及 CI 快照终审，未重新构建或运行浏览器测试。未证实存在服务端越权。未修改、提交、合并或部署。

**模型记录**：主 Agent `gpt-6.3-astra / high / openai`。子任务 `astra63medium__scope`、`astra63medium__build`、`astra63medium__cards` 请求及实录均为 `gpt-6.3-astra / medium`，`astra63high__access` 请求及实录均为 `gpt-6.3-astra / high`，provider 均为 `openai`。

=== AUDIT REPORT END ===
=== RUN COMPLETE ===
