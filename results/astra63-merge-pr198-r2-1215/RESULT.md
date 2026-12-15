# 安全与多组织整合 PR #198 Astra 6.3 终审与审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

**PR #198 终审驳回，剩余 2 项 P1 阻断。**

HEAD `a7743a28f0db0342bdf7f76932e7074781120967`  
基线 `1cc5b61883f19e34f36d747f74ca89bac4fd3075`

| 核验项 | 结果 |
|---|---|
| 封存迁移、数据库底座 | ✅ 0001–0012 逐字节未变 |
| 新增双库迁移 | ✅ 0013–0051 连续，各 39 组同名回退齐全 |
| 业务红线、SandIAM 隔离 | ✅ 未见越界 |
| TLS、SSRF 端口防护 | ✅ 未发现绕过 |
| 常驻内存组织上下文 | ✅ 请求结束清理，未见跨请求污染 |
| 数据范围与授权 | ❌ 存在越级授权缺口 |
| MFA、sudo、认证故障 | ✅ 恢复码仅授予 180 秒重绑窗口，认证故障拒放 |
| 防篡改审计、出箱 | ❌ 链头回退漏检，出箱事务未见阻断 |
| OpenAPI、双库契约 | ✅ 118 个操作、23 个 sudo 标记一致，198 个 SQL 摘要匹配 |
| PHPStan、测试完整性 | ✅ 未新增基线或放宽门禁 |
| GitHub 检查 | ✅ 采信已实测全绿，`MERGEABLE` |

**阻断 1｜角色授权缺少权限及数据范围上限**

`RoleService.php:339–387、586–649` 仅校验权限码合法性和自身防锁定，未限制授出权限及数据范围必须属于操作人现有授权范围。该入口原已存在，本次数据范围整合仍未闭合，与 `UserService.php:984–1049` 的授权约束不一致。

**阻断 2｜审计链校验可能接受异常回退的链头**

`AuditChainVerifier.php:52–93` 与 `DbalAuditStore.php:135–164` 仅校验链头以内的记录。可信检查点缺失或较旧时，同一快照中实际存在的更高序号事件可能被漏检，违反审计存储契约第 3 节。需补充双库一致快照尾部校验及回归。

本轮仅静态只读审计，未修改文件、执行迁移或重新运行测试。

模型实录：主 Agent `gpt-6.3-astra/high/openai`。子任务请求与实录一致，`astramedium__auth`、`astramedium__org`、`astramedium__audit`、`astramedium__egress` 均为 `gpt-6-astra/medium/openai`，`solhigh__contract`、`solhigh__schema` 均为 `gpt-6.1-sol/high/openai`。
=== RUN COMPLETE ===
