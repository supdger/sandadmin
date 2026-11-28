# RESULT — 12i 统一安全文件操作（12i-safefs-1128）

## 状态：已完成实现、独立验收通过、已推送并对 main 开未合并 PR

- PR：<https://github.com/supdger/sandadmin/pull/128>（number 128，state OPEN，isDraft false，mergedAt null）
- base：`main`；head：`feat/safefs-1128`；head/remote SHA：`5900de1e0792cc5e263ce8f6a45812735a2e47c9`
- 当前仅开单未合并；未发布、未 tag、未出生产包。

**返工记录（独立验收不通过后的修复）**：验收者伪造 zip 中央目录 uncompressed size（实际 600MiB 零字节、声明篡改为 100），生产默认上限下实跑证据 `written_exists=yes size=629145600 declared_size=100`——原实现 `limitProblems()` 与 `writeEntryStreamed()` 只信声明值，`writeStream` 无实际字节硬切断，本文件此前「声明说谎也写不超」的陈述当时是**假的**，现已修复为真。返工提交：`572d13021f1c371ea6680c9ed0d805abd0e7e66d`（普通 commit，保留前一提交历史，未 amend）。

- 分支：`feat/safefs-1128`（本任务新建；新建时无远端/本地同名复用，现已推送远端）
- 提交完整 SHA：`5900de1e0792cc5e263ce8f6a45812735a2e47c9`（第二轮返工，HEAD）← `572d13021f1c371ea6680c9ed0d805abd0e7e66d`（第一轮返工）← `8d6be9e5f9342e6043c9e35148ffa6e00ac1ffe2`（首版实现）
- 开工基线 SHA：`f1e7c5c8bca4229e00e696d828ead2ab80d49520`（origin/main HEAD，即 #81 合入提交 `f1e7c5c8` 本身，`git merge-base --is-ancestor f1e7c5c8 origin/main` 通过）
- 工作区：`/Users/supdger/agent-work/assistant/12i-safefs-1128/repo`（clone supdger/sandadmin，未碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`）
- 实际模型：主代理 sessions.db `generation_model` = `swe-2-1-high`；子代理 13c987e4、42174143、4c4e5ad6、4ea59c1f、6924d420、f6ad04be 的 sessions.db `generation_model` 均为 `swe-2-1-high`
- 重复 PR 预检：`gh pr list --state open`（16 个开放 PR：#79/#95/#96/#113–#126）无一属于「公共 SafeFs + 上传/PackageOps 解包改走它 + 三类反例」范围；无 safefs 同名分支。未重复开发。
- 未合入任何未合并单（#125/#126 等）；仅从 `pr126` 引用读取威胁模型作为输入，未改 #126 任何文档。

**第二轮验收返工（commit 5900de1，6 文件 +237/-47）**：第二轮独立验收仍不通过，三项阻断及修复——

1. **压缩比分母伪造就绕过**：验收者只改 comp_size（985→30000）不改 zip 实际字节，ZipArchive 照常完整解压（deflate 流自带结束标记），实测 `inspect=[] unpack=succeeded bomb_written_bytes=1000000`、端到端 `result=ok stage=done`。**修复口径：压缩比 = archive amplification = 实际解出总字节 / zip 文件真实字节数（`filesize($zipFile)`，隔离副本的真实大小）**。zip 头部任何尺寸字段（comp_size/uncomp_size）都不再作安全分母；预检（声明值快速路径）与解包递增复核同口径。padding 真实增大输入文件体积时按该口径允许稀释——这是验收明确的口径而非漏洞：膨胀输入本身有传输/存储成本，且 padding 用例同时是辨别性证据（若分母误用 comp_size 合计该用例必被拒）。
2. **根 manifest 不计入预算**：验收者伪造 manifest 声明尺寸后实测 cap=4096 下落盘 14037 字节且成功。修复：manifest 实际字节计入同一 `max_total_bytes`（预算检查先于写出）；`SafeFs::writeBytes` 增加可选 maxBytes 直通 `writeStream` 硬切断并返回写入字节数（调用方兼容）；manifest 声明/实际复核（`statName` size vs 实读字节）；写出后按 amplification 递增复核。检查顺序为预算→写出→比例→尺寸复核，使三类反例各自可断言。
3. **pre-merge naming FAIL**：`FailMidwayStream` 注释「用于证明…」触废话开头规则，按规范重写，未加豁免。注意 pre-merge 命名 diff 口径是 `origin/main...HEAD` 树对树，修复须提交后才反映——最终 HEAD 上 pre-merge exit 0 证据见下。

第二轮新增测试：`testForgedCompSizeRejectedByAmplification`（只伪造 comp、生产默认上限即拒）、`testInstallRejectsForgedCompSizeBomb`（端到端拒装零写入）、`testPaddingDilutesAmplificationRatio`（归档注释 60000 字节真实 padding 稀释后按口径通过，辨别 comp 分母实现）、`testForgedManifestSizeCountsIntoBudget`（伪造声明 cap 4096 拒+清理）、`testForgedManifestSizeMismatchRejected`、`testLegitManifestWithinBudgetAccepted`（合法不误伤）。

## 第一轮返工修改（commit 572d130，7 文件 +354/-18）

| 文件 | 要点 |
| --- | --- |
| `server/src/Infra/File/SafeFs.php` | `writeStream` 增加可选 `?int $maxBytes`：逐块累计真实写出字节，再写一块就越限即中止——不越过上限、不落位、回收临时文件，按 `SAFEFS_SIZE_EXCEEDED` 拒绝。调用方不能靠源自称尺寸预估 |
| `server/src/Infra/File/SafeFsException.php` | 新增 `SIZE_EXCEEDED = 'SAFEFS_SIZE_EXCEEDED'` 错误码 |
| `server/src/Module/Package/PackageArchive.php` | 解包上限改为按**实际解压字节**执法：① 总大小剩余额度（`maxTotalBytes - totalBytes`）传入 `writeStream` 作硬切断，声明值只剩快速预检作用；② 压缩比按累计实际解压字节对照全包声明压缩尺寸（`compressedBytesTotal`，验收当时指定口径；当时附注「压缩尺寸决定 zip 数据布局，伪造它解压本身即失败」——**该判断随后被第二轮验收证伪，最终口径见第二轮 archive amplification**；为零而实际解压出字节按异常拒）递增复核，每条写完即查；③ 单条写完复核 `written !== declared` 即按异常包拒绝。`SIZE_EXCEEDED` 转译成「解压总大小超过上限（按实际解压字节硬切断）」保持 problems 诊断口径 |
| `server/tests/Support/PackageKit.php` | +`forgeEntrySize`：机械改写 zip 本地头与中央目录里指定条目的 uncompressed size 字段（内容不变、CRC 仍合法），模拟验收者的伪造手法；无新依赖 |
| `server/tests/Support/FailMidwayStream.php`（新） | 可读但中途失败的测试流 wrapper（`sandtest-fail://`）：首读给真实字节、其后 `stream_read` 返回 false |
| `server/tests/Unit/Infra/File/SafeFsTest.php` | `testWriteFailureCleansTemp` 重写：用 FailMidwayStream 真实覆盖「临时文件已创建、已写部分内容后中途失败」的回收路径（旧版用已关闭流，在 is_resource 前置检查即失败，覆盖不到）；+`testWriteStreamMaxBytesHardCutoff`（10000 字节源、cap 9000：第一块 8192 已写、第二块越限切断，临时文件回收、目标不落位、reason 精确断言）+`testWriteStreamWithinMaxBytesPasses`（上限内/正好踩线不误伤） |
| `server/tests/Unit/Module/Package/PackageArchiveTest.php` | +4 例伪造反例（3MiB/300KB 小数据+测试小上限，不写 600MiB）：`testForgedDeclaredSizeCaughtByTotalCap`（声明 100 实际 3MiB，总大小硬切断+暂存目录回收）、`testForgedDeclaredSizeCaughtByRatio`（压缩比按实际字节递增复核命中）、`testForgedDeclaredSizeMismatchRejected`（不可压缩随机内容绕开比例闸后，声明/实际复核仍拒）、`testForgedDeclaredSizeRejectedAtDefaultRatio`（缺省上限下同类伪造仍拒）；合法包正例由既有 `testExtractWritesSubtreeAndRootManifest`/`testLegitMixedCaseNamesAccepted` 等继续覆盖未误伤 |

