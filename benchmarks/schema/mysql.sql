-- SandAdmin 真实库压测专用表；只由 tools/perf 创建，不属于宿主迁移。
CREATE TABLE IF NOT EXISTS sand_bench_item (
    id          bigint       NOT NULL,
    org_id      bigint       NOT NULL,
    code        varchar(64)  NOT NULL,
    payload     varchar(512) NOT NULL,
    create_time datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_bench_item PRIMARY KEY (id),
    CONSTRAINT uk_sand_bench_item_code UNIQUE (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE INDEX ix_sand_bench_item_org_id ON sand_bench_item (org_id, id);

CREATE TABLE IF NOT EXISTS sand_bench_write (
    id          bigint       NOT NULL,
    org_id      bigint       NOT NULL,
    batch_key   varchar(64)  NOT NULL,
    payload     varchar(256) NOT NULL,
    create_time datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_bench_write PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE INDEX ix_sand_bench_write_create_time ON sand_bench_write (create_time);

CREATE TABLE IF NOT EXISTS sand_bench_event_outbox (
    id            bigint       NOT NULL,
    org_id        bigint       NOT NULL,
    shard_id      int          NOT NULL,
    event_type    varchar(64)  NOT NULL,
    payload       varchar(512) NOT NULL,
    state         varchar(16)  NOT NULL DEFAULT 'pending',
    consumer      varchar(64)  NOT NULL DEFAULT '',
    create_time   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    consumed_time datetime     NULL,
    CONSTRAINT pk_sand_bench_event_outbox PRIMARY KEY (id),
    CONSTRAINT ck_sand_bench_event_outbox_state CHECK (state IN ('pending', 'consumed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE INDEX ix_sand_bench_event_outbox_state_shard ON sand_bench_event_outbox (state, shard_id, id);
