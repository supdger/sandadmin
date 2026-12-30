-- sandadmin 1.x 宿主 · 旧两态插件状态回填（Expand-Contract 回填阶段）
-- 适用数据库：PostgreSQL 15+ / MySQL 8.4+（双库同文）
-- 执行时机：Expand 版本（1.2.0）全量发布且旧版制品完全排干后、下一独立发布版本执行 Contract 收紧七态 CHECK 前运行；不得在 1.2.0 升级迁移期间自动执行。
-- 旧版只有 installed / uninstalled 两态，没有插件级停用动作，申请单约束也不接受 plugin_enable / plugin_disable。
-- 因此不存在明确且无歧义的旧版插件停用记录：旧 installed 一律回填 enabled，旧 uninstalled 保持原值。
-- 隐藏菜单与定时任务开关在旧版是两项独立配置，各自的开关原样保留，不作整插件停用证据。
-- 幂等语义：只改 state = 'installed' 的行；重跑不再命中，中断后重跑结果相同。

UPDATE sand_system_plugin
   SET state = 'enabled',
       desired_state = 'enabled',
       state_version = state_version + 1,
       migration_namespace = COALESCE(migration_namespace, code),
       update_time = CURRENT_TIMESTAMP
 WHERE state = 'installed';
