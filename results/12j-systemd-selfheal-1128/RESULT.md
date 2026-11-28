# RESULT — 12j / HR5-b / 1-13 systemd 模板与 kill -9 自愈验收

日期：2026-11-28  
任务目录：`~/agent-work/assistant/12j-systemd-selfheal-1128/`

## 1. 最终结论

已完成本任务严格收口范围：**只交付仓内 systemd 单元模板、kill -9 验收脚本和测试用例**。已开未合并 PR，未合并、未发布、未部署。

独立验收结论：**PASS**。实现侧与独立验收侧共连续实测 4 次 `kill -9` worker 自愈，耗时分别为 **18ms、223ms、17ms、223ms**，均远低于 3 秒目标；每次结束后 19100/19101 端口均确认释放。

## 2. PR、分支与 SHA

| 项 | 值 |
| --- | --- |
| PR | https://github.com/supdger/sandadmin/pull/132 |
| PR state | `OPEN` |
| 是否合并 | 否；`mergedAt=null`、`closed=false` |
| base | `main` |
| head 分支 | `feat/systemd-selfheal` |
| head/commit SHA | `6809cdff99e2291a86d0afa362504f093cca0e91` |
| 开工基线 SHA | `7d747a2fe66246c7f2523d872207b56cf1b013c7` |
| 工作区 | `~/agent-work/assistant/12j-systemd-selfheal-1128/repo` |
| mergeStateStatus | `CLEAN` |
| mergeable | `MERGEABLE` |

开工前确认远端 `main` 正好指向 `7d747a2fe66246c7f2523d872207b56cf1b013c7`，即前置 12a / PR #114 已合入。开工前核查 14 个开放 PR（#128、#126、#124、#123、#122、#121、#120、#118、#117、#116、#113、#96、#95、#79），无「systemd 单元模板 + kill -9 验收脚本」同范围开放 PR，因此没有重复开单。

远端 PR 检查已核对：`dependency-audit`、PHPUnit、PHPStan、security-regression、`pre-merge --fast` 均为 `COMPLETED/SUCCESS`。这只是 PR 状态检查，不代表合并或部署。

## 3. 实际使用模型

实际使用模型为 **`swe-2-1-high`**。

证据：查询 `~/.local/share/devin/cli/sessions.db` 当前会话 `mammoth-ceder` 的消息元数据，主代理最新消息 `metadata.generation_model='swe-2-1-high'`；三个子代理的最近生成记录也均为 `swe-2-1-high`：

- 需求抽取 `dv-scout` / agent `df022076`：`swe-2-1-high`
- 实现 `dv-implementer-sonnet` / agent `517a19e4`：`swe-2-1-high`
- 独立验收 `dv-verifier-swe` / agent `9e173893`：`swe-2-1-high`

未使用 Fable、Fusion、Opus、Ultrafast，也未使用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。

## 4. 交付内容

提交 `6809cdff99e2291a86d0afa362504f093cca0e91` 只含 5 个文件。

### 4.1 `server/deploy/systemd/sandadmin.service.example`（新增）

仓内 systemd 单元模板，不安装、不启用。关键点：

- `[Service] Restart=always`
- `[Service] RestartSec=1`
- `[Unit] StartLimitIntervalSec=30`
- `[Unit] StartLimitBurst=5`
- 使用较新 systemd 语义，把 StartLimit 熔断字段放在 `[Unit]`，`Restart*` 放在 `[Service]`
- `Type=forking`
- `PIDFile=/opt/sandadmin/server/runtime/webman.pid`
- `User` / `Group` / `WorkingDirectory` / `EnvironmentFile` / `ExecStart` / `ExecStop` 均为部署占位
- `ExecStop` 调 webman 自己的 `stop`
- 模板注释明确它只是仓内模板；不含 `systemctl`，不写 `/etc/systemd/system`

作用边界：webman master 内建监控并重建 worker；systemd 模板用于 master/service 层兜底重启，并用 StartLimit 防止崩溃循环无限重启。

### 4.2 `tools/accept-kill9-selfheal.php`（新增）

可重复运行的 kill -9 验收脚本。关键行为：

