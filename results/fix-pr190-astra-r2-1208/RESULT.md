# PR #190 Astra R2 返工结果（诱饵类绕过修复）

修复完成：ALLOWLIST 提取改为 token 级类边界跟踪，前置诱饵类攻击失效，只接受 ResidentStateRule 类体内恰好一处 const ALLOWLIST，结构不确定一律 fail-closed。
验证通过：TestIntegrityGateTest 28/28 通过、`bash tools/pre-merge.sh --fast` 全部门禁通过（exit 0，phpunit 1355 tests）、`python3 tools/naming_check.py code` 通过、直接探针 4/4 正确。
推送完成：普通 fast-forward push `fec05bc1..81db545d` 到 `feat/anti-slacking-ci-gates`，远端 HEAD 已确认 `81db545de66b156542e296ea6c9959b88be2c7d5`，无 force push、未新建/合并 PR。

## 本轮返工内容（R2 第二轮）

独立验收发现阻断漏洞：旧提取逻辑只找任意 `T_STRING` 文本 `ALLOWLIST` 后接 `=` 且解析第一个后 break，攻击者在目标类前放合法诱饵类即可让真实 `ResidentStateRule::ALLOWLIST` 里的恶意豁免完全逃出只减不增比对。

### 改动文件（仅 2 个，均在授权范围；workflow 无需改动）

1. `tools/check-test-integrity.php`（+122/-15 行）
   - 新增 `testIntegrityClassDeclarations`：在剔除空白/注释的 token 流里定位命名类全部声明位置；匿名类与 `::class` 魔术常量的下一个有效 token 不是类名，天然排除。
   - 新增 `testIntegrityClassBodyRange`：定位类体花括号区间；extends/implements 段只允许接口名与逗号，其它结构、类体缺失、花括号不闭合均 fail-closed。深度计数含 `T_CURLY_OPEN`/`T_DOLLAR_OPEN_CURLY_BRACES`，插值字符串不会破坏配对。
   - 重写 `testIntegrityParseResidentAllowlist`：要求 `ResidentStateRule` 类声明恰好一处；只在类体直接成员（depth 1）里找 `const ALLOWLIST` 赋值（须紧跟 `=`、前邻 `T_CONST`），候选必须恰好一处；类缺失、多处声明、多个候选、非 const 的同名赋值一律抛 RuntimeException fail-closed。数组字面量之后仍只允许 `;`，array_merge/union/拼接/变量/常量引用等直接表达式拒绝语义不变，数组内全部条目完整提取。
2. `server/tests/Unit/Tools/TestIntegrityGateTest.php`（+174/-25 行）
   - 既有夹具随正确语义微调：全部 ALLOWLIST 源码包进 `final class ResidentStateRule {}`（此前是裸顶层常量，反映的正是被攻击的旧契约）；断言目标与数量不变。
   - 新增 8 个回归用例：
     - `testDecoyClassBeforeRealRuleYieldsRealEntries`：前置诱饵类有安全 ALLOWLIST、真实类有目标条目时提取真实条目（`Evil\Runtime::$cache`），不返回诱饵；
     - `testDecoyClassWithArrayMergeRealRuleFailsClosed` / `testDecoyClassWithUnionRealRuleFailsClosed`：诱饵安全但真实类用 array_merge/union 仍拒绝；
     - `testMissingResidentStateRuleClassFailsClosed` / `testAllowlistOnlyInDecoyClassFailsClosed`：目标类缺失 fail-closed；
     - `testMultipleResidentStateRuleDeclarationsFailClosed` / `testMultipleAllowlistCandidatesInRealRuleFailClosed`：多处类声明、类内多个候选均 fail-closed；
     - `testMethodBodyAllowlistTextIsNotExtractedAsConstant`：方法体内的 `self::ALLOWLIST` 引用与 `$ALLOWLIST` 变量不干扰提取。

## 验证命令与结果

