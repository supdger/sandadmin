# N05：契约生成与不可变 assembly 原子装配

## 独占文件范围（严禁越界）
- `server/plugin/sandadmin/src/Contract/Build/`
- `server/plugin/sandadmin/src/Contract/GeneratedIntegrity.php`
- `server/plugin/sandadmin/src/Contract/SourceHash.php`
- `server/plugin/sandadmin/src/Bootstrap/ContractIntegrityGuard.php`
- `tools/contract-build`
- 新增 assembly 构建与原子发布类及配套单元/集成测试

## 核心交付与验收
1. 严格按受管插件集合收集（移除旧机制扫描兜底），完整聚合路由、权限、错误码、MCP 及连接预算。
2. 生成静态插件调用器与候选目录，全量产物摘要校验（任意成员缺失或摘要异常绝不得激活）。
3. 原子版本切换与失败恢复（生成中断绝不污染现役版本），插件声明冲突在发布前硬拦截，绝不修改第三方包源码。
4. 保持 `php tools/contract-build --check` 与 `bash tools/pre-merge.sh --fast` 全绿。

## 必须遵守的硬规则
1. 先通读 `AGENTS.md`、`.agents/`、`.devin/`、`contract/openapi.yaml`、`contract/api-conventions.md`、`server/plugin/sandadmin/contract/kernel-api-surface.json` 以及同目录 `design_contract.md` 中本施工包的全部要求。
2. 严禁修改独占范围之外的文件，严禁越界碰其他施工包文件。
3. 严禁使用任何子代理（No subagents）；严禁擅自启动独立 MySQL/PG 容器（自动化测试除外）；未发 Packagist 的代码绝不放进 `vendor/`。
4. 严格遵守仓库命名规范与门禁：**提交 PR 前必须本地跑通 `bash tools/pre-merge.sh --fast` 且确保命名自查（变量主体 <=3 词、常量/函数主体 <=4 词、禁止数字后缀与 Info/Data 空泛后缀）、PHPStan、PHPUnit 全部 0 FAIL**。
5. 提交后清理所有临时目录与日志，创建指向 `main` 的 PR，并在输出中给出 PR 链接、修改文件清单、契约核对和门禁结果。

