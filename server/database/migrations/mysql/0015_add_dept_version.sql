-- MySQL 8.4+；事务内执行。给部门行增加单调业务版本，编辑/删除用它做乐观锁。
ALTER TABLE sand_system_dept
    ADD COLUMN version bigint NOT NULL DEFAULT 1 COMMENT '部门乐观锁版本；每次写主库递增，接口以十进制字符串返回';
