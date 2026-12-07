这次把后端接口错误文案的国际化底座搭起来了：错误码会生成文案 key 和中文语言包，已改造的错误路径统一从语言包取文案，硬编码中文也有扫描门禁和只减不增基线。PR 是 https://github.com/supdger/sandadmin/pull/165 ，保持 ready、未合并。快档检查通过，reviewer 独立复核最终 PASS。没有需要另外申请收费模型才能做的部分；dependency-audit 的红点是既有 phpmailer 新漏洞通告，不是本 PR 引入。

## 交付

- 分支：`feat/backend-error-i18n-1206`，HEAD `d3ee611`
- PR：https://github.com/supdger/sandadmin/pull/165 （OPEN、ready、unmerged）
- 契约生成：`ErrorCodeRegistry::MESSAGE_KEYS`、生成的 `zh_CN/error.php`
- 手写 detail 包：`server/resource/translations/zh_CN/error_detail.php`
- 运行时入口：`server/src/Application/Error/ErrorText.php`
- 门禁：`tools/check-error-i18n.php` + `tools/error-i18n-baseline.json` + PHPUnit `ErrorI18nGateTest`

## 验证

- `php tools/contract-build --check`：PASS
- `php tools/check-error-i18n.php`：PASS
- `cd server && vendor/bin/phpstan analyse --no-progress --error-format=raw --memory-limit=1G`：PASS
- `tools/pre-merge.sh --fast`：PASS；PHPUnit unit `OK (1311 tests, 9446 assertions)`；dev-only、TypePHP diff、strict types、deptrac、命名自查均过
- reviewer：PASS（第二轮 REJECT 项已修复后终审通过）

## 边界

- 未建库、未建表、未迁移。
- 未改 PR #95/#121/#147/#148/#149 文件路径；未碰 pet_retail、进销存。
- 未改核心登录/权限业务流程；只机械替换错误文案来源。
- 存量硬编码尚未全部清完，已用 179 个文件左右的计数基线冻结，后续按模块收缩。

## 待申请收费模型

无。

## 非阻塞风险

- `dependency-audit` 仍红：既有锁定的 `phpmailer/phpmailer <7.4.0` 命中 2026-12-04 新发布 advisory；本 PR 未新增或升级依赖，建议另开依赖安全单处理。
- `ErrorText` 每次静态调用都会重建 Translator，错误路径可接受，后续可优化成注入/缓存式文案服务。
- baseline 为避开 dev-only 文本门禁使用 JSON unicode escape， reviewer 已确认有效但建议后续做更显式的登记口径。

=== RUN COMPLETE ===