## 首版实现修改（commit 8d6be9e，12 文件，+1589/-149）

| 文件 | 要点 |
| --- | --- |
| `server/src/Infra/File/SafeFs.php`（新） | 公共 SafeFs：登记根 realpath 定型；`resolve` 规范化 + lstat 逐级拒软链；`writeStream`/`writeBytes` 同目录临时文件 rename 原子写 + 显式 chmod；`moveWithin`/`moveTo` 根内/跨根改名失败显式报错不降级复制；`removeTree`/`removeFile` lstat 不跟随、失败汇总抛出；`removeTreeGuarded`/`moveGuarded` 静态守卫入口（根内判定大小写归一，接受根的原始/realpath 双拼写以兼容 /tmp→/private/tmp 别名）；`normalizeSegments`/`assertCleanName` 结构+编码校验（`..`、绝对路径、盘符、反斜杠、NUL、百分号/双重编码） |
| `server/src/Infra/File/SafeFsException.php`（新） | 大写蛇形稳定错误码（`SAFEFS_OUTSIDE_ROOT`/`TRAVERSAL`/`SYMLINK`/`ENCODING_BYPASS`/…），message 为运维诊断 |
| `server/src/Infra/File/LocalFileStorage.php` | 上传写/删/判存改走 SafeFs（替代 Flysystem 直调）；对象键随机 32hex 不变；文件 0640、存储根 0700 |
| `server/src/Application/File/UploadService.php` | 仅注释修正（Flysystem→SafeFs 落盘表述） |
| `server/src/Module/Package/PackageArchive.php` | 名单比较 strtolower 归一（Vendor/NODE_MODULES/Install.SQL/.ENV/.PHAR/.SO 变体同罪）；反斜杠不再转换而是拒绝；条目数/解压总大小/压缩比三条上限（默认 4096 条/512MiB/100 倍，`inspect`/`unpack` 可选小上限参数供测试）；条目逐条 `getStream`+SafeFs 流式写出不整读入内存；manifest 限长流式读取（1MiB）；unpack 失败回收整个暂存目录，回收失败并进异常消息 |
| `server/src/Module/Package/PackageExecutor.php` | 顺序改为：编译闸 → **iso-<hex12> 独占隔离目录流式拷贝 zip** → 副本验签 → 副本 inspect → 安装闸 → journal → 副本 unpack 暂存 → 落位；原 zip 路径拷入后不再使用（TOCTOU 消解）；所有 rename/删树改走 `SafeFs::moveGuarded`/`removeTreeGuarded`；隔离目录成功失败都清理，清理失败进 problems；recover 增加 iso-* 孤儿清理 |
| `server/src/Module/Package/PackageJournal.php` | rollback 的删树/挪回经守卫入口并带 pluginDir 登记根（构造可选第二参）；清理失败记 notes 上报；journal 文件改 SafeFs 原子写 + 0600；删除静态 `removeTree`（行为收口进 SafeFs） |
| `server/tests/Unit/Infra/File/SafeFsTest.php`（新，29 例） | 穿越（`..`/嵌套/绝对/盘符/反斜杠/NUL/百分号/双重编码）、软链（写入经软链目录/写软链文件/根内中间级/删树不跟随/中间级拒删/链本身只解链/移动拒链）、根外守卫拒绝、原子写无残留/覆写不截断、显式权限位 0640/0750、合法路径正例（含 `100%-off.txt` 不误伤、大小写归一绑定） |
| `server/tests/Unit/Module/Package/PackageArchiveTest.php` | +16 例：大小写变体 6 例、编码绕过 2 例、反斜杠 1 例、zip bomb 三上限 + 缺省上限 ratio + unpack 上限闸 + 失败回收暂存目录、合法大写文件名不误伤 |
| `server/tests/Unit/Module/Package/PackageExecutorTest.php` | +5 例端到端：成功/失败安装均无 iso-* 残留、zip bomb inspect 阶段拒装零写入、`Vendor` 变体端到端拒装、插件目录被换成软链时升级必须失败；既有 `journal` stage 断言改 `isolate`（workdir 被文件占位时隔离复制先于 journal 失败，见「偏离/决策」） |
| `server/tests/Unit/Module/Package/PackageJournalTest.php` | 两个 removeTree 用例改打 `SafeFs::removeTreeGuarded`（静态入口已删） |
| `server/tests/Support/FileKit.php` | 测试清理器 isLink 先判（之前 rmdir 软链触发 warning），注释修正 |

