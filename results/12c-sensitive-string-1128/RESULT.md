# 12c M-04 SensitiveString 和统一脱敏 — RESULT

日期：2026-11-28。状态：**已完成本轮交付并通过独立验收；PR 已开且保持未合并、未发布、未部署**。

## 1. 交付定位

- 仓库：`supdger/sandadmin`
- 工作树：`/Users/supdger/agent-work/assistant/12c-sensitive-string-1128/worktree`
- 分支：`feat/sensitive-string`
- 开工基线：`5360129459241f4e0531fe3483f7c1f19119f7cd`（开工时 `origin/main`）
- 最终 HEAD：`1e98baf58e07d3ca3843ca11949265558e727533`
- PR：#121 <https://github.com/supdger/sandadmin/pull/121>
- PR 状态：`OPEN`、非 draft；base `main`；head `feat/sensitive-string`；`mergedAt=null`；`mergeable=MERGEABLE`；`mergeStateStatus=UNSTABLE`。`UNSTABLE` 仅因 dependency audit 类检查失败，详见 CI 状态。
- 是否真正有代码改动：**是**；`59 files changed, 1464 insertions(+), 121 deletions(-)`。
- `origin/main..HEAD` 三个提交：
  1. `4d09cc9 feat(security): SensitiveString 与统一输出脱敏`
  2. `068e0f2 fix(security): 收口启动与 MCP 输出脱敏`
  3. `1e98baf fix(security): 保留追踪标识并切断启动异常泄露`

## 2. 独立验收结论

**独立验收：通过。** 未参与实现的 `dv-verifier` 复跑门禁与行为证据后，结论为通过。

验收闭环简述：

- 第一轮独立验收曾不通过，问题集中在 CLI/startup/MCP 动态输出未完全收口、MCP dev 仍保留独立规则表、部分敏感字段与值形态覆盖不足。
- 第一轮返工 `068e0f2` 收口 `sand-publish`、support bootstrap 与六个启动守卫输出，补强统一规则表，并把 MCP dev `LogRedactor` 改为委托统一 `Redactor` 的兼容薄壳。
- 第二轮独立验收曾不通过，问题是真实 32hex `request_id` 被裸 hex 规则误掩码，以及 bootstrap guard 虽然先脱敏打印、但仍 rethrow 原始异常对象。
- 第二轮返工 `1e98baf` 在统一 `Redactor` 内加入精确追踪标识豁免，并把六个 bootstrap guard 改为抛出无 `previous` 链的同类型新异常。
- 最终独立验收复跑门禁与行为证据，确认上述阻断均已闭环，结论为通过。

## 3. 需求逐项对照

### 3.1 SensitiveString

已实现：

- `SensitiveString` 对象内只保存字段级密文，不保存明文。
- `__toString()` / `jsonSerialize()` 输出 `[REDACTED]`。
- `var_export`、`serialize`、异常拼接不暴露明文。
- `reveal(FieldCipher)` 必须显式解密，杜绝无意字符串化泄露。
- `Crypto` 实现新增 `FieldCipher` 端口，接入 #102 的 `KeyProviderInterface` / `EnvKeyProvider` 当前与历史 keyver 解密链。
- `serialize/unserialize` 后仍不暴露明文，且可通过 `FieldCipher` 显式还原。

### 3.2 统一 Redactor 与规则表

已实现统一规则表与 `Sandadmin\Domain\Security\Redactor`：

- 敏感类型覆盖密码、令牌、密钥、手机号、证件号，并补 email。
- 字段名覆盖 `passwd`、`access_key`、`crypto_key`、`master_key` 等。
- 自由文本与结构化上下文覆盖键值、JSON、转义 JSON（含数值型敏感字段）、嵌套 context、Throwable message。
- URI userinfo 密码只掩码密码段，不删除整个 DSN。
- 裸 Bearer/Basic token 与裸 32 位以上 hex 掩码。
- 手机号保留前 3 后 4；中国大陆 18 位身份证保留前 4 后 4；短护照/证件号在可隐藏位数过少时保守全掩码。
- MCP dev 旧 `Infra\Mcp\Dev\LogRedactor` 已变为委托统一 `Redactor` 的兼容薄壳，无第二套独立规则表。

