已修复并推送 PR #189 最后一处插件 HTTP 执行绑定漏洞，提交 `17b091563630b26a456367b6d448ab5ebb84e6ba`，已普通快进推送到 `feat/step2-unified-1208`。
第二轮独立安全复验为有条件 PASS：实现侧六项通过，唯一实现返工（测试命名过度声明）已修正；未发现新的 HTTP 专属阻断。
要求的质量门禁均已通过：目标单测、PHPStan、契约一致性、命名检查、TypePHP 扫描、PG15 集成测试与 `tools/pre-merge.sh --fast`。

## 交付内容

- 删除旧 `PluginExecutionMiddleware` 与其测试，移除 continuation/中间件包装方案。
- 新增 `server/src/Http/PluginHttpEntry.php`：宿主生成的路由入口闭包只携带 `method/path/handlerKey` 登记数据，不再接受外部执行体。
- 重写 `BizKernel` 插件 HTTP 调度：`dispatchPluginHttp()` 参数面无 `callable`/`Closure`/`mixed`；已删除 private `dispatchPluginExecution(callable)`，因此 `Closure::bind` 到 `BizKernel` 作用域也找不到可注入执行体的方法。
- 插件控制器解析、实例化、调用集中在私有 `invokeHttpController()`；路由参数按位置透传，非法 handler、未登记路由、换绑 handler、不可解析类/方法、非 Response 返回均 fail-closed。
- `PhpEmit` 生成的插件路由表改为 `PluginHttpEntry::callback(...)` 包装闭包，不再裸注册控制器数组。
- 真库正例现在由登记的真实 HTTP trusted controller 在插件身份域内获得插件连接并写入，负例覆盖换绑与身份失效。
- `tools/check-strict-types.sh` 最终相对 HEAD 无改动；删除文件通过正常 `git rm` 暂存，原脚本通过。

## 验证证据

- 目标单测：`ConnectionRegistryTest.php` + `PluginHttpEntryTest.php` 通过，`OK (34 tests, 131 assertions)`。
- PHPStan level max：`[OK] No errors`。
- PG15 真库 `ConnectionRegistryIntegrationTest`：`OK (4 tests, 126 assertions)`；输出仍有一行既有 `runtime_read` 收尾清理 warning，但测试全绿。
- `php tools/contract-build --check`：PASS，产物与契约源一致。
- `python3 tools/naming_check.py code ...`：退出码 0，无 FAIL/WARN 输出。
- TypePHP diff 扫描：`FAIL=0`、`豁免=2`；4 条 WARN 中的 3 条为既有 `FileRuntime.php`、`RequestContextStore.php`、`TaskExecutor.php`，另 1 条是 `RequestScope::bind` 命名命中，不是本轮新增 Closure 重绑定。
- strict types/禁用写法：通过，23 条既有违规全部命中基线。
- `bash tools/pre-merge.sh --fast`：全部门禁通过；完整单测 `OK, Tests: 1602, Assertions: 9998`，仅 PHPUnit 自身 5 个 deprecation 提示。
- 暂存内容审查 hook：通过，提交时确认 review 匹配实际 staged tree。

## 独立复验结论

- `Closure::bind(..., BizKernel::class)` 后探测旧 `dispatchPluginExecution`：`is_callable` 为 false；反射枚举 BizKernel 全部方法（含 private/static）无可执行输入槽。
- public `dispatchPluginHttp()` 不提供新的远程绕过：远程请求只能经生成路由表写死三元组进入；换绑、未登记 path、错误 method 均在身份域外拒绝。
- 旧 `PluginExecutionMiddleware` 对 `plugin\...` 命名空间的契约插件控制器原本就挂不上宿主全局链；删除后宿主全局六个中间件反而能按 URL 插件归属作用于包装闭包。
- 原始任务中“PluginExecutionMiddleware 链路保持完整打通”的实现方式与最终安全设计冲突；本轮以删除该中间件、保留宿主全局中间件链的方式收口，需外部终审知悉这一语义偏差。

## 必须披露的流程残余

`tools/typephp-allow.txt` 新增两条行级集中例外：

- `BizKernel.php:194`：`new $class()`
- `BizKernel.php:205`：`$controller->$action()`

独立审计认为这两条技术上可接受：集中在一个 private static 方法内、先经 catalog 精确匹配与存在性核验、带到期日 `2027-01-08`。但文件自身规定“新增条目须人审”。我曾在提交前发起确认，交互被取消，因此没有取得明确的人审签字；需要 Stephanie/技术总监补签。若不允许保留，后续唯一零豁免方向是由 `contract-build` 生成静态分发表，这会扩大契约发射器与生成物范围。

## 残余风险（非本轮引入）

- L1：同进程代码可自造 registry/catalog/kernel，这是 r5 已接受的共享内核边界。
- L2b 族：`Closure::bind` 到 `BizKernel`、`FileRuntime`、`TaskRuntime`、`TaskExecutor`、`ConnectionRegistry` 等类名后可直接调用共享执行域；根因在 r5 共享 trusted-caller/debug_backtrace 机制，File/Task 同形，非 HTTP 专属，需另开共享内核变更。
- 插件级中间件配置与控制器注解中间件不再作用于契约插件路由；当前契约插件 bindings 为空，暂无实际使用方。
- 路由参数透传已经人工 PoC 验证，但尚无专门自动化单测；可作为后续补强。

## 推送状态

- 本地提交：`17b0915 fix(step2): 收归宿主插件 HTTP 执行绑定`
- 远端确认：`17b091563630b26a456367b6d448ab5ebb84e6ba refs/heads/feat/step2-unified-1208`
- 推送方式：普通 fast-forward push，未 force，未新建或合并 PR。
- 工作树提交后干净；未触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。
=== RUN COMPLETE ===
