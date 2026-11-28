# RESULT — 12h-plugin-trust-root-1128

## 1. 结论

- 已完成本轮 12h / 10g 队列 1-7 的范围：HR1-a 信任根文档定稿 + HR1-b PackageOps 构建期标记判定。
- 已对 `main` 打开未合并 PR：**https://github.com/supdger/sandadmin/pull/127**
- PR 当前核实状态：`state=OPEN`、`mergedAt=null`、`mergeCommit=null`、`isDraft=false`。
- 没有合并、没有发布、没有产出生产包、没有运行 `tools/build-release.sh`。
- HR1-c（公钥内嵌+kid、离线吊销表、隔离目录先验后解、拒绝降级、反向依赖缺失、真实安装闭环）**没有完成，也没有冒充完成**；文档中已明确列为后续 HR1-c。

## 2. PR、分支与基线

| 项 | 值 |
| --- | --- |
| PR | https://github.com/supdger/sandadmin/pull/127 |
| PR number | 127 |
| state | OPEN，未合并 |
| base | `main` |
| branch | `feat/plugin-trust-root-1128` |
| head / commit | `eab418359bbc5095713dfa899c5b2c18b961132d` |
| 开工基线 SHA | `f1e7c5c8bca4229e00e696d828ead2ab80d49520` |
| 基线确认 | `main` 在开工时即 `f1e7c5c8bca4229e00e696d828ead2ab80d49520`，包含 #81 合入提交前缀 `f1e7c5c8` |
| 工作树 | `/Users/supdger/agent-work/assistant/12h-plugin-trust-root-1128/repo` |
| 提交 | `eab418359bbc5095713dfa899c5b2c18b961132d`，1 个提交，16 个文件 |

PR 状态核实 JSON 关键字段：

```json
{
  "number": 127,
  "state": "OPEN",
  "isDraft": false,
  "mergedAt": null,
  "mergeCommit": null,
  "baseRefName": "main",
  "headRefName": "feat/plugin-trust-root-1128",
  "headRefOid": "eab418359bbc5095713dfa899c5b2c18b961132d",
  "url": "https://github.com/supdger/sandadmin/pull/127"
}
```

开工前查过同范围开放 PR：没有发现只做“信任根定稿 + 构建期验签/判定”的仍开放 PR。#126 是威胁模型输入单，不是本范围实现单；没有合并 #126，也没有把 #125、#126 或其他未合并单合进本分支。

## 3. 实际模型记录

本轮主代理与所有子代理实际记录均为 `swe-2-1-high`。

证据：

- 主会话日志含：`model_input=swe-2-1-high resolved_model=SWE-2.1 resolved_model_uid=swe-2-1-high`。
- `~/.local/share/devin/cli/sessions.db` 当前会话 assistant 消息的 `generation_model` 统计：`swe-2-1-high`。
- 本轮用过的子代理记录逐项查询均为 `generation_model=swe-2-1-high`：
  - `c353703f`：实现；
  - `ee132974`：最终验证与复验；
  - `5e43d5c7`：10g/#109/#126 输入抽取；
  - `40aab237`：信任根文档措辞收口；
  - `3bdc8c64`：独立语义验收；
  - `0d7a76dd`：提交；
  - `202e680f`：push 与开 PR；
  - `8b48b648`：PR 已知 CI 状态补充。

未使用 Fable、Fusion、Opus、Ultrafast，也未使用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。

## 4. 信任根文档定稿内容

文档落在 PR 内：`server/docs/plugin-signing-keys.md`。

### 4.1 “插件等于完全信任”

落在 `server/docs/plugin-signing-keys.md:7-13`：

- 明确写出精确措辞“插件等于完全信任”；
- 插件是权限等同内核的完全受信代码；
- 宿主不提供插件沙箱，文档与对外口径不得暗示存在隔离；
- 签名只是“包来自受信来源且未被篡改”的准入证明；
- 验签失败一律拒绝，不解包、零写入。

### 4.2 谁持有签名私钥

落在 `server/docs/plugin-signing-keys.md:35-45`：

