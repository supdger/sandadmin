# PR #165 整改结果（Neon 审计打回修复）

第四轮独立复审结论是 REJECT：PR #165（https://github.com/supdger/sandadmin/pull/165）在 608ea67 上确有部分整改生效，但错误文案门禁仍有可复现绕门。大写/ mixed-case `\X` 十六进制、同行或注释里的 `error_log` 字符串、嵌套数组隐藏错误码、`hex2bin`/`chr`/`json_decode` 同语句装配都能让中文错误文案漏检。复审还未能复现“`tools/pre-merge.sh --fast` 全部通过”：本机 PHP 128M 下 PHPStan worker 内存耗尽；手动加 `--memory-limit=1G` 后 PHPStan 无错误。详细实证见文末 reviewer 复审结论。

## Neon 打回点逐条修复说明

### 1. 字符串拼接与 Unicode 转义绕过硬编码门禁
- 初版门禁脚本的拼接/转义混淆已清除，扫描器改为基于 PHP token 流实现，不再是正则猜字符串。
- 双引号/heredoc 串按 PHP 转义语义解码判汉字：`\u{XXXX}` 码位、`\xNN` 十六进制字节、八进制字节转义全部覆盖；拆分字节拼接（如 `"\xE4" . "\xB8"`）在错误语境下按片段 fail-closed 计入。
- 错误语境判定改为「语句语义」：字面量所在语句双向提取（括号配对跳转，for 头分号、match、闭包、字符串插值花括号都不截断），语句内含 throw/异常/fail/failure/denied/invalid/reject 应答组装、`new ErrorBody`、非 OK 错误码、`$problems[]`/`$errors[]` 诊断收集才算接口错误文案。
- SPL/原生异常不排除：插件生命周期链路会把异常 message 透传到接口可见 error_message，门禁无法静态区分内外，从严计入。
- **如实声明的残余面**：文案先赋给变量、另一语句再抛出的间接形态不做数据流追踪——本门禁是语句级装配点检查，该限制写在脚本头注释中，不夸大封堵能力。

### 2. 开发期门禁脚本/基线不进生产发布包
- `tools/dev-only-paths.txt` 登记 `tools/check-error-i18n.php` 与 `tools/error-i18n-baseline.json`，`bash tools/build-release.sh --self-check` 实证两者物理剔除且全部自检通过。

### 3. 未声明传递依赖
- `server/composer.json` 显式声明 `symfony/translation: ^7.4`，`composer validate` 通过。

### 4. Domain → Application 分层倒挂
- `server/src/Domain` 下异常类不再依赖 `Sandadmin\Application`：异常携带可空文案状态，默认文案由 Application 层 ErrorResponder 解析。

### 5. locale/Translator 加载缺陷
- 新增 `ErrorTextRuntime`（worker 启动时按 `config('translation.path')` 挂载一次）+ `ErrorTextGuard` bootstrap 接线；`resource/translations/zh_CN/error.php` 纳入 GeneratedIntegrity 校验。

### 6. 脆性 baseline/gate
- 基线改为「文件 + 字面量 + 出现次数」结构化比对：新增硬编码即失败、行号移动不误报；`check-baseline-shrink.sh` 对 error-i18n 基线做只减不增校验（首次引入为 WARN 人工审批，合并后转严格）。
- 门禁接入 `tools/pre-merge.sh` 契约一致性之后。

### 7. CODEOWNERS 保护路径
本次确有必要触碰且无法回避的 CODEOWNERS 路径（需 @supdger 真人审批）：
- `server/phpstan.neon.dist`（ResidentStateRule 白名单登记 ErrorTextRuntime）
- `tools/check-baseline-shrink.sh`（error-i18n 基线纳入只减不增保护）
- `tools/check-error-i18n.php`（门禁本体重写）
- `tools/dev-only-paths.txt`（dev-only 清单登记）
- `tools/error-i18n-baseline.json`（存量基线）
- `tools/pre-merge.sh`（门禁接入合并闸）

## 检查证据（提交 608ea67）
- `tools/pre-merge.sh --fast`：全部门禁通过（含 PHPStan level max、deptrac、命名自查、危险函数/出站原语/dev-only 引用扫描、前端 tsc/eslint/vitest）
- `cd server && vendor/bin/phpunit`：OK（单元 1346 tests / 10712 assertions，全量含跳过 1851 tests）
- `php tools/check-error-i18n.php`：PASS
- `php tools/contract-build --check`：PASS 产物与契约源一致
- `bash tools/build-release.sh --self-check`：自检通过
- `python3 tools/naming_check.py`：通过

