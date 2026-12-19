-- 律序 lvxu 插件 · 迁移 0001
-- 迁移版本（release_version）：0.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；案件主表；按组织隔离，状态用 state 表示流转。

CREATE TABLE sand_lvxu_case (
    id                bigint         NOT NULL,
    org_id            bigint         NOT NULL,
    docket_no           varchar(64)    NOT NULL,
    title         varchar(120)   NOT NULL,
    party_name        varchar(160)   NOT NULL,
    cause             varchar(160)   NOT NULL,
    stage             varchar(32)    NOT NULL,
    evidence_due_date date           NULL,
    hearing_date      date           NULL,
    appeal_due_date   date           NULL,
    owner_name        varchar(64)    NOT NULL,
    state             varchar(32)    NOT NULL DEFAULT 'active',
    note              varchar(2000)  NOT NULL DEFAULT '',
    version           integer        NOT NULL DEFAULT 1,
    created_by        bigint         NULL,
    updated_by        bigint         NULL,
    create_time       timestamptz(0) NOT NULL,
    update_time       timestamptz(0) NOT NULL,
    delete_time       timestamptz(0) NULL,
    CONSTRAINT pk_sand_lvxu_case PRIMARY KEY (id),
    CONSTRAINT uk_sand_lvxu_case_org_docket_no UNIQUE (org_id, docket_no),
    CONSTRAINT ck_sand_lvxu_case_stage CHECK (stage IN ('accepted', 'evidence', 'hearing', 'judgment', 'execution')),
    CONSTRAINT ck_sand_lvxu_case_state CHECK (state IN ('active', 'archived')),
    CONSTRAINT ck_sand_lvxu_case_version CHECK (version >= 1)
);
COMMENT ON TABLE sand_lvxu_case IS '律序案件主表；关键期限按日期保存';