- 生产发布私钥由技术总监书面指定的一名密钥保管人持有；
- 保管人登记在受控密钥台账；
- 公开仓库文档不登记个人姓名，姓名与交接登记只写入受控台账；
- 私钥离线保管或放入 HSM/云 KMS；
- 仓库、CI、应用服务器、后台账号都不是生产发布私钥持有者；
- CI/构建环境只拿得到签名接口，拿不到私钥本体；
- 每次签名动作双人复核；
- 私钥永不进代码仓库、数据库、日志、Issue 或会话记录；
- 本仓不含生产签名私钥，也不含正式官方公钥；测试密钥不得充当正式信任根。

说明：公开仓库不暴露具体个人姓名是刻意的安全边界；“谁持有”的定稿口径是角色、授权链与受控台账，而不是把个人姓名写进公开仓库。

### 4.3 公钥怎么随版本分发

落在 `server/docs/plugin-signing-keys.md:15-23`：

- 官方验签公钥随内核发行版本内嵌分发；
- 每把公钥带 `kid` 与指纹；
- 公钥随内核制品一起受签名保护；
- 后台界面不提供新增、修改、删除入口；
- 部署方自有签名公钥只能经 CLI 加入本地信任白名单；
- 加入白名单必须记审计：操作人、时间、kid、公钥指纹；
- 验签按签名侧车文件携带的 `kid` 选钥；未知 kid、无 kid、不在信任根/白名单内都按验签失败处理。

### 4.4 轮换

落在 `server/docs/plugin-signing-keys.md:47-52`：

- 新公钥随内核版本下发；
- 新旧公钥并存一段窗口期；
- 窗口内任一未吊销受信公钥验签通过的包都可安装；
- 旧私钥停用即吊销，不再产生新签名；
- 轮换计划、执行人、窗口起止、完成确认全部写审计。

### 4.5 吊销

落在 `server/docs/plugin-signing-keys.md:54-58`：

- 吊销列表随内核更新下发，按 `kid` 生效；
- 验签时 kid 命中吊销列表即拒绝；
- 私钥疑似泄露：立即吊销该 kid、发安全公告、用新密钥重签受影响包；
- 疑似泄露密钥一律作废，不得沿用。

### 4.6 文档如实区分已实现与未实现

落在 `server/docs/plugin-signing-keys.md:75-87`：

已标为本轮实现一致：

- 构建期标记与 fail-closed 判定；
- 编译版禁安装/升级/卸载，环境变量不能放宽；
- 先验签后解包、验签失败一律拒绝；
- `signature_verified` 真值。

明确标为后续 HR1-c：

- 官方公钥内嵌内核发行包；
- 部署方公钥 CLI 白名单 + 审计；
- 签名带 kid、多密钥并存；
- 吊销列表随内核更新下发；
- 隔离目录安装闭环。

## 5. 依据的 #126 威胁模型条目

#126 当前仍 OPEN，head 固定为 `e32beec69c82d1da4e40be06b6ab99b8403f5f7b`。本任务只把 `server/docs/security/threat-models/packageops-supply-chain.md` 作为输入读取，没有修改 #126 的文档，也没有合并 #126。

使用的条目：

