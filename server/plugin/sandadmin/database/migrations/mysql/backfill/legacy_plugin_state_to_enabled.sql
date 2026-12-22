-- sandadmin 1.x 宿主 · N01 旧版插件状态安全回填脚本（Expand-Contract 回填阶段）
-- 适用数据库：PostgreSQL 15+ / MySQL 8.4+（双库通用标准 SQL）
-- 执行时机：由统一迁移执行器在 host/0081 收紧七态 CHECK 前自动执行；不得脱离迁移入口手工改用。
-- 幂等语义：仅迁移历史 state = 'installed' 行，已处于新 7 态的行不受影响；中断后重跑同一迁移时本语句可安全重入。
-- 判定口径：旧两态模型没有独立停用列；有成功 plugin_disable 且其后没有成功 plugin_install/plugin_enable 的记录映为 disabled，
-- 其余历史 installed 行按旧模型“安装即可执行”的事实映为 enabled。已 uninstalled 的行不属于本回填范围。

UPDATE sand_system_plugin p
   SET state = CASE
           WHEN (
               SELECT lr.kind
                 FROM sand_system_lifecycle_request lr
                WHERE lr.target_code = p.code
                  AND lr.kind IN ('plugin_install', 'plugin_enable', 'plugin_disable')
                  AND lr.state = 'succeeded'
                ORDER BY COALESCE(lr.finish_time, lr.create_time) DESC, lr.id DESC
                LIMIT 1
           ) = 'plugin_disable' THEN 'disabled'
           ELSE 'enabled'
       END,
       desired_state = CASE
           WHEN (
               SELECT lr.kind
                 FROM sand_system_lifecycle_request lr
                WHERE lr.target_code = p.code
                  AND lr.kind IN ('plugin_install', 'plugin_enable', 'plugin_disable')
                  AND lr.state = 'succeeded'
                ORDER BY COALESCE(lr.finish_time, lr.create_time) DESC, lr.id DESC
                LIMIT 1
           ) = 'plugin_disable' THEN 'disabled'
           ELSE 'enabled'
       END,
       state_version = state_version + 1,
       migration_namespace = COALESCE(migration_namespace, code),
       update_time = CURRENT_TIMESTAMP
 WHERE state = 'installed';
