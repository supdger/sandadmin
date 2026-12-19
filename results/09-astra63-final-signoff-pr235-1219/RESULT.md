# Astra 6.3 终审放行报告（PR #235 -> main）

- 模型：gpt-6.3-astra (high, read-only) | RC=0 | 耗时=276s

# PR #235 合入前终审报告

**结论：阻断合入 main。** 候选提交仍包含完整律序业务插件，且存在两项安装安全风险。

## 一、审计基线

- 候选分支：`release/1x-sandai-ready-1219` → `f7dbc7cb`
- 目标分支：`main` → `2cec24d3`
- `git merge-base` 确认基线一致，候选领先 202 个提交。

本地远端跟踪引用缺失，依据 `.git/FETCH_HEAD` 中明确记录的分支及提交进行核验。联网查询未获批准，未确认远端是否已有更新。

## 二、五项硬条件

以下后端相对路径均以 `server/plugin/sandadmin/` 为根。

### 1. 零律序业务残留 ❌ 不通过

`git ls-tree -r --name-only f7dbc7cb server/plugin/lvxu` 返回 **18 个文件**。

| 残留位置 | 证据 |
|---|---|
| 后端业务插件 | `server/plugin/lvxu/manifest.json:2-8` |
| 案件业务服务 | `server/plugin/lvxu/app/service/CaseBookService.php` |
| 前端工作台 | `admin-web/src/pages/lvxu/LvxuWorkbenchPage.tsx` |
| 前端路由 | `admin-web/src/routes/modules/lvxu.tsx:9-11` |
| 菜单契约 | `server/plugin/lvxu/contract/openapi.yaml:8-16` |
| 权限注册 | `src/Contract/Generated/PermissionRegistry.php:36-37` |

**最小修复：** 移出律序插件及前端业务模块，清理菜单、路由、权限和业务文案，重新生成契约产物，保留中性测试夹具。

### 2. PR #221 Astra 三项 P0 ⚠️ 主链已合入

修复提交 `18e63b83` 已进入候选历史。

| 项目 | 核验结果 |
|---|---|
| P0-01 单机发号 | ✅ `StandaloneNodeCommand.php`、`IdGeneratorGuard.php:61-65,245-268`、`InstallEnvironment.php:103-141` 均有对应实现及限制 |
| P0-02 管理员初始化 | ⚠️ 两个 CLI 均复用 `AdminInitializer`，具备弱口令表、事务行锁及 super 绑定，但长度校验存在偏差 |
| P0-03 恢复一致性 | ✅ `IdGeneratorGuard.php:145-151`、`LegacyIdGuard.php:39-81`、`ReadinessChecker.php:57` 已联合恢复和判定 |

**最小修复：** `AdminInitializer.php:125` 和 `SetupService.php:743` 使用 `strlen()` 判断12位，实际计算字节数。应统一按字符数校验，补充多字节口令回归。

### 3. PR #233 Carbon 安装修复 ❌ 不通过

修复提交 `5b454fc5` 已合入。

已确认 `SpaFallback` 不再直接连接数据库、配置异常时拒绝重装、CLI 写入安装锁、安装写接口令牌与 IP 限流、禁止网页 TLS 路径、错误脱敏、显式站点地址及管理员初始化复用。

仍存在两项 **P1 阻断**：

| 问题 | 证据及最小修复 |
|---|---|
| 重配置静默更换密钥 | `SandInstallCommand.php:64-72`、`InstallEnvironment.php:45-47`、`SetupEnvironment.php:157-165`。`--reconfigure` 未传入已有配置，导致重新生成密钥。应增量合并并保留合法既有密钥。 |
| 公开状态接口仍直接连接数据库 | `SetupController.php:52-61`、`SetupService.php:146-150,490-521`。已有安装锁仍执行数据库探测，且未受安装令牌及限流保护。应优先依据完成锁返回，对必要探测增加访问控制与限流。 |

### 4. PR #223 Carbon SandAI 修复 ⚠️ 部分通过

修复提交 `6fa5c296` 已合入。

- ✅ `AiAdminController.php:297-411` 已按可用 Agent 授权范围过滤集合和检索，越界返回 403，检索包含脱敏及审计。
- ✅ `AiAdminController.php:490-504` 复用统一身份链，`DatabasePermissionProbe.php:55-74` 拦截强制改密账号。
- ✅ `OutboundAddressGate.php:213-259` 拦截相关 IPv6 映射地址。
- ✅ `CurlOutboundClient.php:125-128`、`SseUpstreamConnection.php:50-62,136,181-188` 落实公网明文 HTTP 限制、TLS 1.2+ 和缓冲擦除。

**剩余缺口：** `AiAdminController.php:297-314` 的集合列举直接返回 `toArray()`，未见统一脱敏及成功、拒绝审计。按本次统一验收要求，应补齐该路径。

### 5. 环境模板与目录铁律 ⚠️ 部分通过

- ✅ `server/.env.example:5-29` 仅包含部署环境、连接、端口、站点及密钥配置。
- ✅ `git ls-tree -r --name-only f7dbc7cb` 检索 `vendor/`，受跟踪文件为 **0**。
- ❌ 第三项已发现新增安全阻断风险，无法确认整体满足无 P0/P1 回归要求。

## 三、放行要求

合入前至少完成律序业务清退、重配置密钥保留、匿名数据库探测收敛、口令字符长度校验及集合脱敏审计，再针对最新提交复审。

本次仅进行了只读 Git 静态审计，未修改文件、未构建、未运行测试、未合并 PR。

模型记录：主 Agent 为 `gpt-6.3-astra / high / openai`。子任务 `astramedium__id`、`astramedium__setup`、`astramedium__ai`、`astramedium__release` 请求与实际记录均为 `gpt-6-astra / medium / openai`。

**VERDICT: BLOCK**
=== RUN COMPLETE ===
