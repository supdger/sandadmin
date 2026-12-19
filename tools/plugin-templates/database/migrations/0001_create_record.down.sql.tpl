-- 初始建表的测试回退。若表内已有业务数据，删除不可逆，只能靠升级前备份恢复。
DROP TABLE IF EXISTS {{TABLE_NAME}};
