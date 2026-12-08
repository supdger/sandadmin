在仓库 supdger/sandadmin 的现有分支 feat/backend-error-i18n-1206（PR #165）上，一次性修复 Astra 6.2 第二轮终审指出的剩余 4 项阻断与 1 项快档 CI 失败，不要新开 PR，不要合并 PR，不要提问：

1. 修正硬编码中文扫描器的误报和漏报：
   - 不再把 CLI 标准错误输出（如 `TaskCli.php:33` 经 `server/bin/task-show.php:24` 写 stderr 的“配置加载失败”）误收进接口错误文案基线；
   - 修复按整行跳过 `error_log` 导致的两个缺陷：多行日志里的中文会被误报、同一行含 `error_log` 字样的接口文案会漏报；为这两种情况补齐回归测试。
2. 落实基线“只减不增”检查：
   - 当前门禁只比较同一提交里的源码和基线，同时扩大两者仍可通过。参考 `tools/pre-merge.sh:160` 的基线保护方式，对照目标分支逐文件、逐文案拒绝新增基线条目或计数增长，并补负例测试。
3. 移除基线生成器对开发专用符号（如 `McpController`）的特殊转义编码：
   - 改为在 `tools/check-dev-refs.php` 中显式界定审计元数据文件的检查范围，保留对实际源码的检测，不靠转义绕过检查。
4. 保留三个异常原有的公开调用签名：
   - `SessionExpiredException`、`UnauthenticatedException` 保留首个 `string $message`（以及异常链）参数，`FileException::invalid()` 保留自定义提示参数；仅当未传自定义提示时由响应装配层按码翻译默认文案，且仍保持 Domain 不反向依赖 `Application\Error\ErrorText`，补齐兼容单测。

硬红线：
- 禁止改动 `pet_retail`、进销存、已下线旧 `sand-package`、或双库正式迁移目录封存的 `0001-0007` SQL。
- 完成后运行 `tools/pre-merge.sh --fast`、phpunit、phpstan 全部通过后推送回 `feat/backend-error-i18n-1206`，等待 PR #165 的 GitHub Actions 16/16 全部转绿，在 RESULT.md 首段列出 4 项修改证据和最新 commit SHA，末行输出 `=== RUN COMPLETE ===`。