未改：`composer.lock`/前端/`server/docs/security/`（#126 文档）/任何豁免白名单 baseline/慢档 PostgreSQL 测试/12h、fe-i18next、11b 工作区。`server/webman`、`server/windows.php` 两处差异曾在首版阶段作为 `composer install` 的 sand:publish 产物出现，非本任务修改，未提交；第三轮验收时工作区干净。

## SafeFs 行为落地逐项（对照 #126 file-upload.md 第八节 1–15）

1. 登记根：`SafeFs::open` realpath 定型，不存在按显式权限位创建，realpath 失败按 ROOT_INVALID 拒绝 ✓
2. lstat/realpath：`resolve` 逐级 is_link（lstat 语义）检查；TOCTOU 由调用方独占随机名隔离目录消解（iso-/staged-/journal id 均随机 hex），路径判定只在登记根内进行 ✓
3. 软链：目标路径任一级（含中间级）是链接即拒（`resolve`/`assertMovable`/`removeTree` 中间级检查）；删除只解链本身永不跟随（`removeNode` is_link 分支）✓ 测试：`testRemoveTreeNeverFollowsSymlinks`（1d M3 事故形态复现：树内 dir-link/file-link/dangling 三种，根外 keep.txt 完好）
4. 大小写归一：`bind` mb_strtolower 双拼写比较；名单 strtolower 比较 ✓
5. 原子写：同目录 `tempnam` 随机唯一名临时文件 + chmod + rename；rename 失败显式 MOVE_FAILED 不降级复制；temp 与目标同目录同设备 ✓
6. zip 逐条流式：`writeEntryStreamed` getStream 分块 8192 写出，manifest 亦限长流式读 ✓
7. zip slip：`assertCleanName`+`normalizeSegments` 拒 `..`/绝对/盘符/反斜杠/NUL/百分号与双重编码 ✓
8. zip bomb 三上限：`limitProblems` 预检（声明值快速路径）+ **按实际解压字节执法**：总大小剩余额度传入 `writeStream` maxBytes 逐块硬切断（根 manifest 同吃一锅预算）；压缩比口径 **archive amplification = 实际解出总字节 / zip 文件真实字节数**，每条写完递增复核，zip 头部尺寸字段不作安全分母；单条（含 manifest）写完复核声明/实际一致。声明 uncompressed/comp size 说谎时各闸独立能拒（有伪造反例测试）✓
9. 禁带名单大小写归一 + 分隔符：`entryProblem` strtolower 后比较 ✓
10. TOCTOU 隔离：`isolatePackage` 先拷入 iso-<hex>，验签/inspect/unpack 只操作副本 ✓（验签失败零载荷写入——隔离副本随清理回收）
11. 失败清理上报：unpack `discardTree`、executor 隔离清理、journal `removeGuarded` 失败均进异常/problems/notes/error_log，不吞掉 ✓
12. 权限位显式：存储根 0700、隔离目录 0700、包副本/journal 0600、上传对象 0640、解包文件 0644/目录 0755，全部 chmod 不依赖 umask ✓
13. 并发唯一名：tempnam/iso-<hex>/staged-<journal-id>/存储键随机 hex，两进程写不互相截断（`testOverwrittenFileNeverTruncatedMidway`）✓
14. 每条负向用例进测试 ✓（见下）
15. 统一调用面：本任务范围内——上传写入（LocalFileStorage）、PackageOps 解包/暂存/备份/卸载删除/恢复（PackageArchive/Executor/Journal）全部收口。导出/清理任务/沙盒外路径未动（按范围收口不大范围重构）。**静态门禁未新造**（派发许可：无既有同类机制时不新造大型门禁，以调用点收口+测试证明）；仓内既有危险函数扫描模式不覆盖文件操作类函数，是否加最小规则请主控裁定。

