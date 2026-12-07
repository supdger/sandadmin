# 2026-12-06 免费模型批次结果

大白话：这轮没有把整个 1.x  backlog 全做完，但把当前硬规矩下能安全落地的一张非核心改动单做完了：用户 CSV 导出单元格防公式注入。改动单在 PR #161（https://github.com/supdger/sandadmin/pull/161），现在是 ready、非草稿、merge state `CLEAN`，本地快档和 GitHub 必需检查全绿；reviewer 独立核验 PASS。按老板规矩没有合并，停在“待老板批准收费核验后合并”。没有页面代码改动，所以页面真点、全屏截图和 Semi MCP 都不适用；C2/C3 属于认证、审计或运行时相邻设计，C4/C5 因 #95 未合仍不碰，完整 C1 导入基座也远大于本轮可安全交付的窄切片。

## 本轮完成

| 项 | 状态 | 证据 |
| --- | --- | --- |
| C1 窄切片：用户 CSV 导出公式注入防护 | **已完成到 ready PR，未合并** | PR #161；HEAD `2f902b363ef44f5092603f0e113f8e7a21762cfb`；base `3b7303aa3c734207dba502cd79e356b5c676122e` |
| X2 审计写入口径文档矛盾 | **本轮开工前已在 main 解决；未重复开单** | PR #157 已于 2026-12-02 合并，merge commit `3b7303aa3c734207dba502cd79e356b5c676122e`；提交 `51ee653` 只改 `.agents/skills/sandadmin1x-design-standard/SKILL.md` |

## PR #161 内容

分支：`fix/user-export-csv-injection-1206`  
链接：https://github.com/supdger/sandadmin/pull/161  
状态：ready / `isDraft=false` / `mergeStateStatus=CLEAN` / **未合并**

提交：

1. `5a6929a fix(file): harden csv export cells`
2. `890ac72 fix(deps): bump phpmailer for audit advisories`
3. `2f902b3 fix(deps): bump vue-i18n for audit advisories`

最终 diff 7 个文件，178 insertions / 54 deletions：

- `server/src/Infra/File/CsvCellCodec.php`：新增纯静态、无状态 CSV 单元格编码器。
- `server/src/Module/Org/UserService.php`：用户导出真实接线到编码器。
- `server/tests/Unit/Infra/File/CsvCellCodecTest.php`：21 个单元测试。
- `contract/api-conventions.md`：写明 CSV 导出转义/文本标记约定。
- `server/composer.lock`：`phpmailer/phpmailer` v7.1.1 → v7.4.1。
- `sandadmin-artd/package.json`、`sandadmin-artd/pnpm-lock.yaml`：`vue-i18n` `^11.4.18` → `^11.4.22`，锁文件同步升级 intlify 链。

后两个依赖改动不是业务范围扩张：PR 初次 CI 的 dependency-audit 被 2026-12 新公开通告打红。composer 与 pnpm 生产依赖审计都必须绿，所以只做了最小版本修复，没有改页面代码、没有改应用逻辑。`vue-i18n` 11.4.22 发布于 2026-11-17，已约三周；`phpmailer` v7.4.1 是 2026-12-04 安全修复线，reviewer 核验 lock 哈希指向上游官方提交。若以后部署到生产，邮件发送路径应例行冒烟一次。

## 验收三关

### 1. 页面真点 / 截图

**不适用。** 本 PR 没有 `web/` 或页面组件代码改动；`sandadmin-artd` 只改依赖声明与锁文件。`shots/` 已创建但为空。

### 2. reviewer 独立核验

**PASS。** 只读 reviewer 子代理独立阅读最终 diff、复跑测试并做边界探针；确认：

- 公式前缀覆盖 ASCII `=+-@`、全角 `＝＋－＠`、Unicode 减号 `−`；
- 覆盖前导空白、控制字符、零宽字符、非法 UTF-8 的保守处理；
- CSV 引号、逗号、换行、双引号处理正确；
- `UserService` 接线真实，不是孤立工具代码；
- 未触碰核心禁区、建库/迁移禁区或 #95/#121/#147/#148/#149 路径；
- 依赖 lock 哈希与上游官方产物一致。

摘要存于 `c1-reviewer-verdict.md`。

### 3. 本地与 GitHub 检查

本地：

- `CsvCellCodecTest`：OK (21 tests, 23 assertions) — `c1-focused-phpunit-final.log`
- PHPStan：No errors — `c1-phpstan-final.log`
- `composer audit --locked`：No security vulnerability advisories found — `c1-composer-audit-final.log`
- `cd sandadmin-artd && pnpm audit --prod`：exit 0；只剩既有 ignore 口径的 1 条 moderate — `c1-pnpm-audit-artd-final.log`
- `tools/pre-merge.sh --fast`：全部门禁通过；PHPUnit unit OK (1324 tests, 9455 assertions) — `c1-premerge-fast-final.log`

GitHub PR #161 最终检查全绿（`c1-pr161-checks-final.txt`）：

- dependency-audit：pass（push 与 PR 两个触发实例均 pass）
- phpunit：pass
- phpstan：pass
- security-regression：pass
- postgres-integration-pg15 / pg17：pass
- mysql-integration-mysql8.4：pass
- 快档 pre-merge --fast：pass

## Semi MCP 调用记录

**0 次。** 原因：没有前端页面、组件或交互代码改动，不需要查 Semi Design 组件写法。依赖 lock/ manifest 维护不属于组件写法查询。

## 设计、性能与常驻内存口径

`CsvCellCodec` 是纯静态、final、无共享可变属性、无 IO、无请求态的编码器，接近 Go/Java 一流框架里无状态值对象/编码器的写法。它不引入跨进程缓存、单例或 worker 间共享状态，因此符合 webman/workerman 常驻内存、多进程模型；导出仍沿用既有分页处理，没有新增长驻内存累积。

