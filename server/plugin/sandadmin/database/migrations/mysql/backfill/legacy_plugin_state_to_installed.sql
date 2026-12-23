-- sandadmin 1.x 宿主 · 七态插件状态逆向回填（回退到旧两态结构前）
-- 适用数据库：PostgreSQL 15+ / MySQL 8.4+（双库同文）
-- 执行时机：由统一迁移执行器在 host/0041 回退恢复两态 CHECK 前执行；不得脱离迁移入口手工运行。
-- 旧版没有插件级停用动作，enabled 就是旧版的 installed（升级回填的逆向）；uninstalled 保持原值。
-- 旧结构表示不了的状态由迁移执行器在任何回退步骤前拒绝。
-- 幂等语义：只改 state = 'enabled' 的行。

UPDATE sand_system_plugin
   SET state = 'installed',
       update_time = CURRENT_TIMESTAMP
 WHERE state = 'enabled';