- 只允许使用 19100-19199 端口；实测使用 HTTP `19100`、Channel `19101`
- 使用最小环境变量集启动无数据库源码检出；不读取 `server/.env`，不继承 `DB_*`
- 通过 `runtime/webman.pid` 找 master，并校验 master 进程标题里的 `start_file` 必须等于本检出的 `server/start.php`
- 只枚举该 master 的直接子进程，再按精确进程标题和端口识别 web worker
- `kill -9` 一个 worker 后，最多等待 3000ms；发现不在原 worker 集合中的替代 direct child 即记录 `recover_ms`
- 随后强制检查 `/health/live` 返回 HTTP 200 且 `status=ok`，否则失败
- 不使用 `pkill` / `killall` / 宽泛进程名匹配，避免误杀其他进程
- 收尾调用 `php start.php stop`，停止前再次校验 master 归属；确认 HTTP 与 Channel 端口释放
- 清理失败会把最终退出码置为 1；非法参数退出码 2

### 4.3 测试用例（新增）

- `server/tests/Unit/Deployment/SystemdUnitTemplateTest.php`
  - 覆盖 `Restart=always`、`RestartSec`、`StartLimitIntervalSec`、`StartLimitBurst` 及所在 section
  - 覆盖 `Type=forking`、用户/组、工作目录、启动/停止命令、PID 文件
  - 断言模板不是安装器：不含 `systemctl`、不含 `/etc/systemd/system`
- `server/tests/Unit/Tools/Kill9SelfhealAcceptanceTest.php`
  - 覆盖端口窗口边界、worker 精确标题/端口匹配、master 归属匹配、替代 PID 判定
  - 覆盖 HTTP/Channel 均在验收窗口、固定 2 个 web worker、不带 `DB_HOST`
  - 覆盖 stale pid 文件清理和活进程 pid 文件拒绝接管
  - 静态断言脚本不使用宽泛进程杀死方式，且使用 `kill -9` 语义

### 4.4 `server/phpstan.neon.dist`（修改 1 行）

仅把 `../tools/accept-kill9-selfheal.php` 加入 `scanFiles`，使 PHPUnit 测试 require 工具脚本时 PHPStan 能识别函数符号。未加入 `paths`、未降低 level、未新增豁免或 baseline。

独立验收特别核查了这一点：仓内既有策略就是 `tools/` 脚本不进 `paths`、只进 `scanFiles`，与既有工具脚本一致；脚本关键函数经 level max 的测试调用点间接受检，TypePHP diff 门禁也覆盖新增行。因此不判定为绕过静态检查，但作为限制在下方披露。

## 5. 本地验证命令、退出码与关键输出

证据目录：`~/agent-work/assistant/12j-systemd-selfheal-1128/evidence/`  
独立验收证据：`~/agent-work/assistant/12j-systemd-selfheal-1128/verifier-evidence/`  
实现报告：`~/agent-work/assistant/12j-systemd-selfheal-1128/IMPLEMENTATION_REPORT.md`

### 5.1 PHPUnit unit

命令：

```bash
cd server && vendor/bin/phpunit --testsuite unit
```

- 退出码：0
- 关键输出：`OK (811 tests, 7192 assertions)`

新增定向测试：

```bash
vendor/bin/phpunit --testsuite unit --filter 'Kill9SelfhealAcceptanceTest|SystemdUnitTemplateTest'
```

- 退出码：0
- 关键输出：`OK (12 tests, 51 assertions)`

### 5.2 PHPStan

命令：

```bash
cd server && vendor/bin/phpstan analyse --memory-limit=1G --no-progress
```

- 退出码：0
- 关键输出：`[OK] No errors`

### 5.3 pre-merge 快档

命令：

```bash
tools/pre-merge.sh --fast
```

- 退出码：0
- 关键输出：`全部门禁通过`
- 关键点：
  - 契约一致性：PASS
  - 危险函数扫描：PASS
  - 输入输出三条禁令：PASS
  - dev-only 引用：PASS
  - TypePHP diff：`FAIL=0 WARN=0 豁免=0`
  - PHPStan：`[OK] No errors`
  - PHPUnit unit：`OK (811 tests, 7192 assertions)`
  - 前端 vitest：536 passed / 2 skipped（本次未改前端，该检查是既有快档一部分）

### 5.4 naming 检查

仓库直接文件检查：

```bash
python3 tools/naming_check.py code --allow naming-allow.txt tools/accept-kill9-selfheal.php server/tests/Unit/Tools/Kill9SelfhealAcceptanceTest.php server/tests/Unit/Deployment/SystemdUnitTemplateTest.php
python3 tools/naming_check.py notes tools/accept-kill9-selfheal.php server/tests/Unit/Tools/Kill9SelfhealAcceptanceTest.php server/tests/Unit/Deployment/SystemdUnitTemplateTest.php server/deploy/systemd/sandadmin.service.example server/phpstan.neon.dist
python3 tools/naming_check.py terms tools/naming-terms.tsv --allow naming-allow.txt tools/accept-kill9-selfheal.php server/tests/Unit/Tools/Kill9SelfhealAcceptanceTest.php server/tests/Unit/Deployment/SystemdUnitTemplateTest.php server/deploy/systemd/sandadmin.service.example server/phpstan.neon.dist
```

