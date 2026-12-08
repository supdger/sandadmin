-- sandadmin 1.x 宿主 · 迁移 0008 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名回退迁移；由迁移执行器按账本执行一次。
-- 删除会丢失防重水位；已登记过节点的库禁止此回退。
-- 本回退只用于通过隔离测试门禁、消费者已停止且表内零行的测试库；生产不执行回退脚本。

DROP TABLE IF EXISTS sand_system_id_node;
