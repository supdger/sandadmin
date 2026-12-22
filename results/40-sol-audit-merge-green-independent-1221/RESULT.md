# 独立全绿 PR (#250/#268/#269/#270) Sol 独立终审与放行结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 未合入/异常：无
- 跳过项：无

---

MERGE_ORDER: NONE

## PR #250 `7cd2a6e3`

**结论（REJECT） · 风险分级（P1）**

**关键发现**

- 用户管理只校验目标的部门范围和超管标记，低权限操作者仍可重置同范围内权限更高的非超管账号。角色删除的批量替换路径直接写入用户角色关联，缺少对替换角色及受影响用户的授权检查。超管高危写入缺少会话级 sudo。 [UserService.php](https://github.com/supdger/sandadmin/blob/7cd2a6e3/server/plugin/sandadmin/src/Module/Org/UserService.php#L533-L552) · [RoleService.php](https://github.com/supdger/sandadmin/blob/7cd2a6e3/server/plugin/sandadmin/src/Module/Org/RoleService.php#L176-L222)
- 部分越权拒绝缺少业务审计。用户导出先写文件和任务，再写审计，审计失败时可能留下结果。新增安全测试仅凭非空 DSN 即清空系统表，而当前 PR 的 PG/MySQL 作业未运行这个 `security` 套件。 [SecurityCase.php](https://github.com/supdger/sandadmin/blob/7cd2a6e3/server/plugin/sandadmin/tests/Security/SecurityCase.php#L166-L198) · [CI](https://github.com/supdger/sandadmin/actions/runs/50771876249)

**精确修改要求**  
在同一事务及适当锁保护下统一校验目标当前权限、变更后权限及部门范围，覆盖密码重置、用户写入、角色批量替换和部门移动。超管高危写入要求会话级 sudo，越权拒绝写入持久审计，导出审计失败时回滚或补偿。将安全矩阵接入 PG 15、PG 17 和 MySQL 8.4 的 PR 门禁，使用经验证的独立测试库，从真实 HTTP 入口断言授权、拒绝、拒绝后状态未变及审计结果。

## PR #268 `7ce0b9c9`

**结论（REJECT） · 风险分级（P1）**

**关键发现**

- 内置 AI 页面和路由已删除，系统管理路由定义保留，工作台扩展槽在无贡献时返回 `null`。真实菜单管理仍从服务端目录取得 SandAI 和已撤路由，角色授权页仍显示旧 AI 权限项。侧栏过滤与 mock 清理掩盖了真实数据路径上的残留。 [MenuService.php](https://github.com/supdger/sandadmin/blob/7ce0b9c9/server/plugin/sandadmin/src/Module/Menu/MenuService.php#L352-L374)
- 新增菜单路由测试将 `*` 兜底 404 计为成功匹配，失效链接也能通过断言。 [路由测试](https://github.com/supdger/sandadmin/blob/7ce0b9c9/admin-web/src/routes/index.test.tsx#L9-L33) · [404 路由](https://github.com/supdger/sandadmin/blob/7ce0b9c9/admin-web/src/routes/index.tsx#L37-L44)

**精确修改要求**  
统一清退真实侧栏、菜单管理和角色授权目录中的宿主 AI 项，由插件声明提供自己的菜单。兼容期内确保保存角色时保留仍需兼容的存量权限。路由测试排除 404 通配并加入失效菜单反例。以同一提交连接真实零插件后端，验证工作台空态、菜单管理、角色授权及系统路由的有权和无权路径。

## PR #269 `7a9ba61b`

**结论（REJECT） · 风险分级（P1）**

**关键发现**

- 差异仅含两份检查器和一份自测，核心业务源码无变更。现有 CI 和发行构建入口均未调用新门禁。严格模式可省略真实双库空安装证据，缺失的清单结构可能按空处理，不可读、超限和未识别的文件可被静默跳过。 [核心检查器](https://github.com/supdger/sandadmin/blob/7a9ba61b/tools/check-core-purity.php#L617-L632) · [制品检查器](https://github.com/supdger/sandadmin/blob/7a9ba61b/tools/check-release-artifact.php#L310-L345)
- 制品检查会将 `composer install --no-dev` 后仍保留的开发依赖声明判为实际载荷。#268 保留的生成契约仍含 AI 路由，组合候选会触发 `AI_ROUTE_RESIDUE`。 [构建入口](https://github.com/supdger/sandadmin/blob/7a9ba61b/tools/build-release.sh#L75-L88) · [生成契约](https://github.com/supdger/sandadmin/blob/7ce0b9c9/admin-web/src/api/v1/contract.generated.ts#L218)

**精确修改要求**  
将自测和严格纯净度检查接入必需 CI，在发布前检查实际待发归档。强制校验双库空安装证据及权威清单，读取、解包、格式和扫描覆盖异常均返回非零。按实际安装的依赖检查载荷，并对齐 AI 生成契约和双库 schema。用同一组合候选证明真实合规包通过、异常包失败。

## PR #270 `6b39645d`

**结论（REJECT） · 风险分级（P1）**

**关键发现**

- `8791` 只是默认值。压测与演练未将 HTTP 目标、数据库会话、容器及 Worker 绑定到同一隔离测试实例。基线不健康时仍可能执行故障注入，存在中断真实服务的风险。 [演练入口](https://github.com/supdger/sandadmin/blob/6b39645d/tools/perf/chaos-orchestrator.php#L227-L237) · [恢复流程](https://github.com/supdger/sandadmin/blob/6b39645d/tools/perf/chaos-orchestrator.php#L345-L394)
- Redis 停止后才登记恢复，恢复失败时也会清除恢复标记。部分 fork 失败时，子进程可能仍在运行而中间文件已被删除。报告会跳过类型错误的必需记录，仍可能给出 PASS。`tests/Perf` 未纳入当前 CI。 [报告判定](https://github.com/supdger/sandadmin/blob/6b39645d/tools/perf/lib/ReportGenerator.php#L95-L125) · [CI](https://github.com/supdger/sandadmin/actions/runs/50991497688)

**精确修改要求**  
所有入口在任何网络请求或故障操作前强制端口 `8791`，验证同一隔离测试实例的服务、容器、会话和进程身份。基线失败立即退出，以固定动作替换任意 shell。先登记恢复再注入，确认恢复和子进程退出后清理。报告须拒绝缺项、损坏或环境不一致的记录，并对凭据脱敏。将 `tests/Perf` 接入阻断 CI，覆盖误指目标、恢复失败和中断清理。

**交叉核验**  
以本地 `origin/main` 的 `f362146d` 为基线，四张 PR 两两无改动路径冲突，与 #251–#255 也无路径冲突。改动未触及 `pet_retail` 或进销存。四组提交的 Gitleaks 扫描无命中，审阅发现的固定测试值属于夹具。GitHub API 核实四个精确 head 的现有工作流均成功。发现的是覆盖缺口和失效断言，未发现蓄意伪造测试结果的证据。本轮仅执行只读检查和语法验证，未重跑双库、浏览器、发包或演练，也未修改、提交、合并或部署。

**模型记录**  
主 Agent 为 `gpt-6.2-sol / high / openai`。子任务 `pr250`、`pr268`、`pr269`、`pr270` 各自请求继承父配置，线程记录均证实实际为 `gpt-6.2-sol / high / openai`。


=== RUN COMPLETE ===
