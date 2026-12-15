# 权限版本一致性候选契约（Redis / Outbox）

状态：候选契约；接口落点为 `Sandadmin\Domain\Auth\AuthzVersionCache` 与 `Sandadmin\Domain\Auth\AuthzVersionOutbox`。本文不新增生产建库或迁移。

## 权威顺序

1. `sand_system_user.authz_version` 是唯一权威版本；Redis 只是旁路缓存。
2. 角色、菜单、数据范围、用户角色关系或账号安全状态变化时，业务更新与版本 `authz_version + 1` 必须在同一数据库事务内完成。
3. 会话或机器令牌携带的版本与权威版本不一致时立即拒绝，并触发幂等重算；重算失败不得放行旧凭证。
4. 用户不存在、停用、软删或版本缺失时按无权限处理，严禁降级为全量可见。

## Outbox 写入契约

- 事件表由后续迁移提供，建议字段：`id` 单调递增、`event_key` 唯一、`aggregate_type='user_authz'`、`aggregate_id`、`cause`、`payload_json`、`created_time`、`published_time`。
- 事件写入必须与权限业务更新共用同一个本地事务；relay 只能投递已提交事件。
- 单批用户事件 payload 至少包含去重后的 `user_ids`、`cause`、`schema_version=1`；菜单等全局事件使用 `aggregate_id='all'`。
- relay 按 `event_key` 或 `id` 幂等去重，可重投；消费方不得依赖“恰好一次”。
- PostgreSQL 15+ 可用 `FOR UPDATE SKIP LOCKED` 抢占未发布批次；MySQL 8.4 LTS+ 使用同一语义的 `FOR UPDATE SKIP LOCKED`。实现不得依赖数据库专有 JSON 运算符。

## Redis 缓存契约

- 键建议：`sand:authz:v1:{user_id}` 存整数版本，`sand:authz:generation` 存全员代际；键必须有租户/环境前缀配置，禁止裸 `FLUSHDB`。
- 写入只能单调前进：用 Lua 或等价原子 compare-and-set，仅在新版本不小于已存版本时写入；不得把旧快照覆盖新快照。
- 单体失效删除用户键；全员失效递增代际键，不扫描、不清库。
- 缓存读取失败按未命中回源；缓存写入失败只记录并依赖数据库权威结果，鉴权仍 fail-closed。
- TTL 只是兜底，不作为正确性来源；正确性来自 outbox 触发失效与读取时权威校验。

## 双库一致性底线

- PostgreSQL 15+ 与 MySQL 8.4 LTS+ 都只依赖原子 `UPDATE ... SET authz_version = authz_version + 1`、事务和约束好的外键；不读写硬编码版本值。
- 业务事务提交前不得先更新 Redis；提交后 relay 失效失败可重试，数据库仍是权威，因此不会造成越权放行。
- 备份恢复、主从延迟或缓存回退导致版本不一致时，校验器必须拒绝并触发重算，而不是信任较新的缓存。