## 验证证据（全部本地实跑）

| 命令 | 退出码 | 关键输出 |
| --- | --- | --- |
| **第三轮独立验收** 结论 | — | **通过，无阻断项** |
| **第三轮独立验收** forged comp size 攻击 | — | inspect、unpack、end-to-end 三处均拒绝，且无残留 |
| **第三轮独立验收** forged manifest | — | 小 cap 拒绝；大 cap 下 declared/actual mismatch 拒绝 |
| **第三轮独立验收** forged uncompressed size 原攻击 | — | 仍拒绝 |
| **第三轮独立验收** unit / phpstan / pre-merge / naming | 0/0/0/0 | unit `OK (799 tests, 7044 assertions)`；phpstan exit 0 `[OK] No errors`；`tools/pre-merge.sh --fast` exit 0 通过；naming code/notes/terms 全 0 |
| **第三轮独立验收** 工作区 | — | 干净 |
| **第二轮返工后（最终 HEAD 5900de1）** `vendor/bin/phpunit --testsuite unit` | 0 | `OK (799 tests, 7044 assertions)` |
| **第二轮返工后** `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | 0 | `[OK] No errors` |
| **第二轮返工后** `tools/pre-merge.sh --fast`（最终 HEAD 上实跑） | **0** | `全部门禁通过`（含命名自查——注释修复已入 HEAD 后 diff 口径通过） |
| **第二轮返工后** naming code/notes/terms `--diff`（grokbot 版，含三轮全部新增行） | 0/0/0 | 无 FAIL 无 WARN，仅 INFO 注释占比 11.4% |
| **第二轮返工后** 验收手法复现：场景1 仅伪造 comp 985→30000 生产默认上限 | — | `inspect_problems: 压缩比 623.7 超过上限 100`、`unpack=rejected staged_exists=no`——验收证据 `unpack=succeeded bomb_written_bytes=1000000` 形态消除 |
| **第二轮返工后** 验收手法复现：场景2 伪造 manifest 声明 cap=4096 | — | `unpack=rejected(解压总大小超过上限 4096 字节（根清单计入同一预算）) staged_exists=no`——验收证据落盘 14037 字节且成功的形态消除 |
| **第二轮返工后** scan_change_quality prepare/record/check | 0 | 仓库外 JSON `../review-safefs-round3.json`，record+check 匹配 tree `461534af...`，随后普通 commit `5900de1`（未 amend） |
| 第一轮返工后 `vendor/bin/phpunit --testsuite unit` | 0 | `OK (793 tests, 7024 assertions)` |
| **返工后** `--filter 'SafeFsTest'` | 0 | `OK (31 tests, 75 assertions)` —— 含重写的 testWriteFailureCleansTemp、硬切断正负向 |
| **返工后** `--filter 'PackageArchiveTest'` | 0 | `OK (37 tests, 107 assertions)` —— 含 4 例伪造声明尺寸反例 |
| **返工后** 伪造 zip 行为直验（php -r） | 0 | 声明 `size=100 comp=3065`、实际流出 `3145728` 字节——攻击面复现成功后被新闸挡住 |
| **返工后** 验收手法端到端复现（60MiB 零字节、声明伪造 100、生产默认上限不调小） | 0 | `rejected: 压缩比 1024.1 超过上限 100（按实际解压字节递增复核）`、`target_exists=no`、`written_exists=no`——验收证据中 `written_exists=yes size=629145600` 的形态已消除；即使比例闸被绕开（不可压缩内容），600MiB 也会撞 512MiB 总大小硬切断 |
| 首版 `vendor/bin/phpunit --testsuite unit` | 0 | `OK (787 tests, 7002 assertions)` |
| `vendor/bin/phpunit --testsuite unit --filter 'testDotDot\|testNestedDotDot\|testAbsolutePath\|testDriveLetter\|testBackslashVariant\|testNulByte\|testPercentEncodedTraversal\|testDoubleEncodedTraversal\|testDotDotEntryRejected\|testAbsolutePathEntryRejected\|testBackslashEntryRejected'` | 0 | `OK (13 tests, 25 assertions)` —— 穿越类反例全被挡（含 zip 内穿越） |
| `--filter 'Symlink\|testMoveSymlink\|testRemoveTreeOn\|testMiddleSymlink\|testUninstallKeepsExternalSymlinkTarget'` | 0 | `OK (13 tests, 48 assertions)` —— 软链逃出/跟随误删误移全被挡，根外目标完好 |
| `--filter 'testEntryCountLimit\|testTotalSizeLimit\|testCompressionRatioLimit\|testRatioBomb\|testUnpackEnforcesLimits\|testInstallRejectsZipBomb'` | 0 | `OK (6 tests, 15 assertions)` —— 条目数/总大小/压缩比三条上限均有用例，含端到端拒装 |
| 合法路径正例（legit/mixed-case/harmless-percent/install end-to-end/extract/move 等 8 例） | 0 | `OK (8 tests, 33 assertions)` —— 合法路径未误伤 |
| `--filter 'UploadServiceTest'` | 0 | `OK (9 tests, 31 assertions)` —— 上传链正例回归 |
| **返工后** `vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | 0 | `[OK] No errors`（level max；期间修一处 unpack 返回 mixed 的类型错误） |
| **返工后** `tools/pre-merge.sh --fast` | **0** | `全部门禁通过`（首轮 FAIL: phpstan 一处，修复后复跑全绿；含前端三道、PHPUnit unit 793） |
| **返工后** `naming_check.py code/notes/terms --diff`（grokbot 版，diff 含两 commit 全部新增行） | 0/0/0 | 无 FAIL 无 WARN；仅 INFO 注释占比 10.8% |
| `php tests/http-error-data-test.php` | 0 | `ALL HTTP-ERROR-DATA ASSERTIONS PASSED` |
| **返工后** `scan_change_quality.py prepare/record/check` | 0 | 审查 staged diff 后写仓库外 JSON `../review-safefs-rework.json`，record+check 匹配 tree `debe49ab...`，随后普通 commit `572d130`（未 amend）；首版同流程 tree `fb6f9247...` |
| `php tools/contract-build --check`（pre-merge 内） | 0 | `PASS 产物与契约源一致`（未改契约，无需重新生成） |