- 核心前提（#126 `TM:10-15`）：插件代码权限等同内核；没有插件沙箱；签名只是准入证明，不构成隔离。
- `TM:30-33`：信任根、审批、审计、发版门禁和回滚是唯一防线；防线在“装进来之前”。
- 资产清单 `TM:99-101`：签名私钥、官方验签公钥与信任根、吊销列表与 kid 映射。
- `PKG-INV-1`：未签名、签名不可读、公钥缺失、字节不符一律拒绝，不解包、零写入。
- `PKG-INV-2`：先验签后解包。
- `PKG-INV-3`：编译版/生产宿主不执行安装、升级、卸载。
- `PKG-INV-5`：`signature_verified` 如实记录，真验签通过才 true，allow-unsigned false。
- `PKG-INV-6`：官方公钥内嵌内核发行包，部署方公钥只经 CLI 加白名单并记审计。
- `PKG-INV-7`：任何环境变量都不能放宽生产判定；生产判定只认构建期标记。
- `PKG-S1`：伪造签名/私钥盗用/无信任根的风险；现有 Ed25519 防护与 kid/吊销/白名单缺口。
- `PKG-T1`：验签、inspect、unpack 同路径多次打开的 TOCTOU；该项归后续 HR1-c/隔离目录，不属于本轮已完成。
- `PKG-T2`：降级安装与插件目录/账本一致性；拒绝降级归后续 HR1-c。
- `PKG-R1`：安装/签名/加钥/轮换/吊销审计要求。
- `PKG-I2`：恶意插件外泄密钥是完全信任模型的必然推论；防线只能在准入。
- `PKG-D1`：zip bomb 与整读验签内存风险；SafeFs/上限不是本轮 12h 范围。
- `PKG-E2`：生产判定被环境变量放宽的威胁；这是本轮 HR1-b 直接对应的条目。
- `TM:348-367`：供 HR1-a 信任根定稿的 12 项输入清单，其中本轮落实的是信任根文档结构与生产判定点；公钥内嵌、吊销表、隔离目录、拒绝降级、SBOM/provenance 安装闸仍是后续项。

## 6. 构建期判定与验签实现

### 6.1 构建事实源

新增：

- `server/build-manifest.json`：源码检出为 `{ "build_kind": "development" }`。
- `server/src/Infra/BuildKind.php`：PackageOps 插件生命周期唯一构建形态判定点。

语义（`server/src/Infra/BuildKind.php:21-38`）：

- 只有文件存在、可读、JSON 可解码为数组，且 `build_kind` 严格等于 `development`，才不是 compiled；
- 文件缺失、不可读、坏 JSON、非对象 JSON、缺少 `build_kind`、未知值、大小写不一致，全部 fail-closed 按 compiled；
- 不读取 `APP_ENV` / `SAND_COMPILED`；环境变量不参与构建形态判定。

### 6.2 PackageGate / PackageExecutor 收口

- `PackageGate::compiled()` 委托 `BuildKind`（`server/src/Module/Package/PackageGate.php:29-36`）。
- `PackageGate::opsEnabled()` 先确认不是 compiled；只有未编译 development 下 `SAND_PACKAGE_OPS=1` 才打开网页申请通道（`PackageGate.php:38-45`）。
- `PackageExecutor::isLocked()` 只看注入的 build manifest（`server/src/Module/Package/PackageExecutor.php:386-390`）。
- `tools/package-ops` 传入 `server/build-manifest.json`。
- 编译版下安装、升级、卸载均在 gate 阶段拒绝；即使提供有效签名也拒绝，因为生产/编译制品没有安装通道。这满足并强于“编译版禁止安装未签名包”。

关于“全仓唯一判定点”的边界：本 PR 收口的是 #126 `PKG-E2` 所述 PackageOps 安装面中 `PackageGate` 读环境变量 vs `PackageExecutor::isLocked` 读标记文件的分叉。既有 `.sand-dev-build` / `DevBuild` 仍只服务开发免登录/MCP 剥离链；本 PR 没有把那条链扩大重构。文档措辞已限定为“PackageOps 插件生命周期的唯一判定点”。

### 6.3 Ed25519 与先验签后解包

- 算法保持 Ed25519 detached signature：`server/src/Module/Package/PackageSignature.php`。
- `PackageExecutor::applyPackage` 顺序保持为：构建闸 → `PackageSignature::checkPackage` → `PackageArchive::inspect` → 后续解包/落位（`PackageExecutor.php:219-232`）。
- 验签发生时 zip 目录项尚未解析，尚无写入；验签失败直接拒绝。

### 6.4 `signature_verified` 防假值

- 成功返回使用真实 `$signature['verified']`：`PackageExecutor.php:288`。
- `allowUnsigned` 只豁免“未提供签名”，并返回 `verified=false`：`PackageSignature.php:30-35`。
- 提供了签名但缺公钥、签名文件不可读、公钥不可读、字节不符，都进入问题清单并拒绝。
- 所有失败路径经 `fail()` 统一写 `signature_verified=false`（`PackageExecutor.php:429-431`）。
- 没有硬编码 true；测试密钥运行时生成，不落仓。

