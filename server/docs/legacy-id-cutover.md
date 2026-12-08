# 存量自增表切换应用发号签核门禁

`LegacyIdPolicy` 的缺省模式是 `compat`：不改变 PostgreSQL 默认自增/identity 行为，也只保留既有 MySQL 兼容写点（用户导出文件、安装包文件、登录会话、用户导出任务）显式雪花发号。`leased` 不是“配一个字符串就启用”，必须由启动门禁在同一进程中一次性装配；运行期不能热替换。

## 启用前必须同时具备的证据

`DB_LEGACY_SNOWFLAKE_EVIDENCE` 使用分号分隔字段：

```text
target=sha256:<64hex>;release=<迁移发行版>;floor=<正十进制>;writers=sha256:<64hex>;drain=sha256:<64hex>;recovery=<恢复引用>;approval=<签核引用>
```

启动时逐项强绑定，任一不一致即拒绝启动：

- `target`：当前物理写库摘要。PostgreSQL 绑定 `system_identifier + current_database + public schema`，MySQL 绑定 `@@server_uuid + DATABASE()`；摘要不含口令或连接串。
- `release`：当前仓迁移文件头中的最新 `release_version`。
- `floor`：与 `DB_LEGACY_SNOWFLAKE_FLOOR` 完全相同；新号未超过该下界时写入失败，不循环取号等待越界。
- `writers`：`server/database/id-strategy.json` 中本期受控表与延期 `task_run` 的 writer 清单 canonical JSON 摘要；增加、删除或改名 writer 后旧签核自动失效。
- `drain`：`DB_LEGACY_SNOWFLAKE_DRAIN_FILE` 指向的旧 writer 排干证明文件字节摘要。
- `recovery` / `approval`：恢复凭据和签核记录引用；只保存引用，不保存密钥材料。

排干证明是 JSON，至少包含：

```json
{
  "target": "sha256:<同 evidence.target>",
  "release": "<同 evidence.release>",
  "floor": "<同 evidence.floor>",
  "writers": "sha256:<同 evidence.writers>",
  "drained_epoch_seconds": 1780000000
}
```

它用于证明切换前旧 writer 已停止并被排除在写路径之外。证明文件本身应由切换 runbook 生成并随签核归档；不要把数据库口令、 witness 私钥或审批密钥写入该文件。

## 受控范围

本期 `leased` 只覆盖：

- `sand_system_file`
- `sand_system_session`
- `sand_system_lifecycle_request`
- `sand_system_audit_log`
- `sand_system_idempotency_key`

`sand_system_task_run` 必须继续留在延期集合。除既有 `UserService::export` MySQL 兼容写点外，其余任务 writer 不允许显式发号；任何 `DB_LEGACY_SNOWFLAKE_TASK_RUN` 真值配置都会拒绝启动。

## compat 行为口径

`compat` 下：

- PostgreSQL 全部受控表继续数据库默认取号；
- MySQL 只保留上述四个既有显式雪花写点；
- `PdoFileRepository::insert`、`PdoCleanupQueue::enqueue`、`PdoTaskStore::insert` 等其余 writer 继续数据库默认取号；
- 未知 writer 无论模式都会冻结写入，防止绕过 `id-strategy.json` 登记。

## 运维步骤边界

1. 先在目标库完成备份/恢复演练并记录 `recovery` 引用。
2. 停止或隔离旧 writer，生成排干证明。
3. 由发布签核记录把目标库、发行版、floor、writer 清单和排干证明放在同一审批中，得到 `approval` 引用。
4. 配置 `DB_LEGACY_SNOWFLAKE_MODE=leased`、floor、evidence 与 drain 文件后启动；启动失败必须回退配置并重新签核，不能跳过校验。
5. 切回 `compat` 前必须先停新 writer。PostgreSQL 序列不因显式雪花自动前移，MySQL 下一个自增值可能随显式大值前进；两者都必须用测试库验证默认取号不撞已提交行，不能把重置序列或改现存 id 当回退手段。
