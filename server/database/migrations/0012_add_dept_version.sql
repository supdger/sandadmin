-- sandadmin 1.x 宿主 · 迁移 0012
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- PostgreSQL 15+；事务内执行。给部门行增加单调业务版本，编辑/删除用它做乐观锁。
ALTER TABLE sand_system_dept
    ADD COLUMN version bigint NOT NULL DEFAULT 1;
COMMENT ON COLUMN sand_system_dept.version IS '部门乐观锁版本；每次写主库递增，接口以十进制字符串返回';