## #79 关闭后的 C1/C2/C3 重新判断

- **C1**：#79 已关闭，导出路径不再被它占住；因此本轮做了一个不与 #95/#121 重叠、无前端依赖、无数据库变更的窄切片。它不是完整 C1 表格导入基座。
- **C2**：仍不能做。问题不是 #79 本身，而是宿主现有鉴权不是统一 `CheckLogin`/`CheckAuth` 中间件链模型；生产守卫会触碰认证/运行时语义，属于核心相邻设计，不能由免费批次硬写。
- **C3**：仍不能做。审计/日志/搜索写接口直接碰审计写入、日志安全和运行时装配，属于核心/审计相邻工作；且 #121 正在改敏感信息与输出脱敏链路。

## 没做的项和原因

| 项 | 状态 | 原因 |
| --- | --- | --- |
| 完整 C1 表格导入基座 | 未做 | final-plan 估 1.2–2 人天，含契约、后端、导入模板/校验/行错误、Semi 弹窗、真实页面点测；不能用 4 小时批次冒充完成。本轮只交付了可独立成立的导出安全窄切片。 |
| C2 中间件链生产守卫 | 未做 | 认证/运行时核心相邻；缺少插件运行链分类事实，不能按统一 middleware 规则拒启。列入待申请收费模型。 |
| C3 审计/日志/搜索写接口 | 未做 | 审计核心相邻；强审计回执、普通日志缓冲丢损上限和接口形状需收费模型设计。列入待申请收费模型。 |
| C4 门禁机器可读报告 | 未做 | 与 #95 共享 `tools/pre-merge.sh` / workflow 路径；老板明确 #95 未合前不碰。 |
| C5 SQL 拼接静态检查 | 未做 | 与 #95 路径冲突；且已有上轮留下的 PR #156 open，不重复开单、不在本轮继续动它。 |
| X2 文档修正 | 不再重复做 | PR #157 已合并进当前 main，矛盾已消除。 |

## 进行中 / 已存在但未由本轮推进

| PR | 状态 | 本轮处理 |
| --- | --- | --- |
| #95 `feat(tools): 真实启动冒烟门禁，接入 pre-merge 与 CI 快档` | open，非草稿 | 等老板真人审批；本轮未碰其路径。 |
| #121 `feat(security): SensitiveString 与统一输出脱敏` | open，非草稿 | 等老板真人审批；本轮未碰其路径。 |
| #156 `test: scan direct SQL value concatenation` | open，非草稿 | 是上轮/中断批次的 C5 相关候选；因 #95 未合且老板禁止同路径工作，本轮只记录，不继续、不重复开单。 |

## 待申请收费模型

| 工作 | 为什么需要收费模型 | 建议 | 估计调用 |
| --- | --- | --- | --- |
| PR #161 合并前收费核验 | 老板规矩要求“待老板批准收费核验后合并”；本轮免费 reviewer 已 PASS，但不能替代老板指定的收费核验关口 | Opus 或老板指定验收模型复核最终 diff、CI、依赖升级风险 | 1 次 |
| C2 中间件链生产守卫 | 触碰认证、运行时启动语义和插件链分类，是核心相邻设计 | Opus/core-coder 设计并实现，另用独立验收模型复核 | 2–3 次 |
| C3 审计/日志/搜索写接口 | 触碰审计写入口径、日志安全、缓冲丢损上限和运行时装配 | Opus/core-coder 设计，安全审计模型复核 | 2–4 次 |
| 完整 C1 导入基座 | 虽非登录/钱等核心，但跨度大且含前端真点；免费模型可继续施工，但复杂契约和验收建议收费模型把关 | 先由收费模型冻结契约/交互，再由免费模型分片施工 | 2–3 次把关 |

## 边界确认

- 只用免费 `swe-2-1-high`；除本目录允许的 reviewer 子代理外没有派其他子代理。
- 没有使用 Cursor、云端环境、Antigravity 或 ChatGPT CLI。
- 没有建库、建表或迁移。
- 没有写登录、会话、权限、令牌、钱、审批、审计、数据隔离、框架内核或运行时代码。
- 没有触碰 #95/#121/#147/#148/#149 路径；已用 PR diff 文件清单核对。
- 没有 force push、没有改别人分支历史、没有用 `--no-verify`、没有合并 PR。
- 没有在输出、提交、PR 或证据文件中写密码、token 或 Key。

## 进度口径

按原始候选 C1–C5 + X2 共 6 个完整项计算：X2 已在 main 解决，计 1/6（17%）；C1 只完成一个可独立交付的导出安全窄切片，不把完整 C1 计入完成。按本轮实际被授权且可安全闭环的施工票据计算：PR #161 的实现、reviewer、必需检查三关为 3/3（100%），但合并被老板规矩明确排除。当前本会话负责的待交付改动单为 1/1 已开到 ready PR（100%）；后续是否合并取决于老板批准收费核验。

## 证据文件

- `c1-pr161-final.diff`：PR 最终 diff
- `c1-pr161-final-stat.txt`：diff stat
- `c1-pr161-meta.txt`：PR 元数据
- `c1-pr161-checks-final.txt`：GitHub 检查最终输出
- `c1-reviewer-verdict.md`：reviewer PASS 摘要
- `c1-focused-phpunit-final.log`、`c1-phpstan-final.log`、`c1-composer-audit-final.log`、`c1-pnpm-audit-artd-final.log`、`c1-premerge-fast-final.log`
- `x2-pr157-meta.txt`、`x2-commit51ee653-files.txt`
- `protected-and-related-prs.txt`
- `shots/`：空；无页面改动，不适用
