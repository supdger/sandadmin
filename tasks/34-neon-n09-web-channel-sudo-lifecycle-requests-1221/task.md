# N09：网页通道、sudo 二次验证及真实生命周期申请服务

## 独占文件范围（严禁越界）
- `server/plugin/sandadmin/src/Module/Package/PackageOps.php`
- `server/plugin/sandadmin/src/Module/Package/PackageGate.php`
- `server/plugin/sandadmin/src/Http/PackageController.php`
- `server/plugin/sandadmin/src/Http/LifecycleController.php`
- `server/plugin/sandadmin/src/Module/Lifecycle/`
- `server/plugin/sandadmin/src/Http/HostReadController.php`
- `server/plugin/sandadmin/src/Http/Middleware/CsrfMiddleware.php`
- `server/plugin/sandadmin/config/process.php`
- 新增高危批准与生命周期 Worker 类及配套测试

## 核心交付与验收
1. 彻底删除模拟市场与模拟进度，确保 GET 查询纯读取、无副作用，退役系统更新演示能力。
2. 落地操作级二次验证（sudo token）与真实上传隔离申请，严格遵守“网页只登记申请，由独立生命周期执行器完成业务操作”，卸载红线绝不暴露删表入口。
3. 落地内网与构建形态（只读/编译态）入口限制与运行清单查询接口，严格对齐 `contract/openapi.yaml`。
4. 覆盖未授权、撤权、过期、重复提交和生产受限路由拦截测试。

## 必须遵守的硬规则
1. 先通读 `AGENTS.md`、`.agents/`、`.devin/`、`contract/openapi.yaml`、`contract/api-conventions.md`、`server/plugin/sandadmin/contract/kernel-api-surface.json` 以及同目录 `design_contract.md` 中本施工包的全部要求。
2. 严禁修改独占范围之外的文件，严禁越界碰其他施工包文件。
3. 严禁使用任何子代理（No subagents）；严禁擅自启动独立 MySQL/PG 容器（自动化测试除外）；未发 Packagist 的代码绝不放进 `vendor/`。
4. 严格遵守仓库命名规范与门禁：**提交 PR 前必须本地跑通 `bash tools/pre-merge.sh --fast` 且确保命名自查（变量主体 <=3 词、常量/函数主体 <=4 词、禁止数字后缀与 Info/Data 空泛后缀）、PHPStan、PHPUnit 全部 0 FAIL**。
5. 提交后清理所有临时目录与日志，创建指向 `main` 的 PR，并在输出中给出 PR 链接、修改文件清单、契约核对和门禁结果。

