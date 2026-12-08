-- PostgreSQL 15+；精确撤销 0015_add_dept_version。
ALTER TABLE sand_system_dept DROP COLUMN version;
