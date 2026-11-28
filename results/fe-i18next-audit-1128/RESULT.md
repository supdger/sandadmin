# RESULT — fe-i18next-audit-1128

日期：2026-11-28  
任务目录：`/Users/supdger/agent-work/assistant/fe-i18next-audit-1128/`

## 最终结论

**未开 PR、未推送、未合并。任务按原第 2/4 步的停止条件结束，并且独立验收进一步发现决定性阻断：当前按指定做法做出的 i18next@20.6.1 patch 只修到 npm 休眠依赖副本，未修到 wangeditor dist 中真实运行的 vendored i18next 副本。需要总监裁定下一步，不能把本任务写成已完成或第一批检查全通过。**

本地保留一个未推送候选提交，供总监决策后直接续用或废弃：

- repo：`/Users/supdger/agent-work/assistant/fe-i18next-audit-1128/repo`
- 分支：`fix/fe-i18next-audit-1128`
- 本地提交：`b1ff1d753f494f84f270bb536d898a9b27ba94f1`
- 开工基线 SHA：`f1e7c5c8bca4229e00e696d828ead2ab80d49520`（即 origin/main，含 #81 合入提交 `f1e7c5c8`）
- 父提交：`f1e7c5c8bca4229e00e696d828ead2ab80d49520`
- 远端分支：`fix/fe-i18next-audit-1128` 不存在
- PR：无

## PR 状态

- PR 完整 URL：**无（未开单）**
- state：**无（不存在）**
- `gh pr list --repo supdger/sandadmin --state open --head fix/fe-i18next-audit-1128 --json ...` 输出：`[]`
- `git ls-remote origin refs/heads/fix/fe-i18next-audit-1128`：无输出

未开单原因有两层：

1. 原任务第 2 步明确规定：若 `pnpm audit --prod` 仍按版本号报红，写证据并停下等总监定；实际两端仍红。
2. 独立验收进一步证明：即使忽略版本号审计问题，当前 patch 也没有覆盖真实运行时代码路径，不能作为有效安全修复交付。

推送前同类 PR 核查结论：没有已存在、只修本处前端 i18next 审计的未合并 PR。最接近的 #121 只是在 body 记录该审计失败为既有项；#125 是后端 composer.lock 依赖修复单，未并入本分支。

## 实际使用模型

- 主 Agent：启动日志 `~/.local/share/devin/cli/logs/devin_20261128-041716_96632.log` 第 12 行附近记录 `model_input=swe-2-1-high resolved_model=SWE-2.1 resolved_model_uid=swe-2-1-high`；本任务 `model.txt` 也是 `swe-2-1-high`。
- 子 Agent：均按 `swe-2-1-high` 档案派发；未使用 Fable、Fusion、Opus、Ultrafast，也未使用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。
- 使用档案：`dv-scout`（仓库/PR 核查）、`dv-scout`（wangeditor/i18next 证据调研）、`dv-implementer-sonnet`（实施与 override 备选评估）、`dv-verifier`（独立验收）、`dv-verifier-swe`（vendored 窄范围复核；已返回并独立确认 vendored runtime 阻断）。

## wangeditor 维护状态与 i18next 补丁线证据

结论：**没有找到仍在维护、已改用 i18next >=26.3.4、可直接升级的 wangeditor 版本。**

证据摘要：

- 原 `@wangeditor/editor` npm latest 为 `5.1.23`，发布时间 `2022-11-14T02:27:31.223Z`；`@wangeditor/core` latest 为 `1.1.19`，同一时间，依赖声明为 `i18next: ^20.4.0`。
- 原 scope 全部已发布 core 版本中，引入 i18next 后长期保持 `^20.4.0`，不会自然解析到 26.x。
- 维护中的社区 fork `@wangeditor-next/editor@6.7.0`（2026-11-19）存在，但 `@wangeditor-next/core@6.7.0` 仍声明 `i18next: ^23.0.0`，也不会解析到 `>=26.3.4`；且包名替换加 5.x→6.x 属不兼容大版本升级，不是本任务允许的直接升级。
- GHSA-6jcc-5g8w-32mx / CVE-2026-63402：影响 `i18next <26.3.4`，首个修复版本 `26.3.4`；官方修复提交 `642137b7786d83661ec3ee53027798dc4b81d30a`，核心为把 `deepExtend` 中的 `prop in target` 改成 `Object.prototype.hasOwnProperty.call(target, prop)`。
- i18next 20.x 最后一版为 20.6.1，没有官方 20.x 回移版。

## 本地候选补丁内容

候选提交 diff 严格只有 6 个文件：

```text
A  sandadmin-artd/patches/i18next@20.6.1.patch
M  sandadmin-artd/pnpm-lock.yaml
M  sandadmin-artd/pnpm-workspace.yaml
A  web/patches/i18next@20.6.1.patch
M  web/pnpm-lock.yaml
M  web/pnpm-workspace.yaml
```

处理方式：

