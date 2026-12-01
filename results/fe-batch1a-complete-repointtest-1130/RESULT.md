# RESULT — fe-batch1a-complete-repointtest-1130

对象：PR #146 头 `c8cb729c6e2474ebb2631cac45c0a8f2441c77af`。只读点测，未改候选代码、未提交/推送/合并/构建生产包。

## 事实结论

1. 短验收清单第 1–7 条均有真实浏览器证据；第 8 条按任务标明“本单不测”。
2. 账号状态筛选本轮实测保留外露分段，并接「用户状态」字典：新建 `验收状态A1130` 后出现在同一分段，点击后 URL/查询使用存储值 `opt_101`，整页刷新后仍在；无账号使用该值导致空列表，按任务不计失败。
3. 其余 5 个 #141 回归项均见到预期行为：部门人数与成员/子部门删除保护、故障页不露出英文码、未观察到 `POST /auth/login` 或 `POST /auth/captcha/verify`、工作台失败态原位重试且不显示失败 0 人、参数空态/按项校验/显式空列表/`mock_fault` 重试。
4. 回收站统一 `字典` 类型能同时看到选项组与选项；删除/恢复/彻底删除链路的补充两轮完整通过，彻底删除仅红色确认、无验证器。
5. 必须如实记录的一次异常：主流程删除竞态第 2 轮中，第一条部门删除成功后，导航回 `/system/dept` 准备删除第二条时页面加载超时，出现 `页面没能打开/网络好像断了……重试`（`pointtest/screens/race-round2-failure.png`）。这不是删除接口失败；补充复测两轮完整链路均通过且无 console error。该异常未在结果中略过，但是否视为环境瞬时加载问题需技术总监结合证据判断。
6. 深色关键页（工作台、账号、字典、回收站、参数）未见刺眼白底或看不清文字；浅色/深色截图均在 `pointtest/screens/`。
7. `dependency-audit` 仍失败，但错误与 #141 头 `a285fd83` 完全相同（3 条 `enableMocks` TS2339），按任务口径属继承基线；其他机器检查均 pass，摘录在 `pointtest/machine-checks.txt`。
8. 仅记录：删除当前选中的字典选项组后出现两个 404 请求，页面无可见崩溃；`mock_fault` 的 4 个 500 是故意注入。

## 交付文件

- 点测表：`pointtest/POINTTEST.md`
- 网络摘录：`pointtest/network-notes.md`
- 主流程原始证据：`pointtest/browser-evidence.json`
- 删除链路补测证据：`pointtest/race-supplement-evidence.json`
- 机器检查摘录：`pointtest/machine-checks.txt`
- 键盘冒烟：`pointtest/keyboard-smoke.json`
- 截图：`pointtest/screens/`

本文件只陈述本轮事实和观察，不代替技术总监宣布验收结论。