集成测试（`tests/Integration`）未跑：需要 PostgreSQL 实库，任务禁止建库/启库；`--fast` 口径本就不含。慢档 PostgreSQL 测试未动。

## 最终遗留建议（非阻断）

- 压缩比是条目写完后复核，而非条目内硬切断；峰值仍受 512MiB 总 cap 硬限制，超限后清理。
- `inspect` 是声明值 preflight，不代表 deep-check。
- 预检分子含非 payload 声明尺寸，口径偏保守。
- 静态门禁、导出/清理任务收口仍列后续。

## 10g / #109 相关编号逐项

- 10g M-03 行验收核心「公共 SafeFs：lstat、realpath 后路径必须落在根目录内」✓ 落地（resolve/bind 双拼写大小写归一）；「条目数、总大小、压缩比都有上限」✓ 三条均有默认上限+负向测试；「名单比较不分大小写」✓；「每条都有负向测试」✓。
- 1-8（M-03 SafeFs，依赖 1-1/1-5 上传那份）：上传那份威胁模型已从 #126 分支读取作输入（file-upload.md 第八节 15 条逐条落地，见上表）；#126 未合并不影响本任务口径，未合并进本分支。
- #109 编号：FILE-T2（3k S4/M-03，软链/TOCTOU/zip slip）为本任务主战场——删除/移动/解包已统一收口，「上传侧防了软链，删除/卸载侧没写同一条不变量」缺口闭合；FILE-INV-6「一切文件系统写/删/移 realpath 根内 + lstat + 原子写」由「未实现」转为落地（受范围内调用面）。X1/O1/S1 等不属本任务。
- #109 口径补充：#109 只间接涉及 S1/A8/T1/P6/E2/M3；软链/TOCTOU/zip 细则无直接条目，主要由 #126 + 10g M-03 承接。
- 1d M3 误删事故形态（软链跟随误删）有专门复现测试 `testRemoveTreeNeverFollowsSymlinks` + 端到端 `testUninstallKeepsExternalSymlinkTarget`（既有，保持通过）。

