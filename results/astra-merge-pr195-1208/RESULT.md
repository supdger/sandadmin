# 第三步业务与生态六单整合 PR #195 Astra 6.2 最终审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

PR #195 的分支和 HEAD `6813be4a` 均已核实。指定快照记录 GitHub Actions **18/18 成功，0 失败、0 挂起**，共 9 个检查名称，各有两次成功记录。源码仍有以下放行阻断。[CI 快照](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/prs/pr-195.meta.txt)

| 子系统 | 只读核对结论 |
|---|---|
| 异步任务、调度、死信 | 队列有租约令牌，死信重放仅更新失败任务。调度仍会漏接管：已有执行历史的任务改为单次触发后，若节点在认领后退出，恢复逻辑会先判定任务已结束，跳过尚未完成的执行记录。[调度认领](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/server/src/Schedule/PdoScheduleStore.php:107) |
| 分片上传、站内通知 | 上传校验组织归属、对象键路径、分片长度和整文件摘要，启动时会拒绝已声明的生产多副本使用本地盘。新增的通知批量已读接口在正式包中取不到登录身份，已登录用户也会收到 401。[通知身份装配](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/server/src/Module/Notification/NotificationRuntime.php:79) |
| 配置、字典、导入导出 | CSV 表头和数据均经公式防注入编码。字典有两条写入路径：后台新增选项不推进字典版本，另一请求随后保存旧快照仍能通过版本检查，并删除刚新增的选项。[后台新增](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/server/src/Module/Dict/DictService.php:196) · [快照删除](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/server/src/Infra/Dictionary/DbalDictionaryStore.php:157) |
| 开放 API、Webhook | HMAC 覆盖原始请求目标和请求体，验签后由 Redis 原子占用 nonce。**密钥轮换可用旧状态覆盖并发吊销，使密钥重新生效。** Webhook 有出站地址复查和 DNS 固定，但到期记录未经原子认领，并发投递可重复发送、覆盖熔断计数。[密钥轮换](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/server/src/Module/OpenPlatform/ApiKeyService.php:66) · [投递查询](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/server/src/Infra/Db/OpenPlatformStore.php:158) |
| 插件生态 | 清单解析和候选包依赖检查已实现。正式 CLI 安装、升级、卸载直接调用包执行器，跳过生命周期钩子。即使走生命周期服务，后置钩子失败时也可能恢复旧账本，却留下新版文件。[CLI 入口](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/tools/package-ops:286) · [包回滚方法](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/server/src/Module/Package/Lifecycle/PackageExecutorOperation.php:72) |
| SandAI 内置运行层 | 工具执行前检查白名单、组织、操作人权限及高危一次性确认。配额租约固定为 180 秒，供应商串行回退可以超过该时长。新请求可占用已到期额度，旧请求随后仍能结算，组织月度 Token 和成本上限均可能被突破。[配额结算](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/server/src/Infra/Ai/DatabaseQuotaStore.php:73) · [预留统计](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/server/src/Infra/Ai/DatabaseQuotaStore.php:156) |

**迁移与范围。** 实际新增 `0030–0036`，均在约定区间。7 个编号覆盖 PostgreSQL、MySQL 两库及升级、回退，共 28 个 SQL 文件。封存的 `0001–0007` 未改，未见 `pet_retail`、进销存或旧 `sand-package` 改动。变更日志将插件迁移 `0036` 误写为 `0008`。[变更日志](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/CHANGELOG.md:14)

**测试与豁免。** PR 未新增集成测试替身、跳过标记或 PHPStan 豁免，并移除了 5 处跳过标记。HEAD 仍有 **29 处 `markTestSkipped()` 和 1 处 `FakeUsageAccess`**，未达到要求的零存量。只读门禁实测为「集成违规=30，基线=35」；这些数字是源码位置数，CI 快照未提供实际跳过用例数。本轮未重跑数据库集成测试。[跳过位置](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/server/tests/Integration/Support/PgFileCase.php:66) · [替身位置](/Users/supdger/agent-work/assistant/astra-merge-pr195-1208/repo/server/tests/Integration/Application/File/FileFlowPgTest.php:147)

终审实录为 `gpt-6.2-astra/high`。子任务 `queue_upload`、`transfer_webhook`、`ecosystem_ai` 请求与实录均为 `gpt-6.2-astra/high`，`gate_scope` 均为 `gpt-6.2-astra/medium`，provider 均为 `openai`。

=== AUDIT REPORT END ===
=== RUN COMPLETE ===
