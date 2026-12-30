CREATE TABLE sand_plc_main_entry (
    id varchar(64) PRIMARY KEY,
    payload varchar(255) NOT NULL,
    create_time timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
);