## 是否改前端/composer.lock/建库/合并

已 push、已开 PR #128，但未合并；其余全否：未改前端、未改 `composer.lock`、未建库、未合并任何东西、未碰 #125/#126、未新增豁免/白名单/baseline 条目、未碰 12h/fe-i18next/11b 工作区、未跑恢复Claude编排.sh。

## 偏离/决策/阻塞

1. **push/PR 状态已更新**：实现期曾按派发 prompt「暂不授权 push/开 PR，等待主控验收后再派推送」执行；验收完成后已推送远端 `feat/safefs-1128` 并开 PR #128（未合并）。三个提交 `8d6be9e`（首版）+ `572d130`（一轮返工）+ `5900de1`（二轮返工）均已在远端分支。
2. **OpenSpec**：仓库无既有 OpenSpec 基础设施（根目录无 openspec/），按要求未擅自大规模文档化；本文件即变更记录。
3. **语言包/错误码边界**（返工轮确认不做大改）：仓库后端无语言包设施（无 lang 目录/机制），新建属推测性设施未做。边界明确为：SafeFsException 的 reason 是大写蛇形稳定机器可判错误码（`SAFEFS_OUTSIDE_ROOT`/`TRAVERSAL`/`SYMLINK`/`ENCODING_BYPASS`/`WRITE_FAILED`/`MOVE_FAILED`/`REMOVE_FAILED`/`MKDIR_FAILED`/`ROOT_INVALID`/`SIZE_EXCEEDED`），message 是运维/CLI 诊断不进用户可见文案；PackageExecutor 的 problems 属 operator/CLI 诊断面，非用户 UI/API 文案，本任务未新增用户面文案、未大规模重写既有诊断。限制：若未来要求 zip 拒绝原因进用户 UI，需要先建后端语言包设施或把 SafeFsException reason 映射进契约错误码信封——目前上传链 FileException/ApiOutcome 错误码信封已是该映射的落点。
4. **stage 语义变化一处**：workdir 被同名文件占位时，安装失败 stage 由 `journal` 变 `isolate`（隔离复制先于 journal），测试断言已相应更新——行为仍是按失败报告返回不崩溃。
5. **静态门禁**（第八节 15 条后半句）：仓内无同类机制，按派发许可未新造；是否要在 scan-dangerous-functions 同款模式加最小规则（unlink/rmdir/rename/mkdir/file_put_contents 于受管根）请主控裁定，属增量小活。
6. **导出/清理任务**未改走 SafeFs（范围收口；威胁模型第 15 条的完整面）。UserExportFile/StoredExportResolver 写入已间接受益（它们经 LocalFileStorage）。
7. `composer install` 的 publish 步骤曾在首版工作区留下 `server/webman`、`server/windows.php` 两处差异（非本任务内容）；这些差异未进任何 commit，返工提交前检查工作区无此污染，第三轮验收时工作区干净。
8. phpstan 直接跑需 `--memory-limit=1G`（128M 崩溃为仓库既有现象，pre-merge 内部通过方式相同）。
