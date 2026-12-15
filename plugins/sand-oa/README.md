# sand-oa 物业资产与合同演示插件

单租户后台演示版：管理物业房间资产、租赁合同、租赁状态人工调整与批量房态查询。插件声明依赖 `sand-spatial`，首版数据库目标为 MySQL 8.4+；迁移写法保持在 PostgreSQL/MySQL 可共同执行的子集内。

## 范围

- 只做后台 Web 端；不做前台、移动端、工作流、节点范围授权，也不加入 `org_id`。
- 业务主键使用应用层雪花 `bigint`，接口输出字符串。
- 租赁状态默认按有效合同实时核算，物业管理员可在权限保护下人工覆盖或恢复自动核算。
- 合同生效、续租、提前退租、终止都在同一数据库事务内完成资产行锁、重叠租期校验、登记表写入/释放与日志留痕。

## 批量房态接口

`POST /api/plugins/sand-oa/v1/room-lease-status`

请求：

```json
{"spatial_node_ids":["123","456"]}
```

响应的 `data.items[]` 包含 `spatial_node_id`、`lease_status`、`color_semantic`、资产摘要与当前有效合同摘要。颜色语义：`leased=blue`、`expiring=orange`、`vacant=green`、`self_use=purple`、`maintenance=gray`。

## 测试

```bash
cd plugins/sand-oa
php ../../server/vendor/bin/phpunit -c tests/phpunit.xml
```

本演示包的测试不依赖宿主核心表；事务桥接测试会自建最小 `spatial_usage_registry` 夹具表验证同事务回滚。默认用 SQLite 内存库跑逻辑，设置 `OA_TEST_DSN` / `OA_TEST_USER` / `OA_TEST_PASSWORD` 后可在 MySQL 8.4 实测迁移、行锁与事务。
