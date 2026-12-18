-- sandadmin 1.x 宿主 · 迁移 0013
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- PostgreSQL 15+；事务内执行。登录点选验证码挑战只存服务端坐标，核验后的一次性登录票据同表原子消费。

CREATE TABLE sand_system_login_captcha (
    id           bigint          NOT NULL,
    captcha_key  char(64)        NOT NULL,
    centers_json jsonb           NOT NULL,
    verified     boolean         NOT NULL DEFAULT false,
    consume_time timestamptz(0)  NULL,
    expire_time  timestamptz(0)  NOT NULL,
    create_time  timestamptz(0)  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  timestamptz(0)  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time  timestamptz(0)  NULL,
    CONSTRAINT pk_sand_system_login_captcha PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_login_captcha_captcha_key UNIQUE (captcha_key),
    CONSTRAINT ck_sand_system_login_captcha_id CHECK (id > 0),
    CONSTRAINT ck_sand_system_login_captcha_captcha_key CHECK (captcha_key ~ '^[0-9a-f]{64}$'),
    CONSTRAINT ck_sand_system_login_captcha_expire_time CHECK (expire_time > create_time),
    CONSTRAINT ck_sand_system_login_captcha_delete_time CHECK (delete_time IS NULL)
);
COMMENT ON TABLE sand_system_login_captcha IS '登录点选验证码挑战；坐标与核验状态只在服务端保存';
COMMENT ON COLUMN sand_system_login_captcha.id IS '雪花主键，应用发号写入';
COMMENT ON COLUMN sand_system_login_captcha.captcha_key IS '验证码挑战键，64 位小写十六进制随机值；核验通过后兼任一次性登录票据';
COMMENT ON COLUMN sand_system_login_captcha.centers_json IS '按点选顺序排列的 6 个坐标整数数组，不下发';
COMMENT ON COLUMN sand_system_login_captcha.verified IS '唯一一次核验是否通过；核验无论成败都写入 consume_time';
COMMENT ON COLUMN sand_system_login_captcha.consume_time IS '核验消费时间；登录票据被删除后不可复用';
COMMENT ON COLUMN sand_system_login_captcha.expire_time IS '排他到期点';
