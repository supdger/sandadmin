-- sandadmin 1.x 宿主 · 迁移 0030 回退
-- 目标数据库：MySQL 8.4+；由迁移执行器按账本执行。MySQL DDL 多数隐式提交，失败按半成品库纪律处理。
-- 丢数据项：未完成分片会话与到账分片记录随 DROP 删除；已完成的正式文件不随本迁移删除，数据恢复靠升级前备份。

DROP TABLE sand_system_upload_chunk;
DROP TABLE sand_system_upload_task;