### 6.5 发布构建标记

`tools/build-release.sh` 只做发布副本改写与自检：

- `tools/build-release.sh:44-46`：`git archive` 导出后，在发布副本写入 `{ "build_kind": "compiled" }`；
- `tools/build-release.sh:87-98`：自检用 PHP `json_decode` 验证 manifest 确实为 `compiled`，否则 exit 1；
- 本任务按要求**没有运行** `tools/build-release.sh`，没有产出生产包。

## 7. 测试与本地验证证据

以下均为最终提交 `eab418359bbc5095713dfa899c5b2c18b961132d` 对应内容；其中完整门禁是在最终工作树状态跑完后才提交。

| 命令 | 退出码 | 关键输出 |
| --- | ---: | --- |
| `cd server && vendor/bin/phpunit --testsuite unit` | 0 | `OK (745 tests, 6968 assertions)` |
| `cd server && vendor/bin/phpstan analyse --no-progress` | 0 | `[OK] No errors` |
| `bash tools/pre-merge.sh --fast` | 0 | `全部门禁通过` |
| `git diff -U0 \| python3 .../naming_check.py code --allow naming-allow.txt --diff -` | 0 | 无 FAIL/WARN |
| `python3 .../naming_check.py code --allow naming-allow.txt server/src/Infra/BuildKind.php server/tests/Unit/Infra/BuildKindTest.php` | 0 | 无 FAIL/WARN |
| `git diff -U0 \| python3 .../naming_check.py terms tools/naming-terms.tsv --allow naming-allow.txt --diff -` | 0 | 无 FAIL/WARN |
| `python3 .../naming_check.py terms tools/naming-terms.tsv --allow naming-allow.txt server/build-manifest.json server/src/Infra/BuildKind.php server/tests/Unit/Infra/BuildKindTest.php` | 0 | 无 FAIL/WARN |
| `git diff --check` | 0 | 无输出 |
| `git diff --exit-code -- server/composer.lock` | 0 | 无输出 |

`pre-merge.sh --fast` 实际完整跑完，包含：PHP 语法、模块测试目录、契约一致性、危险函数扫描、dev-only 引用、TypePHP diff 扫描、strict-types 基线、PHPStan、deptrac、命名自查、baseline 只减不增、前端 `pnpm install --frozen-lockfile` / `tsc --noEmit` / `eslint` / `vitest`、PHPUnit unit。前端 vitest 输出：`125 passed (125)`，`536 passed | 2 skipped (538)`。这里的 `pnpm install --frozen-lockfile` 是仓库门禁脚本自身步骤，未改 lockfile、未升级依赖。

独立语义验收子代理另跑：

```bash
cd server && vendor/bin/phpunit --no-coverage \
  tests/Unit/Infra/BuildKindTest.php \
  tests/Unit/Module/Package/PackageGateTest.php \
  tests/Unit/Module/Package/PackageExecutorTest.php \
  tests/Unit/Module/Package/PackageSignatureTest.php \
  tests/Unit/Module/Package/PackageOpsTest.php
```

结果：`OK (59 tests, 314 assertions)`，exit 0。

关键行为测试覆盖：

- BuildKind 矩阵：development/compiled/未知值/大小写/缺字段/坏 JSON/非对象 JSON/missing/unreadable；
- 环境变量反向矩阵：`APP_ENV`、`SAND_COMPILED`、`SAND_PACKAGE_OPS` 组合不能改变 BuildKind 结果；
- `SAND_PACKAGE_OPS=1` 在 compiled/missing manifest 下无效；
- compiled + `SAND_COMPILED=0` + `SAND_PACKAGE_OPS=1` 仍拒绝 unsigned install；
- compiled 拒绝 signed install；
- compiled 拒绝 uninstall；
- missing manifest 拒绝 unsigned/signed/uninstall；
- 有效签名 install 后 `signature_verified=true`；
- 篡改包拒绝且 false；
- unsigned 放行 false；
- `allowUnsigned` 不拯救坏签名。

## 8. GitHub CI 当前状态与卡点