仓库与全局 diff 检查：

```bash
git diff -U0 origin/main...HEAD | python3 tools/naming_check.py code --allow naming-allow.txt --diff -
git diff -U0 origin/main...HEAD | python3 tools/naming_check.py notes --diff -
git diff -U0 origin/main...HEAD | python3 tools/naming_check.py terms tools/naming-terms.tsv --allow naming-allow.txt --diff -
git diff -U0 origin/main...HEAD | python3 ~/agent-work/grokbot/devin-queue/naming_check.py code --diff -
git diff -U0 origin/main...HEAD | python3 ~/agent-work/grokbot/devin-queue/naming_check.py notes --diff -
git diff -U0 origin/main...HEAD | python3 ~/agent-work/grokbot/devin-queue/naming_check.py terms tools/naming-terms.tsv --diff -
```

- 各项退出码：0
- 无 FAIL、无 WARN；仅有注释占比 INFO

### 5.5 kill -9 自愈实测

命令：

```bash
php tools/accept-kill9-selfheal.php
```

实现侧连续 2 次：

| 次序 | 退出码 | victim | replacement | recover_ms | 端口 |
| --- | ---: | ---: | ---: | ---: | --- |
| 实现第 1 次 | 0 | 56134 | 56254 | 18 | HTTP 19100 / Channel 19101 |
| 实现第 2 次 | 0 | 56352 | 56473 | 223 | HTTP 19100 / Channel 19101 |

独立验收侧复跑 2 次：

| 次序 | 退出码 | victim | replacement | recover_ms | 端口 |
| --- | ---: | ---: | ---: | ---: | --- |
| 验收第 1 次 | 0 | 62600 | 62720 | 17 | HTTP 19100 / Channel 19101 |
| 验收第 2 次 | 0 | 62825 | 62945 | 223 | HTTP 19100 / Channel 19101 |

结论：

- 4 次实测为 **18ms、223ms、17ms、223ms**，均 ≤3000ms，达到 10g 对本任务采用的 3 秒从严目标，也满足 #109 P5 原文 ≤5 秒。
- 每次输出均包含 `ports_released=19100,19101`。
- 跑后执行 `lsof -nP -iTCP:19100-19199 -sTCP:LISTEN` 无监听输出；无残留 WorkerMan 进程；`webman.pid` 已清除。
- webman 启动表确认监听仅为 `19100` HTTP 与 `19101` Channel；monitor/task/log 进程无额外监听。

恢复口径披露：`recover_ms` 的计时终点是替代 worker 以正确标题出现；随后脚本强制 `/health/live` 200 + `status=ok` 才判 PASS。独立验收核对 Workerman 源码后确认标题设置紧邻 listen/accept-ready 前，间隙为微秒到毫秒级；实测相对 3000ms 预算有 1-2 个数量级余量。`/health/live` 复查可能由仍存活 worker 应答，不是对替代 worker 的逐 worker 直连证明；不影响本次 3 秒结论，但如实披露。

## 6. 对 10g / #109 相关编号逐项回答

### M-12

10g 的 M-12 是健康检查与崩溃自愈总目标，包含 live/ready 分离、ready 检查真实依赖、systemd 模板、kill -9 worker 恢复、kill master 由 systemd 拉起等多项内容。

本任务只完成其中 **HR5-b / 1-13 切片**：

- 仓内 systemd 模板：完成
- `Restart=always`：完成
- StartLimit 熔断：完成，`StartLimitIntervalSec=30` / `StartLimitBurst=5`
- kill -9 单 worker 验收脚本：完成
- 3 秒目标：达成，四次实测 17-223ms

不在本任务完成范围内：

- `/health/ready` 真实 DB/Redis/迁移版本验收：未做，且本任务禁止建库/启库
- kill master 后由真实 systemd 拉起：未做实机验证，因为本任务禁止安装/enable systemd
- monitor 内存超线安全重启、连续崩溃告警：不属于 HR5-b 核心切片

因此不能宣称 M-12 全部完成，只能宣称 **M-12 的 HR5-b/1-13 部分完成**。

### HR5-b

逐项回答：

