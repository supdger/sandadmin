# 本地免费 SWE 任务 52：按序合入 sand-oa PR #4–#9 并在 sh-demo 启动运行界面验收（模块 1+2 收口）

## 目标
把 `supdger/sand-oa` 已就绪的模块 1 与模块 2 全部 PR（`#4`、`#5`、`#6`、`#7`、`#8`、`#9`）按迁移顺序合入 `release/sand-oa-1x-ready-1219` 分支，确保双库迁移连续、前后端测试全绿，并在本机 `/Users/code/htdocs/shenghai/sh-demo` 跑起真实可打开的运行界面，输出访问地址与页面截图路径。

## 执行步骤
1. **按序合入 `sand-oa` PR `#4` -> `#5` -> `#6` -> `#7` -> `#8` -> `#9` 到 `release/sand-oa-1x-ready-1219`**：
   - 克隆 `https://github.com/supdger/sand-oa` 到当前任务目录 `repo/`。
   - 检查每个 PR 的迁移号序列与文件冲突，按 `#4 -> #5 -> #6 -> #7 -> #8 -> #9` 顺序合并进 `release/sand-oa-1x-ready-1219`（如有合并冲突或合同/菜单/路由/迁移小调整，当场解决并跑通 PHPStan + PHPUnit + 前端 typecheck/lint/vitest/build）。
   - 推送更新后的 `release/sand-oa-1x-ready-1219`，并将已合入的 PR 确认关闭/合入状态。
2. **在 `/Users/code/htdocs/shenghai/sh-demo` 更新并启动真实 OA 界面**：
   - 严禁使用裸 `nohup mysqld` 或删除运行中数据库目录；优先复用本机现有数据库服务或带日志上限的 Docker 容器（`--log-opt max-size=20m --log-opt max-file=3`）。
   - 同步 `release/sand-oa-1x-ready-1219`（及 `sand-spatial`）到 `sh-demo`，执行迁移与默认数据初始化，启动前后端服务（后端默认端口 `8791`）。
   - 用 Playwright 或无头浏览器真实登录打开模块 1（房产/租赁台账、项目前期档案、项目角色）与模块 2（合同模板、成本合同、付款台账）页面，确认无白屏/500/404，保留关键界面截图到结果目录（压缩小图），并记录老板本机浏览器可直接打开的完整 URL。
3. **清理与回报**：
   - 删除临时 `repo/` 与冗余日志，保留最终截图和 `sh-demo` 正常运行的访问地址。
   - 严禁调用任何收费模型（Fable/Opus/Astra/Sol/Carbon/Neon/Fusion）。
   - 输出完整总结（已合入 PR 列表、测试结果、可打开本机 URL、截图清单），末行精确输出：
=== RUN COMPLETE ===
