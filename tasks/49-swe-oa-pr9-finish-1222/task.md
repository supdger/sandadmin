# 本地免费 SWE 任务 49：收尾并转正 sand-oa PR #9（03B051–03B053 项目前期档案、资料补录与角色管理）

## 仓库与分支
- 仓库：`https://github.com/supdger/sand-oa`
- 原 PR：`https://github.com/supdger/sand-oa/pull/9`（当前为 Draft，因上轮本地任务 37 超时中断未完成最终验收与转正）
- 原分支：`feat/oa-03b051-03b053-project-preliminary-and-roles-1221`
- 目标分支：`release/sand-oa-1x-ready-1219`
- **硬要求**：直接在原分支继续收尾并追加提交（`git commit -s` 带 DCO），禁止新开 PR，禁止 force-push。

## 收尾核验与补全清单
1. **核对三项业务闭环完整性（零 Mock、真库真接口真页面、开箱即用）**：
   - `03B051` 项目前期档案：绑定 `sand-spatial` 的 `project` 节点（单园区自动锁定、多园区下拉切换），支持鸟瞰图、设计/规划方案、招商方案、管控制度四类标准附件上传/预览/下载/版本替换。
   - `03B052` 前期资料补录台账：分类标签、资料编号、标题、采集日期、经办人、备注、多附件上传预览下载、检索筛选、软删与审计记录。
   - `03B053` 项目角色管理：可配置角色字典、项目团队成员（关联宿主用户）与外部参与单位（关联往来单位或独立联系人），支持增删改、主责标记、防重复分配与按项目/角色检索。
2. **安全与双库兼容红线**：
   - 迁移与 SQL 保持 PostgreSQL / MySQL 8.4 双库兼容，安装自动建表、初始化默认角色字典、菜单与权限。
   - 服务端严格按 `project`（园区）粒度校验数据权限，跨园区越权请求必须返回拒绝。
3. **跑通全量检查并转正 PR**：
   - 后端 PHPStan、PHPUnit 单元与集成测试全部 PASS（0 FAIL）；
   - 前端 TypeScript、ESLint、Vitest 与生产构建全部 PASS；
   - 将所有缺漏修复推送至 `feat/oa-03b051-03b053-project-preliminary-and-roles-1221`，更新 PR #9 说明（含新增表结构、接口、页面清单与实测结果），并用 `gh pr ready 9 -R supdger/sand-oa` 将 PR #9 转为 Ready for review。

## 本地执行纪律
- 你在本机 Mac 上以免费模型运行，严禁调用任何收费子代理模型（Fable/Opus/Astra/Sol/Carbon/Neon/Fusion）。
- 克隆 `supdger/sand-oa` 到当前任务目录下的临时 `repo/` 子目录，拉取并切到 `feat/oa-03b051-03b053-project-preliminary-and-roles-1221` 分支继续收尾，严禁改动宿主其他仓库或擅自启动独立数据库容器。
- 任务结束前务必删除临时 `repo/`、日志和截图目录，不留垃圾文件。
- 输出完整总结（含 PR 链接、新增表/接口/页面清单、测试结果），且最终末行必须精确输出：
=== RUN COMPLETE ===
