-- 初始建表的测试回退；仅用于测试库“升级→回退→再升级”，生产环境不执行。
-- 若表内已有业务数据，删除不可逆，只能靠升级前备份恢复。
DROP TABLE IF EXISTS sand_probe_dependent_record;
