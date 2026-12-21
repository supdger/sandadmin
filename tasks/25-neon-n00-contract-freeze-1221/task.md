# 施工包 N00：1.x 插件全生命周期与核心剥离全局契约冻结（Neon 核心开发）

> 已获老板批准（INBOX-26：按默认拍板 D01–D05 并批准 Neon 执行 N00）。
> 严禁调用任何子代理；严禁擅自启 Docker/独立 MySQL/PG 容器；交付前必须跑通门禁并清理临时产物。

## 权威设计依据
请先完整阅读同级目录上级 `../design_contract.md`（即 Astra 6.3 独立深审定案，特别是 `P0-01` 至 `P0-17`、`N00` 章节及第 22 节老板已拍板的 `D01–D05`）：
- **D01**：采用方案 C，冻结宿主旧 AI 迁移 `0015–0040` 不复用，宿主从 `0041` 续编，历史老实例由独立接管工具处理。
- **D02**：插件源码沿用 `src/`、`plugin-web/<app>/`，发行 ZIP 用 `plugin/<app>/` 载荷，命名空间沿用 `plugin\...`。
- **D03**：插件卸载永远保留业务数据，1.0 不开放网页删表清理，仅保留离线维护流程。
- **D04**：1.0 完成 `KernelPaths` 统一路径与本地交付，取得真实 Packagist 发布授权后再做 `vendor/` 安装验收（严禁未发包内核进 `vendor/`）。
- **D05**：四道关验收标尺与 28 包拆解契约以 `design_contract.md` 为准。

## N00 独占交付范围（零文件冲突红线）
严格遵守 `N00` 的共享契约边界：
1. `contract/openapi.yaml`
2. `contract/api-conventions.md`
3. `server/plugin/sandadmin/contract/kernel-api-surface.json`（新建或完善）
4. 如仓内门禁（如 `contract-build --check` 或 OpenAPI 校验测试）要求同步更新配套契约校验/文档元数据，仅做最小必要同步；**严禁**提前修改 `N01–N12` 的运行时业务代码，**严禁**提前删除现有 AI 运行契约（现有能力与目标能力明确标注区分，最终 AI 契约删除留给集成阶段 `N10/N11`）。

## 必须冻结的 8 项核心契约内容
1. **生命周期动作、状态与错误码**：完整定义 `installed` / `enabled` / `disabled` / `failed` / `recovering` / `uninstalled` 等状态机契约、状态迁移表、启停接口（`/api/admin/v1/plugins/{app}/enable`、`disable`）、申请单状态、幂等键与全部标准错误码。
2. **插件运行清单与发现契约**：后端运行期下发的启用插件清单 DTO（供前端运行期即时控制菜单、路由、扩展位与可见性，停用立即失效不靠 5s TTL）。
3. **网页通道二次验证（sudo）契约**：统一网页与 CLI 通道的申请/确认契约，明确 1.0 不开放网页 `purge_data` 删表。
4. **插件 `manifest.json` 完整结构契约**：沿用 `databases` 字段并补齐版本下限、PG 扩展声明、迁移命名空间声明、对象所有权规则（禁止插件自报前缀取得删表权）、前端入口、权限与菜单声明。
5. **路由、权限、错误码及扩展点命名规范**：明确业务插件命名空间保留字禁止清单与跨插件冲突规则。
6. **运行时版本及不可变 `assembly` 装配代次协议**：定义 `server/config/plugin/sandadmin/assembly/` 不可变装配产物、版本代次与哈希校验契约。
7. **历史迁移接管契约（D01）**：冻结 `0015–0040`、宿主从 `0041` 续编、PG/MySQL 老实例接管与核验契约。
8. **公开内核 API 面（`kernel-api-surface.json`）与兼容策略**：明确分级公开内核接口（避免插件直接依赖内部实现类）及开发期 CRUD MCP 自动剔除契约。

## 验收与提交要求
1. 跑通仓内快速门禁（如 `bash tools/pre-merge.sh --fast` 或等效 OpenAPI/契约检查、PHPUnit/PHPStan 中与契约相关的测试），确保全部绿色无回归。
2. 提交到分支 `feat/1x-n00-plugin-lifecycle-contract-freeze-1221` 并推送到 `origin`。
3. 使用 `gh pr create --base main --head feat/1x-n00-plugin-lifecycle-contract-freeze-1221` 创建 PR，标题为 `feat(contract): 冻结 N00 插件全生命周期与核心剥离全局契约`。
4. 在输出末尾给出：PR 链接、修改文件列表、每项冻结契约核对结果及门禁实跑结果。