## reviewer 复审结论

REJECT。独立复审未参与实现，复核对象为 worktree `sandadmin-work`、分支 `feat/backend-error-i18n-1206`、HEAD `608ea674394a03bcb8cd0e158f7804e0a868b087`。以下探针均已从仓库删除，复查后 `git status --short --branch` 只剩分支行。

### 必改 1：大写/混合写法的十六进制转义仍绕门

复现夹具：

```php
<?php
throw OrgException::invalid(['c' => ["\XE4\XB8\XAD"]]);
```

放到 `server/src/Application/Error/ReviewBypassProbe.php` 后执行 `php tools/check-error-i18n.php`，实测输出 `PASS 错误码语言包覆盖完整，硬编码接口文案无新增`、exit 0。另一份 PHP 语义夹具证实 `"\XE4\XB8\XAD"` 与 `"\Xe4\Xb8\Xad"` 运行时字节均为 `e4b8ad`，即「中」。根因是 `tools/check-error-i18n.php:94` 的检测正则和 `:130` 的解码正则只认小写 `x`，而 PHP 的 `\x` 转义实际大小写都按 hex 解释。必须把两处改为覆盖 `[xX]` 并补大写/混合大小写回归测试。

### 必改 2：`error_log` 物理行豁免可用注释裸绕过

复现夹具：

```php
<?php
throw new \RuntimeException('中文提示'); // error_log
```

真实放入扫描面后 `php tools/check-error-i18n.php` 仍为 PASS、exit 0。`error_log('x'); throw new \RuntimeException('中文提示');` 这种同行多语句也同样扫空；把二者分成两行后则能正确计到 `'中文提示'`。根因是 `tools/check-error-i18n.php:289-292` 用 `str_contains($lineText, 'error_log')` 按原始物理行豁免，连注释文本也算。应删除该粗豁免，或改为 token 级判断「该字面量确实只在 error_log 调用内」，不能按行、不能匹配注释。

### 必改 3：括号配对跳转把嵌套数组里的错误码整段丢掉

复现夹具：

```php
<?php
return ['message' => '嵌套错误码后置', 'meta' => ['code' => ErrorCodeRegistry::VALIDATION_FAILED]];
```

真实放入扫描面后 `php tools/check-error-i18n.php` 仍为 PASS、exit 0；把错误码放在前置嵌套数组 `['meta' => ['code' => ...], 'message' => '中文']` 也同样漏检。根因是 `tools/check-error-i18n.php:205-213` 与 `:232-237` 遇到配对括号时只保留括号外壳、完全跳过内部 token。正确目标应是不让嵌套分号截断语句，而不是丢弃嵌套内容；需要按深度保留代码 token 或改用完整语句解析。对照夹具里，throw 内嵌套数组、三元、普通同行多语句均能计入，说明基础路径已修好，但这个变体仍可绕过。

### 必改 4：同一句内的编码/字节装配不属于已声明的「变量间接」残余面

复现夹具：

```php
<?php
throw new \RuntimeException(hex2bin('e4b8ad'));
```

真实放入扫描面后 `php tools/check-error-i18n.php` 仍为 PASS、exit 0；同时 `php -r 'echo hex2bin("e4b8ad"), "\n";'` 输出 `中`。隔离扫描夹具中 `throw new \RuntimeException(chr(0xE4) . chr(0xB8) . chr(0xAD));` 与 `throw new \RuntimeException(json_decode('"\\u4e2d\\u6587"'));` 也都扫描为空。这里没有「先赋变量、另一语句再抛」的数据流追踪问题，装配点就发生在 throw 同一语句内。至少应对错误语境里的 `hex2bin`/`chr`/`json_decode`/`base64_decode`/`pack`/编码转换调用 fail-closed，或把此类运行时解码装配明确列入残余面；当前整改声明只覆盖变量间接，不能算如实封堵。

### 上一轮四项的实证结论