截至写 RESULT 时，#127 的远端状态不能只写“全部通过”：

1. `dependency-audit` 失败。
   - 失败原因：既有锁定 `twig/twig` 命中 2026-11-23/24/25 新公开 advisories。
   - 同一失败已在 `main` 基线提交 `f1e7c5c8bca4229e00e696d828ead2ab80d49520` 的 dependency-audit workflow 出现（run `46137841903`）。
   - 本 PR 未改 `server/composer.lock`；既有修复单是 OPEN 的 #125（`fix(deps): upgrade http-kernel and twig for audit`）。按本任务约束，没有合并 #125，也没有借本 PR 动 composer.lock。
2. `merge-gates` 同一 SHA 有两个事件：
   - `pull_request` run `46152230467`：success；其中快档 pre-merge pass（2m59s），phpunit/phpstan/security-regression pass。
   - `push` run `46152208471`：failure；失败点是前端 `src/pages/org/depts/DeptsPage.test.tsx` 的 Semi Tooltip `nodeType` 运行时错误。该文件不在本 PR diff 内，本 PR未改前端；同一 SHA 另一事件通过，表现为既有前端测试不稳定/环境差异。
3. 因此：本地最终 `tools/pre-merge.sh --fast` 已完整通过；远端 GitHub checks 不以“全部通过”表述，dependency-audit 与 push 事件快档失败均如实记录。

## 9. 对 10g HR1 / 1-7 的逐项回答

### 9.1 10g M-05 总表行

10g M-05 原文要点：插件供应链信任根缺 kid、吊销表、白名单；验签与解包之间有 TOCTOU；生产判定可能有多个点；没有拒绝降级。验收包括公钥内嵌带 kid、吊销表离线下发、生产判定只认构建期标记且环境变量不能放宽、隔离目录先验后解、拒绝降级与反向依赖缺失、文档写明“插件 = 完全信任，宿主不给插件做沙箱”。

逐项回答：

- 信任根/kid/吊销表/部署方白名单：**文档已定稿**；实现仍未完成，明确归 HR1-c。
- “插件 = 完全信任，宿主不给插件做沙箱”：**已写清**，本 PR 使用用户要求的精确措辞“插件等于完全信任”，并写明宿主无沙箱。
- 生产判定只认构建期标记、环境变量不能放宽：**已实现并有反向测试**。
- 隔离目录先拷、再验、再解：**未实现**，归 HR1-c。
- 拒绝降级、反向依赖缺失：**未实现**，归 HR1-c。
- 公钥内嵌、kid 签名信封、离线吊销表：**未实现**，归 HR1-c。

所以本轮只能结论为：**M-05 中 HR1-a/HR1-b 部分完成；M-05 全部验收与 HR1-c 未完成**。

### 9.2 10g HR1-a

原文要点：信任根、kid、吊销表、部署方白名单定稿；写明“插件 = 完全信任，宿主不做沙箱”；依赖 PackageOps 威胁模型。

回答：**本任务范围内完成**。信任根文档已定稿，且以 #126 PackageOps 威胁模型为输入。10g 提到 v4 顶层和插件安装说明；本仓当前没有可编辑的 v4 顶层总设计文件，且任务明确不要重开总设计。本 PR 把 v4:405“信任根细则待定”对应的仓内放行文档 `server/docs/plugin-signing-keys.md` 定稿；插件 skill 原有口径也已是“插件是完全受信代码，等同内核、无沙箱”。没有为凑字面去重写同步分发的 `.agents/skills` 副本。

### 9.3 10g HR1-b

原文：生产判定只认构建期标记文件，全仓只留一个判定点；反向测试证明环境变量放宽不了。

回答：**按 #126 PKG-E2 的 PackageOps 语境完成**。

- PackageGate 与 PackageExecutor 在插件生命周期安装面上统一委托 `BuildKind`；
- 环境变量不能放宽；
- 反向测试已覆盖；
- 文档明确该判定点是 PackageOps 插件生命周期唯一判定点。