### 3.3 request_id / O1 追踪标识

已实现并复验：

- `request_id`、`trace_id`、`task_id`、`run_id`、`attempt_id`、`correlation_id`、`span_id` 等精确追踪字段，在完整值符合安全标识符字符集 `[A-Za-z0-9_-]{8,128}` 时，豁免裸 32hex 规则。
- 该豁免覆盖 context、普通文本、JSON、转义 JSON，以及 `X-Request-Id` / `x-request-id` 形态。
- 独立复验真实 32hex request id 在 context/text/JSON/escaped/X-Request-Id 中保留。
- 无标签裸 32hex 仍脱敏；`token`/`secret`/`access_key` 等敏感标签下的 32hex 仍脱敏；追踪豁免不能成为敏感字段绕过。
- 非安全标识符字符集的值不豁免，仍按普通文本进入后续脱敏规则。

### 3.4 日志、CLI 与启动输出

已实现：

- `default` 与 `security` Monolog 通道均挂载 `LogRedactor` processor，处理 `message`、`context`、`extra` 与异常消息。
- 宿主内直接 `error_log` 收口到 `RedactingErrorLog`，与 Monolog/CLI 共用统一规则表。
- 任务 CLI、迁移命令、`sand:publish` 动态输出、六个 bootstrap guard 与 support bootstrap 动态输出均收口到 `CliOutput`/`Redactor`。
- 六个 bootstrap guard 不再 rethrow 原始异常对象；先输出脱敏原因，再按原类型契约抛出不带 `previous` 链的新异常。
- `SiteOriginGuard` 行为测试证明捕获异常的 `getMessage()` 与 `(string)$throwable` 都不含 URI userinfo password plaintext，类型保持 `InvalidArgumentException`，`previous` 为 null。
- `ProductionDebugGuard` 无 autoload fallback 只输出并重抛固定拒启 `RuntimeException`，不回显原异常细节。

## 4. 四条硬验收路径

四条验收路径均有行为测试和独立复验：

1. **日志**：敏感值写入 message/context/exception 后，最终 Monolog 内存流不含 plaintext；独立 Monolog 复验输出 `request_id_preserved=yes; secret_plain=no`。
2. **`var_export`**：导出串不含 plaintext。
3. **`json_encode`**：JSON 不含 plaintext，`SensitiveString` 输出 `[REDACTED]`。
4. **异常信息**：异常拼接/字符串化不含 plaintext。

补充：`serialize/unserialize` 已覆盖；独立 `php -r` 复验确认 toString/var_export/json/serialize/exception 均 `plain? no`，roundtrip ok，`mcp_has_RULES=no`。

## 5. X3 / O1 回答

### X3 密钥

- 密钥管理复用 #102 的 `KeyProviderInterface`、`EnvKeyProvider` 与当前/历史 keyver 解密链。
- 本 PR 不引入明文密钥，不把密钥写入仓库、日志、测试夹具或 PR 正文。
- `server/docs/crypto-encrypted-fields.md` 已写入年度轮换口径：当前主密钥至少每一年轮换一次；到期或怀疑泄露时立即轮换。
- `crypto:rotate` 执行器仍未实现，需另排；不影响本 PR 的字段加密使用端口与脱敏交付。

### O1 日志

- 日志与 CLI 输出统一脱敏已落地。
- 脱敏不再破坏安全 request id 的排障关联。
- request_id 主线贯穿与结构化 JSON 日志属于 M-18，不在本 PR 范围内，本 PR 不声称完成该部分。

## 6. 面向用户文字与错误码

- 未新增后台业务界面的中文用户文案。
- 无 autoload 独立自检场景使用固定中文拒启提示，不携带变量、秘密或原异常原文。
- 新异常使用错误码：`SENSITIVE_REDACTION_FAILED`、`SENSITIVE_STRING_INVALID`、`CLI_JSON_ENCODE_FAILED`。
- `[REDACTED]` 是统一掩码标记，不是语言包文案。

