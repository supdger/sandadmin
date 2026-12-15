# 交付包 1：sh-demo 端口改 8791 + sand-spatial 独立插件（founder 表 + 空间树底座 + 使用登记表 + 前后端 CRUD）

## 铁律（必须严格遵守）
1. 本任务仅允许使用免费模型 `swe-2-1-high`；**严禁调用任何收费模型或收费子代理**（严禁 Fable、Opus、Astra、Sol、Carbon、Neon、Fusion 等）。
2. 工作目录仅限 `/Users/code/htdocs/shenghai/sh-demo`；**严禁触碰 `pet_retail`、进销存，严禁修改 `/Users/code/htdocs/shenghai/brain6` 的任何文件**（仅可只读参考 `brain6` 的空间层级字段思路）。
3. 本任务只做后台 Web 端，不做前台、不做移动端、不做工作流、不做按节点范围授权、不做 3D 模型渲染（仅在结构上预留 3D 锚点扩展位）。
4. 前端写任何 Semi Design 组件前，**必须先调用本机官方 Semi MCP（`semi` / `@douyinfe/semi-mcp`）查组件写法**，并在 `RESULT.md` 中列出 Semi MCP 调用记录。
5. 数据库首版只声明并实跑 **MySQL 8.4**（`/Users/code/htdocs/shenghai/sh-demo/mysql8.4` 端口 `3307`，不使用 Docker Desktop），DDL 写法保持 PG/MySQL 双库兼容交集；新建空表的建表与索引合写在同一份迁移文件里（含对应 down 文件）。

## 第一步：将 sh-demo 中 SandAdmin 1.x 默认后端端口改为 8791
1. 检查 `/Users/code/htdocs/shenghai/sh-demo/sandadmin` 后端监听端口配置（如 `server/config/process.php`、`.env`、启动脚本）和前端 Vite 代理配置（`web/vite.config.*`、`.env*`），将默认后端端口统一从 `8787` 改为 **`8791`**（彻底避开 `brain6` 的 `8787`）。
2. 如 `sh-demo/sandadmin` 后端仍在占 `8787`，停止旧进程并用 `8791` 重启验证（严禁影响 `brain6` 的 `*:8787` 与 `3006` 进程）。

## 第二步：落地 `sand-spatial` 独立插件（包 1 范围）
参考 `/Users/supdger/agent-work/assistant/fable52-sand-spatial-oa-design-1215/fable_work/raw_fable.md`（若存在）以及以下**最新老板拍板与 Astra 6.3 审计必改项**（冲突时以下列规则为准）：

### 1. 数据模型与边界（必守）
- **不加 `org_id`**（单租户演示版）。
- **独立保留 `founder`（集团/甲方表，`spatial_founders`）**：承载集团/甲方主体档案（名称、编码、联系人、状态、备注）以及未来数字孪生大地图宏观坐标字段（`map_lng`、`map_lat`、`map_zoom`、`map_meta`）。
- **空间树从 `project`（项目/园区）作根节点**：
  - `spatial_level_types`：可配置层级定义表（内置示例层级 `project` -> `building` -> `unit` -> `floor` -> `room`，支持排序、是否允许挂房间、是否支持平面图）。
  - `spatial_nodes`：通用空间节点表，根节点（`project`）通过 `founder_id` 归属 `spatial_founders`；包含 `parent_id`、`level_type_code`、`path`（物化路径）、`depth`、`sort_order`、`status`（enabled/disabled）、`area`、`floor_no`、`usage_type`、`extra_json`、软删字段（`deleted_at` + 软删唯一键防冲突）。
  - `spatial_node_anchors`：预留 3D 模型/构件锚点桥表（结构落表即可，本期不做 3D 渲染）。
  - `spatial_usage_registry`：**跨插件使用登记表**（`node_id`、`consumer_plugin`、`resource_type`、`resource_id`、`lock_level` 枚举 `block_delete` / `block_all`、`created_at`），带 `(consumer_plugin, resource_type, resource_id, node_id)` 唯一约束。
- **主键规范**：可预见配置表（如 `spatial_level_types`）用 `int` 自增，业务增长表（`spatial_founders`、`spatial_nodes`、`spatial_usage_registry` 等）用雪花 `bigint`，API 输入输出统一转字符串。
- **插件纯洁性**：`sand-spatial` 绝不包含任何合同、租户、金额、租期、财务或租赁状态落库字段。

