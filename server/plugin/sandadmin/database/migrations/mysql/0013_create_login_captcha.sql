-- sandadmin 1.x 宿主 · 迁移 0013
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- MySQL 8.4+；事务内执行。登录点选验证码挑战只存服务端坐标，核验后的一次性登录票据同表原子消费。

CREATE TABLE sand_system_login_captcha (
    id           bigint       NOT NULL,
    captcha_key  char(64)     NOT NULL,
    centers_json json         NOT NULL,
    verified     boolean      NOT NULL DEFAULT false,
    consume_time datetime(0)  NULL,
    expire_time  datetime(0)  NOT NULL,
    create_time  datetime(0)  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  datetime(0)  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time  datetime(0)  NULL,
    CONSTRAINT pk_sand_system_login_captcha PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_login_captcha_captcha_key UNIQUE (captcha_key),
    CONSTRAINT ck_sand_system_login_captcha_id CHECK (id > 0),
    CONSTRAINT ck_sand_system_login_captcha_captcha_key CHECK (captcha_key REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT ck_sand_system_login_captcha_expire_time CHECK (expire_time > create_time),
    CONSTRAINT ck_sand_system_login_captcha_delete_time CHECK (delete_time IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='登录点选验证码挑战；坐标与核验状态只在服务端保存';
