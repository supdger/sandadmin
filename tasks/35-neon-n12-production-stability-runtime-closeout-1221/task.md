# N12：生产稳定性与宿主剩余基础能力收口

## 独占文件范围（严禁越界）
- 未由 N02/N03/N08 占用的数据库连接治理代码
- `server/plugin/sandadmin/src/Infra/Runtime/`
- `server/plugin/sandadmin/src/Infra/Observability/`
- 既有健康检查与运行预算模块
- `server/plugin/sandadmin/src/Module/Setup/`
- 宿主初始化及只读环境适配代码与配套测试
- 严禁修改 N01/N02/N03/N04/N05/N06/N08/N09 独占文件

## 核心交付与验收
1. 真实数据库连接断开恢复、主从切换治理、连接预算、超时与事务边界断言。
2. Webman Worker 资源监控、内存上限回收与运行状态观测指标完善。
3. 只读部署环境初始化适配与安装向导补缺（遵循默认端口 `8791` 与 `.env` 只放环境项铁律）。
4. 补齐 54 项基线中经实测确认的宿主基础能力缺口并附完整自动化测试。

## 必须遵守的硬规则
1. 先通读 `AGENTS.md`、`.agents/`、`.devin/`、`contract/openapi.yaml`、`contract/api-conventions.md`、`server/plugin/sandadmin/contract/kernel-api-surface.json` 以及同目录 `design_contract.md` 中本施工包的全部要求。
2. 严禁修改独占范围之外的文件，严禁越界碰其他施工包文件。
3. 严禁使用任何子代理（No subagents）；严禁擅自启动独立 MySQL/PG 容器（自动化测试除外）；未发 Packagist 的代码绝不放进 `vendor/`。
4. 严格遵守仓库命名规范与门禁：**提交 PR 前必须本地跑通 `bash tools/pre-merge.sh --fast` 且确保命名自查（变量主体 <=3 词、常量/函数主体 <=4 词、禁止数字后缀与 Info/Data 空泛后缀）、PHPStan、PHPUnit 全部 0 FAIL**。
5. 提交后清理所有临时目录与日志，创建指向 `main` 的 PR，并在输出中给出 PR 链接、修改文件清单、契约核对和门禁结果。