- 两端新增同一份 `patches/i18next@20.6.1.patch`，文件逐字节一致，hash 均为 `788a55a405cbf644cef2dd1203d6dbe8997dde999c93412f74618b1cc0c8633c`。
- 两端 `pnpm-workspace.yaml` 均新增 `patchedDependencies: i18next@20.6.1: patches/i18next@20.6.1.patch`。
- 两端 lockfile 仅新增/应用同一 `patch_hash`，未用 overrides 强拉 26.x。
- patch 对独立 npm `i18next@20.6.1` 包内 6 份运行产物做同一处官方语义回移植：`prop in target` → `Object.prototype.hasOwnProperty.call(target, prop)`，覆盖 `dist/cjs`、`dist/esm`、UMD、根 UMD 及两份 minified 副本。
- web 直接依赖 `i18next@26.5.12` 未受影响；补丁 key 精确限定 `i18next@20.6.1`。
- 未新增豁免、白名单或 baseline；未改 `package.json` 直接依赖；未改业务源码。

对独立 npm i18next 副本的行为验证：未补丁 20.6.1 可被 `{hasOwnProperty:{call:'corrupted'}}` 破坏 `Object.prototype.hasOwnProperty.call`；补丁后两端实际安装副本不再破坏原型，攻击键作为普通自有数据拷贝，正常嵌套合并不变。

## 决定性阻断：patch 未覆盖 wangeditor  vendored runtime

独立验收结论为 **FAIL / 必须返工**，报告见 `VERIFICATION_REPORT.md`。关键事实：

1. `@wangeditor/editor@5.1.23` 的 `dist/index.js` / `dist/index.esm.js` 不外部 require/import npm `i18next`，而是把 i18next 20.x 代码 vendored 内联进自己的 dist。
2. `@wangeditor/core@1.1.19` 的 dist 也同样内联 i18next；npm manifest 里的 `i18next` 依赖在这些打包产物运行路径中是休眠副本。
3. wangeditor 公开 API `i18nAddResources` 内部硬编码 `addResourceBundle(..., true, true)`，正是 advisory 所述 deep+overwrite 触发形态。
4. 在当前候选安装状态下，经真实入口 `@wangeditor/editor.i18nAddResources()` 调用攻击载荷，web 与 sandadmin-artd 两端仍复现 `TypeError: Object.prototype.hasOwnProperty.call is not a function`。
5. 因此：候选 patch 满足“修 npm 锁定 i18next@20.6.1”的字面动作，但**不能消除真实 wangeditor 运行路径中的同型漏洞**。

补充范围事实：在 `web/src` / `sandadmin-artd/src` 业务源码中未检出直接调用 wangeditor `i18nAddResources`；`web/src/plugins/registry.ts` 有一处对 web 直接 i18next 实例调用 `addResourceBundle(..., true, true)`，但该实例已是 `26.5.12` 修复版。wangeditor 生态包自身会用静态语言包调用 `i18nAddResources`。实际可利用性取决于是否存在把攻击者可控数据喂给 wangeditor `i18nAddResources` 的路径；这需要总监/后续安全任务裁定，不由本轮擅自扩大范围。

## 两端 `pnpm audit --prod` 结果

### 候选 patch 状态

`sandadmin-artd`：EXIT=1，1 条 moderate：

- `i18next` / GHSA-6jcc-5g8w-32mx / vulnerable `<26.3.4` / patched `>=26.3.4` / 路径经 `@wangeditor/editor` → `@wangeditor/core` → `i18next`（输出显示 16 条路径）

`web`：EXIT=1，4 条：

- `i18next` moderate / GHSA-6jcc-5g8w-32mx / `<26.3.4` → `>=26.3.4` / 经 wangeditor 嵌套路径（输出显示 17 条路径）
- `dompurify` low / GHSA-c6gr-qvv4-5v3f / `<=3.4.16` → `>=3.4.17`
- `dompurify` low / GHSA-cg2g-xh64-v4q7 / `>=3.4.4 <=3.4.16` → `>=3.4.17`
- `dompurify` low / GHSA-mrv2-3pqr-j5jr / `<=3.4.16` → `>=3.4.17`

原始文件：

- `audit-artd-baseline.txt`
- `audit-artd-patched.txt`
- `audit-web-baseline.txt`
- `audit-web-patched.txt`

关键解释：`pnpm audit` 按 registry 版本公告判定，不识别 `patchedDependencies`；即使独立 npm 副本已被 patch，版本号仍是 20.6.1，所以仍报红。按任务要求未加忽略/白名单，未改用其他做法冲绿。

### 强升 26.x 备选评估（只在临时副本，未进候选改动）

按第 3 条，在 `override-probe/` 临时副本评估过窄范围 override `'@wangeditor/core>i18next': '26.5.12'`，未提交、未推送、未写入候选分支。

结果：