边界：`.sand-dev-build` / `DevBuild` 仍服务开发免登录/MCP 剥离链；它不属于 #126 PKG-E2 指出的 PackageGate vs PackageExecutor 分叉。本轮按严格范围没有把开发免登录/MCP 链一起重构。

### 9.4 10g HR1-c

原文：公钥内嵌并带 kid、离线吊销表、隔离目录先验后解、拒绝降级和反向依赖缺失；安装闭环验收等建库。

回答：**未做，且明确未做**。这不是本轮 12h / 队列 1-7 范围；RESULT 不把它写成完成。

### 9.5 10g 队列 1-7

原文：`HR1-a 信任根定稿 + "插件 = 完全信任"写明（文档）→ HR1-b 构建期标记判定`，依赖 1-5 的 PackageOps 威胁模型、1-1，`a → b 串行`。

回答：**已完成并开 PR #127**。执行顺序是先定稿文档，再落地构建期判定；PackageOps 威胁模型来自 OPEN 的 #126 head，按任务授权只读使用。

### 9.6 10g 队列 2-10

原文：`HR1-c 供应链安装闭环验收（+ #94/#97 真实库验证）`，依赖 1-7。

回答：**未做**。它是后续队列，不属于本轮；未建库、未做真实安装闭环。

### 9.7 10g M-01 / SBOM / provenance

回答：本 PR 没有实现 SBOM/provenance，也没有把它写成完成。M-01 属 HR3/门禁与发版产物范畴。当前远端 `dependency-audit` 失败反而说明供应链审计仍在生效；失败原因是 main 既有 Twig 锁定依赖命中新公开 advisories，不是本 PR 引入。

### 9.8 10g M-22 / migrations 拒收闸

回答：未做。迁移执行器与“执行器未实现前拒收带 migrations 的包”不属于本轮 12h；未建库、未做 12i/SafeFs，也未做迁移执行器。

## 10. 对 #109 清单涉及编号的逐项回答

#109 已 merged，merge commit `e325e0ef0c32bfa9e3237acd6b383f588fb9951a`。核实过本地 `origin/main:.agents/skills/sandadmin1x-design-standard/SKILL.md` 与 #109 head blob一致。

先说明：#109 没有“供应链 / 信任根 / 吊销 / SBOM / provenance / 构建部署完整性”的专门条目；这些依据来自 10g 与 #126。#126 `PKG-E2` 也明确写“构建/部署完整性在 #109 无对应条目”。

### X3 — 密钥

#109 要点：密钥管理有接口、可轮换、不明文落库；包括插件签名密钥管理。

回答：**部分落实**。本 PR 定稿了插件签名密钥的持有、分发、轮换、吊销与不明文入库/入仓策略；代码只完成构建期判定，不实现密钥管理接口、内嵌公钥、kid、吊销列表或 KMS/Vault。未实现部分明确归 HR1-c。

### E2 — 插件隔离

#109 要点：插件权限、连接、前端、契约边界和冲突检查；不做资源配额。

回答：**部分落实**。本 PR 把“插件等于完全信任、宿主无沙箱”写穿，避免把 E2 误解成运行期隔离；并收口插件安装面的构建期准入闸。契约冲突检查、连接预算、拒启用清单、依赖审计等不是本轮范围。

### X2 — 审计

#109 要点：审计不可抵赖、防篡改、留存有下限。

回答：**文档层面落实要求，实现层面部分缺失**。信任根文档要求部署方加公钥、轮换、吊销全部记审计；本 PR 没有实现白名单审计载体，审计防篡改也未在本轮改动。该缺口在文档和 #126 `PKG-R1` 中保持开放。

### O1 — 日志

#109 要点：结构化日志、request_id 贯穿、留存分级。

回答：**间接口径，不由本 PR 新增实现**。本 PR 没有新增日志链，也没有改变 request_id 行为；现有生命周期网页入口继续使用 request_id。加公钥/轮换/吊销的审计实现仍属后续。

### Q3 — 契约

#109 要点：OpenAPI 是唯一契约来源，构建期派生路由/权限/MCP/TS/测试骨架，`x-error-codes` 等扩展字段进契约。

