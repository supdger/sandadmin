# RESULT — 11b-threat-model-1128

## 1. 任务与状态

- 任务：11b HR2 威胁建模重跑，**只写文档**，对 `main` 开**未合并** PR。
- 状态：**完成；未合并、未发布**。PR 处于 OPEN 状态，不代表设计已批准或实现。
- PR：<https://github.com/supdger/sandadmin/pull/126>
  - PR number：`126`；state：`OPEN`；isDraft：`false`；closed：`false`；mergedAt：`null`；mergeCommit：`null`；REST merged：`false`。
- base/head：`main` ← `docs/threat-model-1128`
- 分支：`docs/threat-model-1128`
- 提交完整 SHA：`e32beec69c82d1da4e40be06b6ab99b8403f5f7b`
- 开工基线 SHA：`f1e7c5c8bca4229e00e696d828ead2ab80d49520`
- 远端分支 head SHA 经 `git ls-remote` 复核与 PR head 一致：`e32beec69c82d1da4e40be06b6ab99b8403f5f7b`
- worktree：`/Users/supdger/agent-work/assistant/11b-threat-model-1128/worktree`

## 2. 模型证据

- 本轮主代理和子代理实际生成模型证据均为 `swe-2-1-high`。
- `~/.config/devin/config.json` 的 `agent.model` 为 `swe-2-1-high`；本任务用过的 `dv-scout`/`dv-implementer`/`dv-implementer-sonnet`/`dv-verifier`/`dv-verifier-swe` 档案 frontmatter `model:` 均为 `swe-2-1-high`。
- sessions.db 会话 `rain-research` 中 **1218 条 assistant 消息**的 `metadata.generation_model` 全部为 `swe-2-1-high`，非该值计数 0；启动日志 `devin_20261128-030134_56316.log` 记录 `resolved_model_uid=swe-2-1-high`。
- 会话表 `model` 列为空属字段未记录，不作反证；子代理独立 `resolved_model_uid` 行没有逐条日志证据，但消息级 `generation_model` 全量一致。
- **未使用** dv-escalation/Fable/Claude/Fusion/Opus/Ultrafast；未见已下线的 swe-2/swe-2-high/swe-2-flash-medium/swe-2.1-high。未运行 `current_model_record.py`（Devin 专用约定）。

## 3. 文档覆盖

PR 只含以下 **6 个新增文档**，无业务代码：

1. `server/docs/security/threat-models/README.md`
2. `server/docs/security/threat-models/template.md`
3. `server/docs/security/threat-models/packageops-supply-chain.md`
4. `server/docs/security/threat-models/file-upload.md`
5. `server/docs/security/threat-models/auth-session.md`
6. `server/docs/security/threat-models/mcp-ai-tools.md`

覆盖块：

- **HR2-a 威胁模板**：STRIDE 逐项、信任边界图模板、资产清单模板、安全不变量模板（可写成测试/静态门禁/CI/启动断言/运行探针）、固定威胁字段与归属规则。
- **HR2-b 四份威胁模型**：PackageOps 插件安装和供应链、上传与文件、认证与会话、MCP 与 AI 工具调用；**47 条威胁条目**均有 ID/STRIDE/场景/攻击者/资产边界/#109/3k/现有防护/缺口/归属/验证门禁。
- PackageOps 文档写明「插件等于完全信任」及内核失陷、数据泄露/篡改、密钥令牌泄露、持久化、横向扩散等后果；列出 HR1-a 信任根定稿输入。
- 上传文档给出 SafeFs（M-03）需求输入（realpath/lstat、软链、大小写、原子写、zip slip/zip bomb、TOCTOU、统一调用面、负向用例等）。
- 认证会话文档包含 Spring Security、go-zero、Kratos 鉴权中间件对标：默认做了什么、不默认做什么、我们差什么，并带官方 URL。
- 规模口径按几千万到上亿扩展目标并区分首期容量；数据库版本统一写 **MySQL 8.4 LTS 起、PostgreSQL 15 起**。

## 4. 门禁与验收证据

- 命名检查：`python3 /Users/supdger/agent-work/grokbot/devin-queue/naming_check.py notes server/docs/security/threat-models/*.md` 通过，FAIL=0/WARN=0。
- `git diff --check` 通过。
- `bash tools/pre-merge.sh --fast` 通过，关键输出：
  - 契约一致性 PASS；
  - PHPStan No errors；
  - deptrac Violations 0；
  - 前端 vitest 125 passed test files / 536 passed | 2 skipped；
  - PHPUnit unit OK (737 tests, 6877 assertions)；
  - 最终结果「全部门禁通过」。
- 首次 pre-merge 因 `server/vendor` 缺失失败；执行 `composer install` 后复跑通过。`composer install` 临时改动 `server/webman`、`server/windows.php`，已恢复且未提交。**未安装/启动数据库**。
- 内容独立验收过程：dv-verifier 第一次 FAIL（证据失实、字段缺失、编号错配、URL 等），返工后第二次 FAIL（PKG-D3 编号与上限事实、MCP 映射/归属），二次返工后最终 PASS。dv-verifier-swe 机械合规 PASS。PR 状态由另一个 dv-verifier-swe 独立复核 PASS。
- PR diff 文件清单复核只有上述 6 个 Markdown，无业务代码。

## 5. 范围声明与禁止项

- 只写文档；**未改业务代码**；未建库；未启库；未启动服务；未开总设计；未实现 12h/12i；未按 2026-11-27 Fable/Carbon 对照修改 1.x 方案或代码。
- **未合并 PR**；未发布；未执行 `gh pr merge`。
- 未强推；未 `--force`/`--force-with-lease`；未 `--no-verify`；未 `git add -A`；未 `reset --hard`；未用 `--admin`。
- 未新增豁免、白名单或 baseline。
- 未读取/复制秘密。
- 未触碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`；未打开 Devin.app 图形界面；未碰 `~/agent-work/assistant/11d-ops-standards-1128/` 及其 worktree；未进入/改写 `~/agent-work/assistant/11b-threat-model-1119/`。
- 工作树复用共同对象库 `/Users/supdger/agent-work/pub-sandadmin/.git`，未占用 11d。

## 6. 卡点与限制

- 阻断卡点：**无**。
- 非阻断限制：
  - 文档引用的行号可能随 main 演进漂移，README 已说明复核以符号和内容为准；
  - 文档中部分外部资料/历史资料引用本机路径，对外部审阅者不可移植；
  - PR 只是 OPEN 未合并，**不代表设计已批准或实现**；本任务仅交付文档，未上线、未生效。