- artd：`pnpm audit --prod` 变为 `No known vulnerabilities found`，EXIT=0。
- web：i18next 条目消失，只剩上述 3 条 dompurify low，EXIT=1。
- web 编辑器相关 vitest 5 文件 15 测全过，`tsc --noEmit` 通过；jsdom 最小冒烟可加载编辑器模块、i18n 回环正常；artd `node --test` 38/38 通过。
- 但现有 `WangEditor.test.tsx` mock 掉编辑器本体，不能证明真实浏览器运行时兼容。
- 更重要：override 同样只改 npm 休眠副本，不能修 wangeditor vendored runtime；因此不建议把 override 当作真正修复，只把它作为“版本号合规但风险未闭环”的备选证据。

证据：`probe-evidence-override26.md`、`audit-web-override26.txt`、`audit-artd-override26.txt`、`test-web-editor-override26.txt`、`probe-web-tsc.txt`、`probe-artd-nodetest-tail.txt`、`probe-web-editor-vitest-tail.txt`。

## 前端测试与快档门禁

- `cd web && pnpm test`：125/125 test files 通过，536 passed + 2 skipped，EXIT=0。证据：`test-web-vitest.txt`。
- 独立复跑 `cd web && pnpm vitest run src/routes/guards.test.tsx`：8/8 通过，EXIT=0（见 `VERIFICATION_REPORT.md`）。
- `cd sandadmin-artd && node --test src/views/plugin/sandpackage/install/*.test.ts`：38/38 通过，EXIT=0。证据：`test-artd-nodetest.txt`。
- `bash tools/pre-merge.sh --fast`：全部门禁通过，EXIT=0；其中包括 frozen-lockfile 安装、web typecheck/eslint/vitest、PHPUnit unit 737 tests / 6877 assertions OK 等。证据：`pre-merge-fast.txt`。

这些测试说明候选依赖补丁没有破坏既有前端/快档测试；它们**不否证**上面的 vendored runtime 阻断，因为编辑器本体在 jsdom 测试中被 mock。

## 「强制改密页」偶发项

未做测稳代码改动。原因：主任务已在审计停止条件下收口，且该偶发项不是本任务主目标。当前证据中 `src/routes/guards.test.tsx` 8/8 通过，全量 web vitest 536 passed + 2 skipped；未复现 pull_request 实例中的「强制改密页」失败。

## 禁止项与边界自查

- 是否改业务功能：**否**
- 是否改 `server/composer.lock`：**否**（`git diff origin/main...HEAD -- server/composer.lock` 为 0 行；`server/` diff 为 0）
- 是否并入或改动未合并 #125：**否**（#125 分支不是 HEAD ancestor）
- 是否建库/启库：**否**
- 是否合并/发布/生产包：**否**
- 是否推送：**否**
- 是否强推、`reset --hard`、`--force`、`--force-with-lease`、`--no-verify`、`git add -A`：**否**
- 是否新增豁免、白名单或 baseline：**否**
- 是否使用 overrides 写入候选：**否**（仅在 `override-probe/` 临时副本做评估，未进候选）
- 是否触碰 `11b-threat-model-1128/`、#125 工作树、`/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`：**否**
- 是否读取秘密：**否**

## 卡点与需要总监裁定的事项

1. **审计口径卡点**：`pnpm audit --prod` 不识别 patchedDependencies，候选 patch 状态下仍按 `i18next@20.6.1` 版本号报红。是否接受“实际代码已补但 audit 红”的状态，或批准其他审计口径/豁免机制，需总监定；本轮未擅自加豁免。
2. **更阻断的技术卡点**：真实 runtime 是 wangeditor dist 内 vendored i18next，不是 npm 休眠副本。若要真正修复，需要另行授权评估是否 patch `@wangeditor/editor` / `@wangeditor/core` dist 内嵌 deepExtend（至少 CJS/ESM 产物），或者论证输入均为静态语言包、攻击者不可控并按已知风险接受。
3. **override 不是推荐解**：强升 26.x 可让 artd audit 变绿、web i18next 条目消失，但不能修 vendored runtime，还会带来跨 6 个 major 的兼容不确定性；本轮不建议用它冲绿。
4. **web 既有 dompurify low ×3**：与本任务无关，未处理；修复线为 `>=3.4.17`，需另行立项并受 minimumReleaseAge/依赖审查约束。
5. 若总监决定接受或续用当前本地候选，分支与提交已在本地保留；若决定改 patch vendored runtime，建议不要直接推送当前候选为“修复完成”，应先返工并重跑端到端攻击验证、audit、vitest、artd node:test 与 `tools/pre-merge.sh --fast`。

## 证据文件

- `IMPLEMENTATION_REPORT.md`：实施与 override 备选评估报告
- `VERIFICATION_REPORT.md`：独立验收报告，结论 FAIL / 必须返工
- `audit-*.txt`：两端 baseline、patched、override 状态的 `pnpm audit --prod` 原始输出
- `test-web-vitest.txt`：web 全量 vitest
- `test-artd-nodetest.txt`：artd node:test
- `pre-merge-fast.txt`：快档门禁完整输出
- `probe-evidence-override26.md`：强升 26.x 备选评估与 vendored 发现
- 本地候选 repo：`repo/`
- 临时评估副本：`override-probe/`（detached、零提交；仅为证据保留）