## 7. 验证命令、退出码、关键输出

| 命令 | 退出码 | 关键输出/结论 |
| --- | ---: | --- |
| `cd server && vendor/bin/phpunit --testsuite unit` | 0 | `OK (775 tests, 7039 assertions)` |
| `cd server && vendor/bin/phpstan analyse --no-progress` | 0 | `[OK] No errors` |
| 仓根 `tools/pre-merge.sh --fast` | 0 | 结尾 `pre-merge --fast 全部通过`；含契约一致、危险函数扫描、dev-only 引用门禁、TypePHP `FAIL=0 WARN=0 豁免=0`、PHPUnit、PHPStan、命名 diff |
| naming diff `code` 子命令 | 0 | 通过；仅 `INFO 注释占比 *.php 1.8%` |
| naming diff `notes` 子命令 | 0 | 通过；仅 `INFO 注释占比 *.php 1.8%` |
| naming diff `terms` 子命令 | 0 | 通过 |
| `php tests/security/ProductionDebugTest.php` | 0 | `all passed`；含无 autoload 固定重抛、无 previous/原始异常细节断言 |
| `git diff --check` | 0 | 无 whitespace/error 输出 |
| `scan_change_quality.py` | 0 | `failures=0 review_leads=0 incomplete=0` |
| repository-review prepare/record/check | 0 | staged tree `b09da72d5c50bccedcd7d6c0d4f8fde1f448b686` 已记录并复核 `reviewed-for-long-term-maintenance` |
| 独立 `php -r` SensitiveString 复验 | 0 | toString/var_export/json/serialize/exception 均 `plain? no`；roundtrip ok；`mcp_has_RULES=no` |
| 独立 Monolog 复验 | 0 | `request_id_preserved=yes; secret_plain=no` |
| 独立 SiteOriginGuard fake userinfo password 复验 | 255 | plaintext 出现 0 次；捕获类型 `InvalidArgumentException`；message/string 无 plaintext；previous null |

补充说明：SiteOriginGuard 复验进程退出码 255 是预期的未捕获拒启退出路径；关键判定是 plaintext 出现 0 次、捕获类型正确、message/string 无 plaintext 且 previous 为 null。

## 8. CI 状态

- `release self-check`：**pass**。
- `composer audit`：**fail**。
- `frontend prod audit`：**fail**。

失败判断：

- 失败来自既有 lock/前端依赖的上游新 advisory，包括 `twig`/`symfony/http-kernel` 与 `i18next`。
- 本 PR 未修改 `server/composer.json`、`server/composer.lock`、pnpm lock 或前端源码。
- 依赖升级不在本轮授权与范围内，需另排。
- 因此 PR `mergeStateStatus=UNSTABLE` 不稳定仅因 dependency audit 类检查，不是 `release self-check` 或本 PR 单元/静态门禁失败。

## 9. 边界与未完成

- 未建库、未启库、未执行数据库迁移、未启动服务。
- 未碰前端；未修改 composer/pnpm lock、豁免、白名单或 baseline。
- 未读取、提交或外泄秘密。
- 任意手写 HTTP 字符串响应的全局兜底未实现；本 PR 保证 `SensitiveString` 类型级 JSON 不泄。该广义 HTTP 口径需另排或另行收窄，不计入本轮四条硬验收阻断。
- `SensitiveString::fromCiphertext()` 仍只检查非空，建议后续硬化；正常 `protect` 路径不受影响。
- 既有 Unit 文件 `DbalPluginRegistryTest.php` 使用 pdo_sqlite memory，不是本 PR 新增；本 PR 新增安全测试未连库。
- `crypto:rotate` 执行器未实现，需另排。
- PR 按任务要求保持未合并、未发布、未部署。

## 10. 模型记录

- 主代理系统标识：SWE-2.1 High。
- 本轮使用档案：`dv-scout`、`dv-executor`、`dv-implementer`、`dv-verifier`。
- 上述档案配置均为 `swe-2-1-high`。
- 本地 sessions.db/logs 未查到更细的 `generation_model` / `resolved_model_uid` 运行记录，因此不超出证据声称。