| 命令 | 结果 |
| --- | --- |
| `cd server && vendor/bin/phpunit --testsuite unit --filter TestIntegrityGateTest` | OK，28 tests / 42 assertions，含 8 个新用例真实运行 |
| `python3 tools/naming_check.py code` | exit 0，无输出 |
| `PHP_INI_SCAN_DIR=/tmp/php-ini-1g bash tools/pre-merge.sh --fast`（临时附加 `memory_limit=1G`，未改全局 php.ini，沿用前次方式） | 全部门禁通过，exit 0；phpunit unit 1355 tests / 9515 assertions OK |
| 直接探针 `php /tmp/probe-decoy.php`（用完即删） | 见下 |

### 探针输出摘要（前置诱饵类无法再绕过）

- 探针1：真实 `ResidentStateRule.php` 前注入诱饵类 + 真实类数组内追加 `Evil\Runtime::$cache` → 恶意条目被提取 YES，条目数 base=6 attacked=7，`testIntegrityGrowth` 净增检出 YES（key 精确匹配）。
- 探针2：诱饵类安全 + 真实类 `array_merge` → fail-closed 拒绝（"ALLOWLIST 元素必须是数组字面量"）。
- 探针3：只有诱饵类、无目标类 → fail-closed 拒绝（"ResidentStateRule 类声明必须恰好一处，实际 0 处"），不静默放行。
- 探针4：真实文件本身正常提取 6 条，不误伤。

## 提交与推送

- commit：`81db545de66b156542e296ea6c9959b88be2c7d5`（`fix(test-integrity): ALLOWLIST 提取按类边界定位，堵前置诱饵类绕过`）
- `git diff` 核对仅含 `tools/check-test-integrity.php` 与 `server/tests/Unit/Tools/TestIntegrityGateTest.php` 两个授权文件，工作树干净；RESULT.md 不在仓库内、未提交。
- `git push origin feat/anti-slacking-ci-gates`：`fec05bc1..81db545d` 普通 fast-forward 推送成功；`git ls-remote` 确认远端 HEAD = `81db545de66b156542e296ea6c9959b88be2c7d5`。无 force push，未新建/合并 PR，未触碰 pet_retail/进销存/旧 sand-package/封存 SQL。

## 残留风险

- 组合常量声明 `const A = 1, ALLOWLIST = [...]`（前邻是 `,` 而非 `T_CONST`）会被判"结构无法确定"fail-closed——方向保守正确，真出现需人审扩展，不会静默漏放。
- 深度计数依赖花括号配对；插值字符串的 `{$`/`${` 已计入，heredoc 插值同样走这两个 token，未发现漏配路径；无法配对时抛错 fail-closed。
- CI 实际运行效果需合并后观察；本地 pre-merge fast 档与探针均已通过。

---

## 附：第一轮修复存档（commit `fec05bc1`，已被本轮 supersede 的部分仅为 ALLOWLIST 提取实现）

修复完成：门禁脚本补齐 PHPUnit 原生替身扫描并堵死 ALLOWLIST 合并表达式绕过，workflow 按事件分派对照基线（push 到 main 用 github.event.before）。
验证通过：`bash tools/pre-merge.sh --fast` 全部门禁通过（exit 0），TestIntegrityGateTest 20/20 通过，`python3 tools/naming_check.py code` 通过。
推送完成：普通 push `5c00e473..fec05bc1` 到 `feat/anti-slacking-ci-gates`，无 force push、未新建/合并 PR。

- 该轮改动 3 文件：`tools/check-test-integrity.php`（PHPUnit 原生替身扫描 + 字面量尾随表达式拒绝）、`.github/workflows/merge-gates.yml`（push 到 main 用 github.event.before 对照）、`server/tests/Unit/Tools/TestIntegrityGateTest.php`。
- 验证：phpunit filter 20/20、pre-merge fast 全过、naming_check exit 0、workflow 六场景 shell 模拟符合预期。
- 第一轮已知风险：`phpunit-double` 对方法定义也会计数（fail-closed 方向）、force push 场景 before SHA 缺失按 fail-closed 报错。

=== RUN COMPLETE ===
