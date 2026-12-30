CREATE TABLE sand_plc_main_marker (
    id varchar(64) PRIMARY KEY,
    payload varchar(255) NOT NULL,
    create_time timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP
);
