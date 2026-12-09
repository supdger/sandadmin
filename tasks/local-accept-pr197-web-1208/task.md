# 本机真实浏览器与 Semi MCP 验收前端整合 PR #197

仓库：`supdger/sandadmin`，分支：`feat/web-unified-1208`（PR #197，https://github.com/supdger/sandadmin/pull/197 ）。

## 为什么放在本机
本机同时具备官方 Semi MCP（`semi`，`@douyinfe/semi-mcp`）和真实 Playwright 浏览器环境，适合在 PR #197 进入终审前完成交付三关中的真实点测、全页截图和组件规范核验。

## 任务内容
1. 先调用本机官方 Semi MCP（`semi`）核对 PR #197 涉及的核心 Semi Design 组件用法（表单、表格、弹窗、侧栏、标签页、A2UI 渲染组件），并在 `RESULT.md` 中列出实际 MCP 调用记录。
2. 在本机启动前端开发/构建服务并运行 PR #197 自带的 Playwright E2E 验收套件，逐页（登录/鉴权/MFA、多组织与权限、核心管理页、运维治理页、SandAI 工作台与 A2UI 卡片）做真实点击与从页首到页尾的布局检查，产出点测表和关键截图清单（保存到任务结果目录，不把临时截图提交到 git）。
3. 如发现任何 Semi 组件违规、页面白屏、布局错位、控制台报错或 E2E 失败，直接在本分支最小修复并重跑 `bash tools/pre-merge.sh --fast`、前端构建/测试与 Playwright E2E，普通 push 到 `feat/web-unified-1208`（严禁 force push、新建 PR 或合并 PR）。若全部通过则只产出完整验收报告，不作多余提交。

## 强约束
- 不触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。
- 在任务目录写 `RESULT.md`，首段写 3 行要点（含 Semi MCP 调用数、Playwright 真点通过数、是否存在问题），末行输出 `=== RUN COMPLETE ===`。
