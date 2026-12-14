commit e41ddd323052afca547c5f26050ba3a27339e4a6
升级：guzzlehttp/guzzle 7.15.5→7.18.0、guzzlehttp/psr7 2.13.1→2.13.7、nesbot/carbon 3.14.0→3.15.2、smalot/pdfparser 2.12.5→2.15.0（传递依赖：guzzlehttp/promises 2.5.3→2.6.2、symfony/polyfill-*、symfony/translation 7.4.17→7.4.26、symfony/clock 7.4.8→7.4.21、symfony/translation-contracts 3.7.1→3.8.1，均留在原大版本）
composer audit --locked：0 漏洞（No security vulnerability advisories found，exit 0）；bash tools/pre-merge.sh --fast：全部门禁通过（exit 0，PHPUnit 1415 tests / 9689 assertions OK，PHPStan level max 无错误）

## 验证命令与结果

| 命令 | 结果 |
| --- | --- |
| `cd server && composer audit --locked` | No security vulnerability advisories found.（exit 0） |
| `cd server && composer validate --strict --no-check-publish` | ./composer.json is valid（exit 0） |
| 仓库根 `bash tools/pre-merge.sh --fast` | 全部门禁通过（exit 0），PHPUnit unit 套件 1415 tests、9689 assertions 全绿 |

## 修改文件

- `server/composer.lock`（唯一改动文件，+153/-69 行）；`composer.json` 未改——现有约束 `guzzlehttp/guzzle ^7.9`、`smalot/pdfparser ^2.12` 本身兼容修复版本，无需调整。

## 升级方式

```
composer update guzzlehttp/guzzle guzzlehttp/psr7 nesbot/carbon smalot/pdfparser \
  --with-all-dependencies --with symfony/translation:7.4.* --with symfony/clock:7.4.* \
  --no-scripts --no-interaction
```

- 第一轮不加 `--with` 时传递依赖 symfony/translation/symfony/clock 被拉到 8.0 大版本，违反最小升级原则，故回退后用临时约束把它们留在 7.4 系列重做（`--with` 只是本次解析的临时约束，未写入 composer.json）。
- 修复前 audit 共 10 条 advisory：guzzlehttp/guzzle 5 条（low×3/medium×2，代理凭据泄露、主机校验绕过等）、guzzlehttp/psr7 1 条（medium，括号主机混淆）、nesbot/carbon 2 条（medium，isoFormat/fromString 二次方复杂度）、smalot/pdfparser 2 条（high，递归/二次方 DoS）。修复后 0 条。

## 本地验证环境说明（与改动无关，仅记录）

- 单分支克隆缺 `origin/main`，导致 pre-merge 的 diff 类检查（契约一致性、测试完整性基线）误报；`git fetch origin +refs/heads/main:refs/remotes/origin/main` 后恢复正常。
- `composer update --no-scripts` 不会触发插件发布钩子，`server/plugin/` 缺失导致路由门禁误报；按 CI 同等方式 `composer install`（带 scripts）后恢复正常。注意 install 的 webman 骨架会覆盖 `server/webman`、`server/windows.php` 两个已跟踪文件（文件注释里自己声明的已知行为），提交前已 `git checkout` 还原，未进入 commit。
- 本机 php.ini `memory_limit=128M` 导致 PHPStan level max 子进程崩溃；用 `PHPRC=/tmp/php-ini-sand`（memory_limit=2G）重跑 pre-merge 后全绿。这是本机环境限制，不是代码问题——单独用 2G 内存跑 phpstan 结果为 `[OK] No errors`。

## 推送

`git push origin feat/plugin-scaffold-and-docs-1213`：`7ddfcf9..e41ddd3`，正常 fast-forward 推送，无 force。