- 仓内 systemd 单元模板：是，已交付
- `Restart=always`：是
- StartLimit 崩溃循环熔断：是
- kill -9 验收脚本：是，可重复运行
- 3 秒目标：是，四次实测 18/223/17/223ms
- 只交付仓内模板和用例，不部署：是，未安装/enable systemd，未写系统目录
- 真实依赖下的验收等建库：未做，符合本任务禁止建库/启库边界

### 1-13

- systemd 模板：完成
- kill -9 脚本：完成
- 测试用例：完成
- 本地验收：完成
- 未进入 1-14 / HR6-b：确认；未做 `stop_timeout`、onWorkerStop 排空、readiness 摘流、`reload -g` 或发版序列

### #109 H4

#109 H4 要求存活/就绪分离，ready 反映真实依赖。

- 本任务未新增或修改健康端点
- 验收脚本只复用已存在的 `/health/live` 作为无依赖存活检查
- `/health/ready`、DB/Redis 依赖断开后的 readiness 行为不在本任务范围
- 没有用静态 200 或无数据库环境冒充真实依赖 ready 验收

### #109 P5

#109 P5 原文为 `kill -9` 后 ≤5 秒恢复服务，10g/HR5-b 采用更严的 3 秒目标。

- worker 进程被 kill -9 后重建：已实测
- 恢复耗时入报告：已记录，四次 17-223ms
- ≤5 秒：满足
- 3 秒从严目标：满足
- 连续崩溃告警：未做，不属于本切片
- monitor 内存超线安全重启：未做，不属于本切片

### 3 秒与 5 秒关系

- #109 清单原文：≤5 秒
- 10g / HR5-b 本任务口径：按更严的 3 秒执行
- 本次结果：最高 223ms，同时满足 3 秒和 5 秒
- 是否需要把清单 P5 改成 3 秒，或保留 5 秒为门禁上限、3 秒为目标：仍属技术总监后续裁决事项，本任务未修改清单

## 7. 范围与禁止事项确认

| 项 | 结果 |
| --- | --- |
| 是否改前端 `web/` | 否 |
| 是否改 `composer.lock` / `server/composer.lock` | 否 |
| 是否建库、启库、启隔离测试库 | 否 |
| 是否部署 | 否 |
| 是否安装/enable systemd 单元到系统目录 | 否 |
| 是否执行 `systemctl` | 否 |
| 是否合并 PR | 否 |
| 是否发布/出生产包 | 否 |
| 是否做 12k / HR6-b | 否 |
| 是否做 #128 后续 | 否 |
| 是否新增豁免、白名单或 baseline | 否；pre-merge 核对 baseline/白名单行数未变 |
| 是否强推 / force / force-with-lease / no-verify | 否 |
| 是否 `git add -A` | 否 |
| 是否访问秘密 | 否 |
| 是否使用 19100-19199 以外端口 | 否；实测 19100/19101 |
| 是否触碰 11-19 旧 12j/12k 目录 | 否 |
| 是否触碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin` | 否 |

面向用户文案说明：本切片没有 UI 或 API 文案变更，不涉及语言包新增；命令行验收脚本输出沿用仓内运维工具脚本惯例（`PASS/FAIL/INFO` 加中文说明），不是产品用户界面文案。

## 8. 卡点、限制与未做项

无阻断卡点。需要披露的限制：

1. 本机是 macOS，无 systemd；未执行 `systemd-analyze verify`，也未做 Linux systemd 实机启动验证。模板正确性目前由静态测试和 systemd 语义核对保证。
2. 未验证 kill master 后由 systemd 自动拉起；这需要真实 systemd 部署，本任务明确禁止安装/enable。
3. 未验证真实 DB/Redis 依赖下的 `/health/ready`；本任务禁止建库/启库，且该部分不属于 HR5-b 切片。
4. 验收脚本本体按仓内既有 `tools/` 策略不在 PHPStan `paths` 中，只在 `scanFiles`；其函数接口经 level max 的测试调用点间接受检，TypePHP diff 门禁覆盖新增行。
5. `recover_ms` 终点不是对替代 worker 的逐 worker 直连请求证明；但随后强制 `/health/live` 服务可用性检查，且实测余量为 1-2 个数量级。
6. 未跑数据库 integration/contract 全套测试，原因是本任务明确禁止建库/启库；`pre-merge.sh --fast`、unit、PHPStan 均已通过。

## 9. 最终状态

- PR #132 保持 **OPEN 且未合并**
- 本地与 PR 远端检查均通过
- 本任务范围已收口完成
- 未合并、未发布、未部署、未做 12k