回答：**不涉及新增契约**。本 PR 未改 `contract/openapi.yaml`，未新增错误码，未新增用户可见 API；pre-merge 的契约一致性检查通过。

### E3 — 国际化

#109 要点：界面文案进 i18n 接口，1.0 中文包，不散落硬编码。

回答：**符合本轮约束**。本 PR 未改前端，未新增界面文案，未新增用户可见 API 错误文本；改动主要是后端内部注释、CLI/构建脚本、测试与文档。既有后端中文问题串不是本 PR 新增，本轮也没有扩大硬编码面。

### M3 — 升级回滚

#109 要点：迁移 expand/contract，生产回滚只切旧制品。

回答：**不作为本轮完成项**。本 PR 保留 PackageExecutor 既有失败回滚/journal 语义，但没有实现拒绝降级、迁移 expand/contract 或生产回滚机制；相关降级与安装闭环归 HR1-c/后续迁移工作。

### M5 — 数据迁移

#109 要点：大表在线变更、限速、暂停、分片批量记账。

回答：**不涉及**。本 PR 不实现插件 migrations 执行器，不改数据库，不建库；#126 `PKG-T3` 的迁移脚本风险仍开放。

### X1 — 鉴权

#109 要点：统一身份链、权限码、人机身份分离、高危 sudo。

回答：**不属本轮实现**。本 PR 未接通生产身份链、未实现 sudo 二次验证；#126 `PKG-E1` 仍依赖 HR4 身份链。本 PR 只保证编译版下安装面无通道、未编译 development 下 `SAND_PACKAGE_OPS=1` 只是网页申请通道开关。

### A8 — 背压

#109 要点：过载显式拒绝、队列有上限。

回答：**间接口径，未实现 zip bomb 上限**。A8 在 #126 主要被 `PKG-D1` 引用；zip bomb/上传内存放大不是本 12h 范围，归 SafeFs/后续资源上限工作。

### P6 — 常驻内存安全

#109 要点：请求间无状态泄漏、内存水位有界、到量到线重启。

回答：**间接口径，未实现大文件流式验签/内存上限**。当前 Ed25519 验签仍按既有实现整读 zip 字节；该风险在 #126 `PKG-D1` 已列，未在本轮冒充修复。

### G1 — 分环境配置、热更新与配置中心

#109 要点：分环境隔离、敏感项进密钥接口、热更限清单。

回答：**间接符合但不完成密钥接口**。本 PR 的关键安全收益恰恰是构建形态不再由 `APP_ENV` / `SAND_COMPILED` 等环境变量决定；`SAND_PACKAGE_OPS` 只保留为未编译 development 的显式申请通道开关。敏感项进密钥接口不是本轮实现。

## 11. 范围与 hygiene 核对

- 前端 tracked 文件：未改。`git diff --name-only -- web sandadmin-artd` 为空。
- `server/composer.lock`：未改；`git diff --exit-code -- server/composer.lock` exit 0。
- 数据库：未建库、未启库、未跑 migration。
- integration tests：未运行；只做了必要源码适配以匹配新门禁语义。
- 慢档 PostgreSQL 测试：未修、未跑。
- 豁免/白名单/baseline：未新增、未修改。
- `tools/build-release.sh`：未运行；只静态审查并 `bash -n` 通过。
- 生产包：未产出。
- 合并/发布：未合并、未发布。
- push：普通 push；未 force push、未 `--force-with-lease`、未 `--no-verify`。
- `git add`：精确路径 stage，未用 `git add -A` / `git add .`。
- #125/#126：未合并、未改动其分支内容。
- `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`、`Devin中文.app`、其他队列工作树：未触碰。
- 服务：未启动本地服务，未使用 19100-19199 以外端口。
- 秘密：未读取秘密；未发现或提交私钥/密钥文件。

环境副作用说明：为跑仓库门禁，`pre-merge.sh --fast` 按其脚本自身步骤执行了 `web` 的 `pnpm install --frozen-lockfile`，会产生/使用 ignored 的 `web/node_modules`；lockfile 未变。此前 `composer install` 的既有 skeleton 行为可能创建/刷新 ignored 的 `sandadmin-artd/.env`；该文件未被读取、未提交、不在 PR 内。