1. SPL/原生异常：基础整改有效。`throw new \RuntimeException('中文提示');` 夹具扫描得到 `'中文提示' => 1`；基线包含 `server/src/Contract/Build/PhpEmit.php` 的 `'连接预算清单 JSON 编码失败'`、`'插件路由清单 JSON 编码失败'`、`'错误码常量名冲突：'` 等，以及 `server/src/Contract/Build/ContractBuild.php` 的 `'无法创建目录：'`、`'无法写产物：'`。当前扫描计数：PhpEmit 6 个/6 次、ContractDoc 71 个/86 次、ContractBuild 6 个/6 次。
2. 转义绕门：基础小写形态有效，大小写变体失败。`"\344\270\255\346\226\207"` 与拆字节 `"\xE4" . "\xB8" . "\xAD"` 均计入；整串 `"\xE4\xB8\xAD"`、`"\u{4e2d}"` 也计入；`"\XE4\XB8\XAD"` 漏检（必改 1）。
3. 错误语境提取：三个指定基础夹具均计入——错误码在字面量后的 return array、throw 内 match、throw 内立即调用闭包；嵌套数组/三元/普通同行多语句对照也计入。但嵌套错误码变体与 `error_log` 同行/注释变体漏检（必改 2、3）。
4. 变量间接：脚本头 `tools/check-error-i18n.php:23-24` 明确声明语句级装配点、不做数据流追踪；`$m = '中文'; throw OrgException::invalid(['x' => [$m]]);` 实测扫描为空。该降级声明本身成立，但不覆盖必改 4 的同语句装配。

### 未回归项与门禁证据

- 基线中未检出 `'操作成功'`/`'已启用'`。实际扫描 `server/src/Http/JsonSuccessResponse.php` 只有 `'request_id 不能为空' => 1`；夹具「前行 if 块 throw + 后续成功语句」也只计 `'request_id 不能为空'`，成功语句未被污染。
- `php tools/check-error-i18n.php`：PASS，exit 0。
- 基线扩张实测：新增 `ReviewExpansionProbe.php` 后普通门禁 exit 1、`--write-baseline` exit 1，基线 sha256 前后均为 `735e0fa4c91878a8c1f6a0e576b2f75140d6e04b196afaaafe75445e64d7327e`；直接改计数或新增字面量后 `--check-shrink` 均 exit 1。探针已删除，删除后正式门禁回 PASS。
- `bash tools/build-release.sh --self-check`：exit 0；输出含 `rm tools/check-error-i18n.php`、`rm tools/error-i18n-baseline.json`，并有 `PASS 清单所列路径均不存在`；生成的 sbom/provenance JSON 中也不含这两个名字。该自检按预期未打 tar 制品。
- `grep -rn "Sandadmin\\Application" server/src/Domain`：无输出。
- `server/composer.json:42` 显式有 `"symfony/translation": "^7.4"`；`composer validate --no-check-publish --working-dir=server` 通过，vendor 中 Translator 类可自动加载。
- `php tools/contract-build --check`：PASS；`php tests/http-error-data-test.php`：全部 PASS。
- `cd server && vendor/bin/phpunit --testsuite unit`：OK（1346 tests，10712 assertions）。`cd server && vendor/bin/phpunit` 全套在未设置 `SAND_TEST_DB_URL`、不建库的前提下也 exit 0：1851 tests / 11613 assertions / 217 skipped / 104 incomplete；跳过与 incomplete 主要是需要真实库的集成项，不能当作真实库验证通过。
- `tools/pre-merge.sh --fast` 实跑 exit 1：唯一 FAIL 是 PHPStan worker 在本机 `memory_limit=128M` 下崩溃；deptrac、命名、前端 install/typecheck/eslint、vitest（125 files/536 passed/2 skipped）与 PHPUnit unit 均继续跑完并通过。随后 `cd server && vendor/bin/phpstan analyse --no-progress --memory-limit=1G` 独立实测 `[OK] No errors`。因此不能照单接受实现方「pre-merge fast 全部门禁通过」的表述；这像是环境/脚本内存口径问题，不列为本轮核心逻辑阻断，但交付证据必须如实改写或在脚本中固定内存口径。
- `git diff origin/main --name-only` 与 CODEOWNERS 交叉后，触碰的保护路径正好是：`server/phpstan.neon.dist`、`tools/check-baseline-shrink.sh`、`tools/check-error-i18n.php`、`tools/dev-only-paths.txt`、`tools/error-i18n-baseline.json`、`tools/pre-merge.sh`。未见 `.github/`、`server/tests/security/`、`server/resource/security/`、`server/deptrac.yaml`、迁移文件、pet_retail/进销存或 `#95/#121/#147/#148/#149` 路径改动；新增内容扫描未见真实密钥/token。
- `git diff --check origin/main`：exit 0。

=== RUN COMPLETE ===