### 2. 必须吸收的 Astra 6.3 审计 P0 关键护栏
- **同连接事务契约**：对外提供 `UsageRegistryService::register(...)` / `release(...)`，支持接收调用方传入的当前 DBAL 连接/事务上下文，不自行开启独立连接或提前提交，确保 `sand-oa` 写入与使用登记原子提交/回滚。
- **统一锁顺序与祖先防护**：节点删除、停用、移动及使用登记均按统一锁顺序（先按节点路径从根节点到目标节点升序 `SELECT ... FOR UPDATE` 锁定祖先链，再校验使用登记表 `block_delete` / `block_all`），彻底封死“祖先停用/移动与房间登记并发”漏洞。
- **树移动校验**：移动节点时校验防环（不能移到自身或后代下）、校验目标层级合法性，并在同一事务中同步更新整棵子树的 `path`、`depth` 与 `founder_id`。

### 3. 后端接口与前端页面
- 后端提供完整 REST API（均受后台鉴权保护）：
  - 甲方（`founder`）CRUD 接口
  - 层级类型配置查询/维护接口
  - 空间树查询（按甲方/项目加载树、子节点查询）、节点 CRUD（含房间 CRUD、批量试算与批量创建楼层/房间）、节点移动、启用/停用、删除（触发使用登记表拦截并返回明确拦截原因）
  - 使用登记表内部服务与只读查询接口（供 `sand-oa` 调用及联调核验）
- 前端（Semi Design，先查 Semi MCP，**严禁退化成简陋的左树右表**）：
  - 参考 `/Users/code/htdocs/shenghai/brain6/saiadmin-artd/.../brain/base/workspace/index.vue` 的核心交互思路（只读参考 UI 布局与交互，组件库改用 Semi Design），在后台挂载「空间管理」菜单组：
    1. **系统底座 / 集团管理页（独立菜单，对应 `founder` 表）**：甲方/集团列表、新建、编辑、删除（名下有项目时拦截）、大地图宏观坐标维护。
    2. **空间层级工作台页（核心主界面，必须保留以下 4 点）**：
       - **顶部当前集团/底座下拉切换器**（按选中的 `founder` 切换旗下项目与空间，绝不把 `founder` 揉进空间树）。
       - **右上角「层级工作台 / 树形表格」双视图切换 + 刷新**。
       - **层级工作台主视图**：顶部显示「当前激活链」面包屑（如 `演示集团 / 海诺产业园 / 1# 建筑 / 10F / 1001`），下方按 `01 项目 (Project)` -> `02 建筑 (Building)` -> `03 楼层与房间空间 (Floor & Space，顶部带“楼层所属”单元筛选下拉)` 逐级横向卡片展开，同级点选卡片切换下级，保留父子虚线连线与下级数量/平面图状态徽标位（本期先显示平面图与分户统计，预留 3D 模型关联徽标位）。
       - **物业批量初始化与楼层倒序**：保留「+ 创建项目」「批量初始化建筑」「批量初始化单元」「批量初始化楼层」入口（及楼层下房间 CRUD），楼层列表按层号倒序排列（高楼层在上、低楼层在下）。房间业务记录 CRUD 集中在本页完成。

## 第三步：实跑验证与交付
1. 在 `sh-demo` 的 MySQL 8.4（端口 `3307`）真实执行插件迁移（up & down 回滚再 up 确认幂等）。
2. 编写并实跑 PHP 单元/集成测试（覆盖：独立 founder 创建与拦截删除、空间树 CRUD、树移动防环与子树路径更新、使用登记表 `block_delete`/`block_all` 拦截删除/停用/移动、同事务回滚）。
3. 实跑前端构建（`pnpm build` 或类型检查）确保零报错，并确认后台 `http://127.0.0.1:8791` 与前端开发服务可正常访问新页面。
4. 在 `RESULT.md` 首段写 5 行以内核心要点（端口修改结果、落表清单、测试通过数、前端构建结果、Semi MCP 调用记录），随后附详细变更与命令输出，末行必须输出 `=== RUN COMPLETE ===`。