## 12. PR 文件清单

新增：

- `server/build-manifest.json`
- `server/src/Infra/BuildKind.php`
- `server/tests/Unit/Infra/BuildKindTest.php`

修改：

- `server/docs/plugin-signing-keys.md`
- `server/src/Module/Package/PackageExecutor.php`
- `server/src/Module/Package/PackageGate.php`
- `server/src/Module/Package/PackageOps.php`
- `server/src/Module/Package/PackageSignature.php`
- `server/tests/Integration/Module/Org/OrgFlowTest.php`
- `server/tests/Integration/Module/Package/PackageContractLifecycleTest.php`
- `server/tests/Integration/Module/Package/PackageOpsTest.php`
- `server/tests/Unit/Module/Package/PackageExecutorTest.php`
- `server/tests/Unit/Module/Package/PackageGateTest.php`
- `server/tests/Unit/Module/Package/PackageOpsTest.php`
- `tools/build-release.sh`
- `tools/package-ops`

Integration test 修改原因：旧测试用 `APP_ENV` / `SAND_COMPILED` 构造生产/编译状态；新契约下这些环境变量不参与 PackageOps 构建形态判定，因此必须适配。这不是修慢档 PostgreSQL 测试，也未运行它们。

## 13. 独立验收结论

独立验收子代理 `3bdc8c64`（未参与实现，`generation_model=swe-2-1-high`）结论：**PASS**。

其关键判断：

- 文档覆盖私钥持有、公钥分发、轮换、吊销、“插件等于完全信任”，且未冒充 HR1-c；
- BuildKind/PackageGate/PackageExecutor 语义满足 fail-closed、环境变量不可放宽、编译版拒绝安装/升级/卸载；
- 验签先于 zip inspect/unpack；
- `signature_verified` 无假 true；
- `tools/build-release.sh` 静态顺序正确；
- 测试覆盖足够支持 HR1-b；
- `.sand-dev-build` / `DevBuild` 不构成本轮 HR1-b 失败，因为本 PR 收的是 #126 PKG-E2 指向的 PackageOps 安装面分叉；
- 未发现前端、composer.lock、baseline/豁免、密钥入库问题。

非阻塞残余风险：

- `tools/package-ops check` 是只读检查，不过构建闸；
- `recover` 也不是 install/upgrade/uninstall，目前不过构建闸；若未来要求 compiled 下任何 PackageOps 文件变更都禁止，应另补闸与测试；
- build manifest 是运行期文件，能改写部署文件的攻击者本来已有高权限；更强制品完整性/provenance 链属后续；
- 失败路径 `signature_verified=false` 是保守低报，不是假 true；若未来要区分“密码学验签事实”和“最终接受状态”，需另定字段语义。

## 14. 卡点与未完成项

1. HR1-c 未完成：公钥内嵌+kid、离线吊销表、隔离目录先验后解、拒绝降级、反向依赖缺失、真实安装闭环都未做。
2. 真实库/integration validation 未做：按任务约束未建库、未启库、未跑 integration tests。
3. 远端 `dependency-audit` 失败：main 基线已失败的 Twig advisory 问题；本 PR 不能改 composer.lock，也不能合并 #125。
4. 远端 push 事件快档有一次前端 `DeptsPage.test.tsx` Semi Tooltip `nodeType` 失败；同一 SHA 的 pull_request 事件通过，且本 PR 未改前端。按约束未修前端。
5. `.agents/skills` 仓库副本与上游在开工前已存在 skill-sync mismatch；本任务没有同步或重写这些副本。
6. ignored 的 `sandadmin-artd/.env` 可能因 composer skeleton 被创建/刷新；未读取、未提交、不在 PR 内。

## 15. 最终状态

- PR #127 已开且未合并：https://github.com/supdger/sandadmin/pull/127
- 本地工作树干净，分支与远端一致。
- 本地要求项 unit、phpstan、`tools/pre-merge.sh --fast`、naming 已跑通。
- 未合并、未发布、未出生产包、未改前端 tracked 文件、未动 composer.lock、未建库。
