-- sandadmin 1.x 宿主 · N01 旧版插件状态安全回填脚本（Expand-Contract 回填阶段）
-- 适用数据库：PostgreSQL 15+ / MySQL 8.4+（双库通用标准 SQL）
-- 执行前提：已完成宿主迁移 0041–0056（sand_system_plugin 已扩展 7 态约束与新列）并已确认可用恢复点。
-- 幂等语义：仅迁移历史 state = 'installed' 行，已处于新 7 态的行不受影响，可安全重入。
-- 说明：按双库迁移纪律，数据回填不混入 DDL 迁移文件，由独立可恢复维护步骤在切读写前执行。

UPDATE sand_system_plugin
   SET state = 'enabled',
       desired_state = 'enabled',
       state_version = state_version + 1,
       migration_namespace = COALESCE(migration_namespace, code),
       update_time = CURRENT_TIMESTAMP
 WHERE state = 'installed';
