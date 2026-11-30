# fe-batch1a-complete-fix-1130

模型：swe-2-1-high。在已开未合并单 https://github.com/supdger/sandadmin/pull/146（当前 head `7d8b0d14fd4cfdcb4955675d20b22fdf430cb9b2`，分支 `feat/fe-batch1a-complete-1130`，base 仍是 `feat/fe-batch1a-1129` / `a285fd839df7a95d7a03c63c451cfab23fd656a6`）上，只修正式点测确认的必改回归项，推回同一条分支、更新 #146，不要另开新单，不要合并，不要发布。

本岗已独立核过点测表、源码和 #141 复测证据：#146 验收不通过。不要用写稿会话或点测会话的自检代替本任务的修复。开新会话，不要进入、续跑或复用 fe-batch1a-complete-1130、fe-batch1a-complete-pointtest-1130、fe-batch1a-fix-1130、fe-batch1a-repointtest-1130。

## 依据

开工前把两份原文拷进本任务工作目录并核哈希，对不上就停下：

- 正式对照稿：`/Users/supdger/agent-work/grokbot/pm-1x-product-ui-scheme-1128/1x-第一批页面-对照成熟后台-1130.md`，33684 字节，SHA-256 `40478f809d8cb38d0e397f0a698125839c12ed75a72ccaa0ae586724f39a5ccf`。只认这一版。
- 产品清单：`/Users/supdger/agent-work/grokbot/pm-1x-product-ui-scheme-1128/1x-第一批可先做页面-1129.md`，18444 字节，SHA-256 `e197b1ff47120310ab779ba1b4528e33b7648f18a682b5f8b0d27392e43c324e`。

只读参考（不要改）：正式点测证据 `/Users/supdger/agent-work/assistant/fe-batch1a-complete-pointtest-1130/`（`RESULT.md`、`evidence/screenshots/followup-reg1-account-status-filter.png`）；#141 复测证据 `/Users/supdger/agent-work/assistant/fe-batch1a-repointtest-1130/`。

## 工作方式

- 独立工作目录，从远程分支 `feat/fe-batch1a-complete-1130` / `7d8b0d14fd4cfdcb4955675d20b22fdf430cb9b2` 拉起。不要从 main 另开分支，不要把改动推到 `feat/fe-batch1a-1129`，不要 cherry-pick 到 #141。
- 不要改 #141、#142、#143、#144、#145，不要做总菜单/总路径表/写边界收口，不要改冻结项，不要改产品稿和清单原文，不要改仓库设置，不要出生产包，不要动两套隔离库，不要用 Cursor。
- 不要扩范围去修 `dependency-audit`，也不要当主任务去修点测里那次 MSW 间歇 404。
- Semi Design 2.104.0，非生产一键进入 `/login?dev=1`，模拟数据。不做真实登录链。

## 必须修好（缺了不算完成）

**账号列表的状态筛选既要保持「全部 / 已启用 / 已停用」分段（或同等清晰的状态切换），又必须接回「用户状态」字典，新建字典项要能选到，刷新后仍在。**

事实（本岗已对过源码，不要再争论）：

- #141 头 `a285fd83` 的列表筛选是 `DictSelect code="user_state"`。复测已证实：新建「用户状态」项后能在筛选里选到，刷新仍在。
- #146 头 `7d8b0d14` 的 `UsersPage.tsx` 去掉了 `DictSelect`，改成写死的 `Radio.Group`，选项只有 `all` / `enabled` / `disabled`。状态列仍用 `DictLabel`，这不够；要接的是列表筛选控件。账号表单没有状态字段，不是本项扣分依据，也不要求本单去加表单状态字段。

正式对照稿要求分段外露，但不能用写死三段把字典链路拆掉。正确做法是两头都保住，例如：保留「全部」和字典里已有的常用项（已启用、已停用）作为分段；字典里后来新增的项也必须出现在同一套筛选里、能选中、刷新后还在。不要退回到只剩一个下拉、把分段拿掉。不要把姓名+登录名合成一列，不要改已定 8 列，不要加「助手」，不要换皮。

## 回归

修完后至少回归：在「用户状态」新建一项，到账号列表状态筛选能选到，整页刷新后仍在；「全部 / 已启用 / 已停用」分段仍外露、能筛、能清空；部门人数与删除保护、工作台失败态、参数空态与 `mock_fault` 原位重试、回收站按类型查找与恢复/彻底删除（只有红色确认）、短验收清单第 1–7 条主路径、浅色和深色关键页。原先已通过的完整度不要改坏。

## 交付

推送到 `feat/fe-batch1a-complete-1130`，更新 #146，写出新的 head SHA、改了什么、怎么复验。不要自行宣布验收通过，不要合并，不要发布。正式点测由本岗另开新会话做，不要在本会话里自己点完就算过。
