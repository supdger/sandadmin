# N08：插件执行权限、运行状态及流式身份隔离

## 独占文件范围（严禁越界）
- `server/plugin/sandadmin/src/Application/Plugin/`
- `server/plugin/sandadmin/src/Domain/Plugin/`
- `server/plugin/sandadmin/src/Http/PluginHttpEntry.php`
- `server/plugin/sandadmin/src/Http/BizKernel.php`
- `server/plugin/sandadmin/src/Infra/Db/Connection/PluginExecutionScope.php`
- `server/plugin/sandadmin/src/Infra/Db/Connection/PluginConnectionIdentity.php`
- `server/plugin/sandadmin/src/Infra/Db/Connection/DeferredPluginRegistry.php`
- `server/plugin/sandadmin/src/Bootstrap/ExecutionAssemblyGuard.php`
- `server/plugin/sandadmin/src/Application/Stream/`
- `server/plugin/sandadmin/src/Domain/Stream/`
- `server/plugin/sandadmin/src/Infra/Stream/`
- `server/plugin/sandadmin/config/stream.php`
- `server/config/container.php`
- 配套单元与并发隔离测试

## 核心交付与验收
1. 统一插件执行资格判定、状态版本与多 Worker 缓存即时失效（停用后新请求零放行，绝不依赖 5 秒 TTL 拖延）。
2. 插件执行身份与受控数据库连接边界（禁止插件直接使用原始宿主数据库权限），多 Worker 间身份与状态零泄漏。
3. 安全流式会话（SSE 断线、授权变化、插件停用与超时均能确定性终止，保持背压与限额）。
4. 最小化插件 SDK、宿主数据受控查询服务与受控扩展点。

## 必须遵守的硬规则
1. 先通读 `AGENTS.md`、`.agents/`、`.devin/`、`contract/openapi.yaml`、`contract/api-conventions.md`、`server/plugin/sandadmin/contract/kernel-api-surface.json` 以及同目录 `design_contract.md` 中本施工包的全部要求。
2. 严禁修改独占范围之外的文件，严禁越界碰其他施工包文件。
3. 严禁使用任何子代理（No subagents）；严禁擅自启动独立 MySQL/PG 容器（自动化测试除外）；未发 Packagist 的代码绝不放进 `vendor/`。
4. 严格遵守仓库命名规范与门禁：**提交 PR 前必须本地跑通 `bash tools/pre-merge.sh --fast` 且确保命名自查（变量主体 <=3 词、常量/函数主体 <=4 词、禁止数字后缀与 Info/Data 空泛后缀）、PHPStan、PHPUnit 全部 0 FAIL**。
5. 提交后清理所有临时目录与日志，创建指向 `main` 的 PR，并在输出中给出 PR 链接、修改文件清单、契约核对和门禁结果。

