-- sandadmin 1.x 宿主 · 迁移 0041
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- PostgreSQL 15+；事务内执行。给插件行增加持久单调状态版本。
ALTER TABLE sand_system_plugin
    ADD COLUMN state_version bigint NOT NULL DEFAULT 1;
COMMENT ON COLUMN sand_system_plugin.state_version IS '插件状态持久单调版本；每次状态事务提交前递增，运行资格判定用它拒绝旧身份';
