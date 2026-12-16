## 任务：对照 `sh-demo` 现状整理《OA 剩余待做项》并写入 Demo 目录

### 硬性约束
- 只使用免费模型 `swe-2-1-high`，严禁调用任何收费模型或收费子代理。
- **只读分析代码并生成文档**，绝不修改任何业务源码，绝不重启或干扰 `8791`、`5174`、`3307`、`8787`、`3006` 服务，不触碰 `brain6`、`pet_retail`、进销存。
- 目标落盘路径：`/Users/code/htdocs/shenghai/sh-demo/OA-剩余待做项.md`（使用简体中文 Markdown）。

### 整理要求
1. 实地核对 `/Users/code/htdocs/shenghai/sh-demo/sandadmin/plugins/sand-spatial` 与 `/Users/code/htdocs/shenghai/sh-demo/sandadmin/plugins/sand-oa` 的真实前后端代码与表结构，不编造不存在的功能，不把未验收项写成已完成。
2. 结合老板已定规则与现状，把文档按以下结构写清、可直接作为下阶段开工清单：
   - **一、当前 Demo 已具备的临时展示能力（基线盘点）**：简明列出 `sand-spatial`（`founder` + `project` 起根空间树、防误删使用登记表、楼层总览与每层独立 SVG 平面图画房间/原比例底图/清除底图）和 `sand-oa`（资产/房间管理、租赁合同 CRUD、按日期自动核算房态 + 物业手动覆盖与记录）现状，以及对应独立仓库（`https://github.com/supdger/sand-spatial`、`https://github.com/supdger/sand-oa`）。
   - **二、P0 正式可用前必补项**（真实多园区物业权限落地与接口鉴权收紧、合同与房态边界场景、保存/并发/校验细节、Demo 演示数据与生产初始化隔离、从正式版 1.x 独立安装验证）。
   - **三、P1 业务闭环完善项**（合同审批流对接 `sand-workflow`、节点范围精细授权、租金账单/收付款与到期提醒、合同附件与退租/续租完整历史、导出/报表、平面图交互细节打磨与批量工具）。
   - **四、P2 远期扩展项**（`founder` 集团大地图宏观坐标可视化、3D 模型展示、PostgreSQL 双库兼容性实测验证、多租户 `org_id` 演进、前台门户与移动端）。
   - **五、明确约束与红线备忘**（不让用户手输楼层节点编号、平面图只绑定已有房间不直接建删业务数据、菜单入口放 OA 且物业权限按园区粒度、画图手感不低于 `roomcad.html`、两插件独立仓 MIT 协议）。
3. 写出 `RESULT.md`，前 5 行写清生成的文档路径、字数/章节概要、以及 P0 核心待做项数量，末行精确写 `=== RUN COMPLETE ===`。
