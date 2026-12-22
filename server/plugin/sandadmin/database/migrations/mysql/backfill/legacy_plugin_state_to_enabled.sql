-- sandadmin 1.x 宿主 · 旧两态插件状态回填（Expand-Contract 回填阶段）
-- 适用数据库：PostgreSQL 15+ / MySQL 8.4+（双库同文）
-- 执行时机：由统一迁移执行器在 host/0081 收紧七态 CHECK 前执行；不得脱离迁移入口手工运行。
-- 旧版只有 installed / uninstalled 两态，没有插件级停用动作，申请单约束也不接受 plugin_enable / plugin_disable，
-- 因此申请历史不作启停证据，只认旧版自己写下的运行痕迹。按序判定，命中即止：
--   1. 定时任务或扩展位仍带 suspend_time（卸载停用后没有恢复）→ disabled；
--   2. 整个插件的菜单入口 plugin:<code> 被隐藏，且它登记过定时任务并已全部关闭 → disabled；
--   3. 其余 installed → enabled：旧版安装即可执行。单独隐藏菜单或单独关任务不算停用，各自的开关原样保留。
-- uninstalled 行不在范围内，保持原值。
-- 幂等语义：两条语句都只改 state = 'installed' 的行；停用判定先于启用兜底，任一条之后中断，重跑结果相同。

UPDATE sand_system_plugin p
   SET state = 'disabled',
       desired_state = 'disabled',
       state_version = state_version + 1,
       migration_namespace = COALESCE(migration_namespace, code),
       update_time = CURRENT_TIMESTAMP
 WHERE state = 'installed'
   AND (EXISTS (SELECT 1 FROM sand_system_schedule s
                 WHERE s.plugin_code = p.code AND s.suspend_time IS NOT NULL)
        OR EXISTS (SELECT 1 FROM sand_system_plugin_extension e
                    WHERE e.plugin_code = p.code AND e.suspend_time IS NOT NULL)
        OR (EXISTS (SELECT 1 FROM sand_system_menu_override m
                     WHERE m.menu_key = CONCAT('plugin:', p.code) AND m.visible = FALSE)
            AND EXISTS (SELECT 1 FROM sand_system_schedule s WHERE s.plugin_code = p.code)
            AND NOT EXISTS (SELECT 1 FROM sand_system_schedule s
                             WHERE s.plugin_code = p.code AND s.enabled = TRUE)));

UPDATE sand_system_plugin
   SET state = 'enabled',
       desired_state = 'enabled',
       state_version = state_version + 1,
       migration_namespace = COALESCE(migration_namespace, code),
       update_time = CURRENT_TIMESTAMP
 WHERE state = 'installed';
