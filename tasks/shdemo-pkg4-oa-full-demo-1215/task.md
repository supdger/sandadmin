# 交付包 4：全量合装 OA 演示版（包 1 空间树 + 包 2 SVG 平面图 + 包 3 资产与合同 + 1.x 上传修复）并在 sh-demo 跑通整机演示

## 铁律
1. 仅使用免费模型 `swe-2-1-high`；**严禁调用任何收费模型或收费子代理**（严禁 Fable、Opus、Astra、Sol、Carbon、Neon、Fusion 等）。
2. 工作目录仅限 `/Users/code/htdocs/shenghai/sh-demo`；**严禁修改 `/Users/code/htdocs/shenghai/brain6`、严禁触碰 `pet_retail` 和进销存，严禁操作 `8787`/`3006` 端口**。
3. 前端改动 Semi Design 组件前先核对官方 Semi MCP（`semi`）并在 `RESULT.md` 留记录。
4. 数据库只用本机 MySQL 8.4（`/Users/code/htdocs/shenghai/sh-demo/mysql8.4` 端口 `3307`，不用 Docker Desktop）；后端端口锁定 `8791`，前端开发服务锁定 `5174`。

## 本轮合装与演示目标
将已经全部绿灯的三张云端 PR 合入 `/Users/code/htdocs/shenghai/sh-demo/sandadmin` 本地演示分支，与包 1 已落地的 `sand-spatial` 空间树和双视图工作台打通，交付完整可演示的 OA 后台：
1. **拉取并合入三张绿灯分支到 `sh-demo/sandadmin`**：
   - `origin/fix/1x-install-upload-and-ready-1215`（PR #211：修复 `/api/admin/v1/files` 上传 401 与 `/health/ready` 单机发号就绪 503）。
   - `origin/feat/plugin-sand-spatial-floorplan-1215`（PR #212：包 2 `sand-spatial` 楼层 SVG 平面图画房间组件与 20 版历史）。
   - `origin/feat/plugin-sand-oa-demo-1215`（PR #210：包 3 `sand-oa` 物业资产台账 CRUD、租赁合同 CRUD、默认日期房态核算与物业管理员人工改态权限）。
2. **顺手统一包 1 命名规范（一次性收口工程门禁）**：
   - 将包 1 `sand-spatial` 中的 `spatial_*` 表名与 `created_at/updated_at/deleted_at` 字段按 1.x 命名门禁统一对齐为 `sand_spatial_*` 与 `create_time/update_time/delete_time`（同步改迁移、代码、接口与测试，重跑 MySQL 8.4 迁移 `up/down/up` 验证）。
3. **打通包 4 联动闭环**：
   - 在 `sand-spatial` 空间层级工作台的楼层卡片增加「楼层平面图」直达入口，打开该楼层的 `<FloorPlanCanvas />` 编辑器（可复用 1.x 上传接口上传底图，共用顶点画房间、拖墙、合并拆分、只绑定本层未圈选房间、20 版历史回滚）。
   - 平面图实时调用 `sand-oa` 的批量房态接口 `POST /api/plugins/sand-oa/v1/room-lease-status`，按最终房态自动上色（在租 / 即将到期 / 空置 / 自用 / 人工覆盖态），点击房间弹出右侧详情抽屉展示绑定资产档案、当前合同信息与「前往合同/调整状态」入口。
   - 验证跨插件防误删：被资产或生效合同登记占用的房间，在空间树页删除/停用时被 `spatial_usage_registry` 精确拦截并给出中文提示。
4. **灌入完整演示园区数据（MySQL 8.4 真库，零 Mock）**：
   - 1 个演示集团（如「海诺集团」），1 个演示项目（「海诺产业园」），2 栋建筑（「1# 研发楼」「2# 商业楼」），标准楼层（如 `10F`、`11F`、`12F`）与 `1001–1006` 等房间。
   - 为 `10F` 预置一张清晰演示平面图底图及已圈选绑定的房间多边形（留 1–2 个未圈选房间供现场演示画图绑定）。
   - 预置对应房间资产与 4 种演示状态合同：在租、即将到期（30 天内）、空置、自用（含 1 条物业管理员人工调整状态的操作留痕）。
5. **真机启动与浏览器端到端验收**：
   - 重启 `sh-demo` 后端（`http://127.0.0.1:8791`，确认 `/health/live` 与 `/health/ready` 均 200）和前端（`http://127.0.0.1:5174`）并**保持运行**供老板直接打开查看。
   - 用真实浏览器/Playwright 逐项点测并截屏留证（集团页、空间层级工作台/树形表格、楼层 SVG 平面图画房间与上色联动、点击房间详情抽屉、资产台账 CRUD、合同 CRUD 与管理员人工改态、上传底图成功）。
   - 跑通 PHP 插件测试、宿主关键测试与前端 `pnpm typecheck && pnpm build`。
   - 在 `RESULT.md` 首段写 5 行以内核心要点（服务地址、四包合装与测试结果、命名门禁结果、上传与就绪检查结果、关键截图路径），末行精确输出 `=== RUN COMPLETE ===`。
