# 交付包 1 续跑：完成 sand-spatial 前端「层级工作台 + 树形表格」双视图与 8791 实机冒烟

## 铁律
1. 仅使用免费模型 `swe-2-1-high`；**严禁调用任何收费模型或收费子代理**（严禁 Fable、Opus、Astra、Sol、Carbon、Neon、Fusion 等）。
2. 工作目录仅限 `/Users/code/htdocs/shenghai/sh-demo`；**严禁修改 `/Users/code/htdocs/shenghai/brain6`、严禁触碰 `pet_retail` 和进销存**。
3. 前端写任何 Semi Design 组件前，**必须先调用本机官方 Semi MCP（`semi` / `@douyinfe/semi-mcp`）查组件写法**，并在 `RESULT.md` 中列出 Semi MCP 调用记录。
4. 只做后台 Web 端，不做前台/移动端/工作流/节点范围授权/3D 渲染；数据库只用本机 MySQL 8.4（端口 `3307`，不用 Docker Desktop）。
5. 注意避免在非交互模式下触发需要人工确认的危险命令；重启服务只操作 `sh-demo/sandadmin` 的 `8791` 进程，绝不碰 `brain6` 的 `8787`/`3006`。

## 已有进度（无需重做，直接核验续跑）
上一轮 `shdemo-pkg1-sand-spatial-core-1215` 已完成 `sand-spatial` 后端插件骨架、MySQL 8.4 `up/down/up` 迁移与 `6 tests / 21 assertions` 全过，仅在最后重启 `8791` 与补前端页面时因网络抖动中断。

## 本轮必完清单
1. **核验并启动 `sh-demo` 8791 后端**：确认 `sh-demo/sandadmin` 后端在 `http://127.0.0.1:8791` 正常监听，前端开发服务代理指向 `8791`，并实跑一遍 `founder` 与 `spatial_nodes` REST API 真实 HTTP 冒烟（创建集团 -> 创建项目 -> 批量初始化楼栋/单元/楼层 -> 创建房间 -> 验证使用登记表防删拦截）。
2. **补齐 Semi Design 前端两套页面（先查 Semi MCP，严禁退化成传统左树右表）**：
   - **独立菜单「系统底座 / 集团管理」**：对应 `founder` 表，支持列表、新建、编辑、删除（名下有项目时拦截）与大地图宏观坐标维护。
   - **主界面「空间层级工作台」**（只读参考 `brain6/saiadmin-artd/.../brain/base/workspace/index.vue` 的核心交互理念，用 Semi Design 实现）：
     - 顶部「当前底座 / 集团」下拉切换器（`founder` 独立在空间树外）。
     - 右上角「层级工作台 / 树形表格」双视图切换 + 刷新。
     - 层级工作台主视图：顶部「当前激活链」面包屑，下方 `01 项目 (Project)` -> `02 建筑 (Building)` -> `03 楼层与房间空间 (Floor & Space，顶部带“楼层所属”单元筛选下拉)` 逐级横向卡片展开、同级切换联动下级、保留父子虚线连线与扩展状态徽标位（本期显示平面图/分户统计，预留 3D 模型位）。
     - 物业批量初始化入口：「+ 创建项目」「批量初始化建筑」「批量初始化单元」「批量初始化楼层」以及楼层下房间 CRUD；楼层按层号倒序排列（高楼层在上、低楼层在下）。
3. **验证与交付**：
   - 跑通前端 `pnpm typecheck` 与 `pnpm build`（零错误），PHP 测试全绿。
   - 用本机浏览器/Playwright 实打打开新页面确认渲染无白屏/无报错（尽量留一张工作台截图路径）。
   - 在 `RESULT.md` 首段写 5 行以内要点（8791 冒烟结果、前端页面与双视图验证、测试与构建结果、Semi MCP 调用记录、截图路径），末行精确输出 `=== RUN COMPLETE ===`。
