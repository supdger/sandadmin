# N07：插件生命周期唯一执行器与恢复系统（1.x 关键路径）

## 独占文件范围（严禁越界修改其他包文件）
- `server/plugin/sandadmin/src/Module/Package/PackageExecutor.php`
- `server/plugin/sandadmin/src/Module/Package/PackageJournal.php`
- `server/plugin/sandadmin/src/Module/Package/PluginRegistry.php`
- `server/plugin/sandadmin/src/Module/Package/DbalPluginRegistry.php`
- `server/plugin/sandadmin/src/Module/Package/MemoryPluginRegistry.php`
- `tools/package-ops`
- 新增生命周期执行、回执与恢复类及配套单元/故障注入测试

## 核心交付与验收
1. **唯一生命周期执行器**：统一承接安装、升级、启用、停用、卸载、保留数据重装、以及离线受控维护清理编排；网页通道只登记申请，所有真实副作用均由本执行器串行认领执行。
2. **串联 N01/N02/N03/N05/N06**：按冻结加锁顺序（租约 -> 迁移锁 -> 发布锁）调用 N06 包校验/数据库兼容闸、N02 多命名空间迁移器、N05 不可变 assembly 原子装配与 N01 7 态持久注册及对象所有权登记。
3. **回执与真实恢复**：记录每步迁移与文件落盘回执（`PackageJournal`），任何一步中断均可确定性恢复或回退至安全态，**未确认的残留绝不得报告为成功**；卸载永远保留业务数据表（D03 红线）。
4. **CLI 与网页状态一致**：确保 `tools/package-ops` 与数据库注册表、运行清单状态完全一致。
5. **完整故障注入测试**：覆盖安装/升级/卸载/启停全链路、中途失败恢复、保留数据重装、锁竞争与 MySQL/PG 双库失败边界。

## 必须遵守的硬规则
1. 先通读 `AGENTS.md`、`.agents/`、`.devin/`、`contract/openapi.yaml`、`contract/api-conventions.md`、`server/plugin/sandadmin/contract/kernel-api-surface.json` 以及同目录 `design_contract.md` 中 N07 全部要求。
2. 严禁使用任何子代理（No subagents）；严禁擅自启动独立 MySQL/PG 容器（自动化测试除外）；未发 Packagist 代码绝不放进 `vendor/`。
3. **提交 PR 前必须本地跑通 `bash tools/pre-merge.sh --fast` 且确保命名自查（变量主体 <=3 词、常量/函数主体 <=4 词、禁止数字后缀与 Info/Data 空泛后缀）、PHPStan、PHPUnit 全部 0 FAIL**。
4. 清理所有临时目录与日志，创建指向 `main` 的 PR，输出 PR 链接、改动清单、契约核对与门禁结果。
