-- sandadmin 1.x 宿主 · 基线迁移 0001
-- 迁移版本（release_version）：1.0.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 1.x 全新安装的第 1 号基线迁移，不含删除结构语句；不写入种子数据
-- （sand_system_installation 单行由初始化流程创建）。时间列存 UTC，由应用层保证。
-- 表名 sand_system_ 前缀、资源名单数；约束命名 pk_/uk_/ix_/fk_/ck_ + 表名 + 列名。
-- 整数列按已批准 PostgreSQL 结构逐列同型：bigint 恒为 signed bigint；PG identity 列对应 bigint AUTO_INCREMENT。
-- 字符集 utf8mb4、排序规则 utf8mb4_bin：保留源库默认的大小写敏感比较与正则语义。
-- MySQL 无源库非日志化表等价能力，sand_system_metric_sample 按普通 InnoDB 表建立。
-- uuid 与 inet 按 char/varchar 存放；inet 用 INET6_ATON CHECK 校验可解析性，规范化细节由应用层保证。
-- JSON 两边都拒绝非法文档；数字展示等规范化细节不同，应用不得依赖 JSON 文本形态。
-- 源库的过滤唯一索引用 MySQL 8.4 功能键唯一索引等价表达：CASE 不匹配时返回 NULL，多 NULL 不冲突。
--
-- MySQL 8.4 不能完全表达、需应用层兜底的数据库语义：
-- 1. MySQL CHECK 不能引用 AUTO_INCREMENT 列，sand_system_dept 的 parent_id <> id 只能由应用层兜底。
-- 2. MySQL CHECK 不能引用 ON DELETE SET NULL 外键列，sand_system_audit_log 的 system 行 actor_id 为空只能由应用层兜底。

-- 一、身份与权限（sand_system_user / dept / post / role 及关联表、登录限流）

-- 后台管理账号。软删除（delete_time）：删除后手机号与登录账号立刻空出来、dept_id 置空，
-- 但「不重复」只和未删除的用户比（功能键唯一索引表达源库部分唯一）。
CREATE TABLE sand_system_user (
    id                      bigint   NOT NULL AUTO_INCREMENT,
    username                varchar(20)    NULL,              -- 登录账号；空则用手机号登录
    phone                   varchar(20)    NOT NULL,           -- 11 位手机号，同时可作登录账号
    nickname                varchar(20)    NOT NULL,           -- 姓名
    email                   varchar(128)   NULL,
    avatar_file_id          bigint         NULL,              -- 外键延后到文件末尾补加（与 sand_system_file 互相引用）
    dept_id                 bigint   NULL,               -- 外键延后到文件末尾补加（与 sand_system_dept 互相引用）；软删时由应用层置空
    post_id                 bigint   NULL,               -- 同上，引用 sand_system_post
    password_hash           varchar(255)   NOT NULL,           -- Argon2id 哈希；库里不存明文
    password_changed_time   datetime       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    password_policy_tier    varchar(16)    NOT NULL DEFAULT 'unknown', -- 口令规则档位：temp/normal/admin/unknown
    must_change_password    boolean        NOT NULL DEFAULT false,
    must_change_reason      varchar(24)    NULL,               -- temp/policy_upgrade/system_upgrade
    is_super                boolean        NOT NULL DEFAULT false,
    is_admin                boolean        NOT NULL DEFAULT false,
    authz_version           int            NOT NULL DEFAULT 1, -- 权限版本号，改权限时自增使缓存失效
    status                  smallint       NOT NULL DEFAULT 1, -- 1 启用 / 2 停用
    last_login_time         datetime       NULL,
    create_time             datetime       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time             datetime       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time             datetime       NULL,
    created_by              bigint   NULL,              -- 指向 sand_system_user.id，建表时内联外键
    updated_by              bigint   NULL,
    CONSTRAINT pk_sand_system_user PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_user_must_change_password CHECK (must_change_password IN (0, 1)),
    CONSTRAINT ck_sand_system_user_is_super CHECK (is_super IN (0, 1)),
    CONSTRAINT ck_sand_system_user_is_admin CHECK (is_admin IN (0, 1)),
    CONSTRAINT ck_sand_system_user_username_format
        CHECK (username IS NULL OR REGEXP_LIKE(username, '^[A-Za-z0-9_]{4,20}$')),
    -- 纯 11 位数字的登录账号必须等于本人手机号，堵住「甲的登录账号 = 乙的手机号」
    CONSTRAINT ck_sand_system_user_username_not_other_phone
        CHECK (username IS NULL OR NOT REGEXP_LIKE(username, '^[0-9]{11}$') OR username = phone),
    CONSTRAINT ck_sand_system_user_phone_format
        CHECK (REGEXP_LIKE(phone, '^1[0-9]{10}$')),
    CONSTRAINT ck_sand_system_user_email_format
        CHECK (email IS NULL OR REGEXP_LIKE(email, '^[^@[:space:]]+@[^@[:space:]]+[.][^@[:space:]]+$')),
    CONSTRAINT ck_sand_system_user_password_tier
        CHECK (password_policy_tier IN ('temp', 'normal', 'admin', 'unknown')),
    CONSTRAINT ck_sand_system_user_must_change_reason
        CHECK (must_change_reason IS NULL
               OR must_change_reason IN ('temp', 'policy_upgrade', 'system_upgrade')),
    CONSTRAINT ck_sand_system_user_must_change_link
        CHECK ((must_change_password AND must_change_reason IS NOT NULL)
               OR (NOT must_change_password AND must_change_reason IS NULL)),
    CONSTRAINT ck_sand_system_user_status CHECK (status IN (1, 2)),
    -- 未软删用户必有部门；软删用户允许 dept_id 为空（应用层置空，CHECK 兜底未删侧）
    CONSTRAINT ck_sand_system_user_dept_id
        CHECK (delete_time IS NOT NULL OR dept_id IS NOT NULL),
    CONSTRAINT fk_sand_system_user_created_by
        FOREIGN KEY (created_by) REFERENCES sand_system_user (id) ON DELETE SET NULL,
    CONSTRAINT fk_sand_system_user_updated_by
        FOREIGN KEY (updated_by) REFERENCES sand_system_user (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='后台管理账号；软删除，手机号与登录账号对未删除用户唯一';

-- 登录账号不区分大小写唯一；手机号唯一；均只约束未删除用户
CREATE UNIQUE INDEX uk_sand_system_user_username
    ON sand_system_user ((CASE WHEN delete_time IS NULL THEN LOWER(username) ELSE NULL END));
CREATE UNIQUE INDEX uk_sand_system_user_phone
    ON sand_system_user ((CASE WHEN delete_time IS NULL THEN phone ELSE NULL END));
-- 列表页默认「最新添加在前」及按部门、最近登录筛选/排序；源库过滤条件在 MySQL 展开为全表索引
CREATE INDEX ix_sand_system_user_create_time
    ON sand_system_user (create_time DESC, id DESC);
CREATE INDEX ix_sand_system_user_dept_id
    ON sand_system_user (dept_id);
-- 岗位页人数统计与删除岗位时的 SET NULL 反查
CREATE INDEX ix_sand_system_user_post_id
    ON sand_system_user (post_id);
CREATE INDEX ix_sand_system_user_last_login_time
    ON sand_system_user (last_login_time);

-- 部门（树形）。根节点 parent_id 为 NULL；同一上级下名称唯一（NULL 以 COALESCE 参与唯一键）。
-- CHECK 不能引用自增 id，自引用仍由应用层兜底。
CREATE TABLE sand_system_dept (
    id           bigint NOT NULL AUTO_INCREMENT,
    parent_id    bigint NULL,                          -- 根节点为 NULL；自引用外键
    name         varchar(30)  NOT NULL,
    leader_id    bigint NULL,                          -- 负责人，引用 sand_system_user
    phone        varchar(20)  NULL,                          -- 联系电话
    sort         int          NOT NULL DEFAULT 0,
    status       smallint     NOT NULL DEFAULT 1,            -- 1 启用 / 2 停用
    create_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by   bigint NULL,
    updated_by   bigint NULL,
    CONSTRAINT pk_sand_system_dept PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_dept_status CHECK (status IN (1, 2)),
    CONSTRAINT fk_sand_system_dept_parent
        FOREIGN KEY (parent_id) REFERENCES sand_system_dept (id) ON DELETE RESTRICT,
    CONSTRAINT fk_sand_system_dept_leader
        FOREIGN KEY (leader_id) REFERENCES sand_system_user (id) ON DELETE SET NULL,
    CONSTRAINT fk_sand_system_dept_created_by
        FOREIGN KEY (created_by) REFERENCES sand_system_user (id) ON DELETE SET NULL,
    CONSTRAINT fk_sand_system_dept_updated_by
        FOREIGN KEY (updated_by) REFERENCES sand_system_user (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='部门树；根节点 parent_id 为 NULL，同一上级下名称唯一；硬删除由外键保护';
CREATE INDEX ix_sand_system_dept_parent_sort
    ON sand_system_dept (parent_id, sort);
CREATE UNIQUE INDEX uk_sand_system_dept_parent_name
    ON sand_system_dept ((COALESCE(parent_id, 0)), name);

-- 岗位。一人一岗：挂在 sand_system_user.post_id 上，删除岗位自动置空（SET NULL）。
CREATE TABLE sand_system_post (
    id           bigint NOT NULL AUTO_INCREMENT,
    name         varchar(20)  NOT NULL,
    remark       varchar(100) NULL,
    sort         int          NOT NULL DEFAULT 0,
    status       smallint     NOT NULL DEFAULT 1,            -- 1 启用 / 2 停用
    create_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by   bigint NULL,
    updated_by   bigint NULL,
    CONSTRAINT pk_sand_system_post PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_post_name UNIQUE (name),
    CONSTRAINT ck_sand_system_post_status CHECK (status IN (1, 2)),
    CONSTRAINT fk_sand_system_post_created_by
        FOREIGN KEY (created_by) REFERENCES sand_system_user (id) ON DELETE SET NULL,
    CONSTRAINT fk_sand_system_post_updated_by
        FOREIGN KEY (updated_by) REFERENCES sand_system_user (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='岗位；名称唯一；删除岗位时用户的 post_id 自动置空';

-- 角色。code 由后端生成、界面不展示；data_scope 为字符串枚举。
CREATE TABLE sand_system_role (
    id             bigint NOT NULL AUTO_INCREMENT,
    name           varchar(20)  NOT NULL,
    code           varchar(64)  NOT NULL,                    -- 系统自动生成，界面不展示
    remark         varchar(100) NULL,
    data_scope     varchar(16)  NOT NULL DEFAULT 'dept_and_child',
    is_system      boolean      NOT NULL DEFAULT false,      -- 系统自带角色，应用层拒绝删除/停用
    is_super       boolean      NOT NULL DEFAULT false,      -- 全库唯一超级管理员角色；用户表 is_super 由是否持有本角色物化、同事务同步
    status         smallint     NOT NULL DEFAULT 1,          -- 1 启用 / 2 停用
    authz_version  int          NOT NULL DEFAULT 1,          -- 权限版本号
    create_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by     bigint NULL,
    updated_by     bigint NULL,
    CONSTRAINT pk_sand_system_role PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_role_name UNIQUE (name),
    CONSTRAINT uk_sand_system_role_code UNIQUE (code),
    CONSTRAINT ck_sand_system_role_is_system CHECK (is_system IN (0, 1)),
    CONSTRAINT ck_sand_system_role_is_super CHECK (is_super IN (0, 1)),
    CONSTRAINT ck_sand_system_role_data_scope
        CHECK (data_scope IN ('all', 'dept_and_child', 'dept', 'self', 'custom')),
    CONSTRAINT ck_sand_system_role_status CHECK (status IN (1, 2)),
    CONSTRAINT fk_sand_system_role_created_by
        FOREIGN KEY (created_by) REFERENCES sand_system_user (id) ON DELETE SET NULL,
    CONSTRAINT fk_sand_system_role_updated_by
        FOREIGN KEY (updated_by) REFERENCES sand_system_user (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='角色；名称与编码唯一；data_scope 控制能看哪些数据';
-- 全库只允许一个超级管理员角色
CREATE UNIQUE INDEX uk_sand_system_role_is_super
    ON sand_system_role ((CASE WHEN is_super = 1 THEN 1 ELSE NULL END));

-- 用户-角色关联。复合主键，同一对关系不会重复。
CREATE TABLE sand_system_user_role (
    user_id  bigint NOT NULL,
    role_id  bigint NOT NULL,
    CONSTRAINT pk_sand_system_user_role PRIMARY KEY (user_id, role_id),
    CONSTRAINT fk_sand_system_user_role_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE,
    CONSTRAINT fk_sand_system_user_role_role
        FOREIGN KEY (role_id) REFERENCES sand_system_role (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='用户与角色的多对多关联';
CREATE INDEX ix_sand_system_user_role_role_id
    ON sand_system_user_role (role_id);

-- 角色-部门关联（data_scope = custom 时的指定部门）。复合主键。
-- 部门删除时级联去掉，对应「数据范围里同步去掉它」的规格。
CREATE TABLE sand_system_role_dept (
    role_id  bigint NOT NULL,
    dept_id  bigint NOT NULL,
    CONSTRAINT pk_sand_system_role_dept PRIMARY KEY (role_id, dept_id),
    CONSTRAINT fk_sand_system_role_dept_role
        FOREIGN KEY (role_id) REFERENCES sand_system_role (id) ON DELETE CASCADE,
    CONSTRAINT fk_sand_system_role_dept_dept
        FOREIGN KEY (dept_id) REFERENCES sand_system_dept (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='角色「指定部门」数据范围的部门清单';
CREATE INDEX ix_sand_system_role_dept_dept_id
    ON sand_system_role_dept (dept_id);

-- 角色-权限关联。按权限标识字符串关联（不按菜单编号），插件卸载重装后勾选保留。
CREATE TABLE sand_system_role_permission (
    role_id          bigint NOT NULL,
    permission_code  varchar(96)  NOT NULL,                  -- 例：system:user:index
    CONSTRAINT pk_sand_system_role_permission PRIMARY KEY (role_id, permission_code),
    CONSTRAINT ck_sand_system_role_permission_code
        CHECK (REGEXP_LIKE(permission_code, '^[a-z0-9][a-z0-9_.:-]{1,95}$')),
    CONSTRAINT fk_sand_system_role_permission_role
        FOREIGN KEY (role_id) REFERENCES sand_system_role (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='角色持有的权限标识清单；插件卸载后行保留，读取时按清单过滤';
CREATE INDEX ix_sand_system_role_permission_code ON sand_system_role_permission (permission_code);

-- 登录限流与锁定计数。计数键是「输入内容的哈希」（账号不存在也能计数，且不泄露账号是否存在）。
CREATE TABLE sand_system_auth_throttle (
    subject_kind        varchar(8)  NOT NULL,                -- account / device / ip
    subject_hash        char(64)    NOT NULL,                -- SHA-256 十六进制
    failed_count        int         NOT NULL DEFAULT 0,
    first_failed_time   datetime    NOT NULL,
    last_failed_time    datetime    NOT NULL,
    locked_until_time   datetime    NULL,                    -- 锁定截止；过期自动解锁
    CONSTRAINT pk_sand_system_auth_throttle PRIMARY KEY (subject_kind, subject_hash),
    CONSTRAINT ck_sand_system_auth_throttle_subject_kind
        CHECK (subject_kind IN ('account', 'device', 'ip')),
    CONSTRAINT ck_sand_system_auth_throttle_subject_hash
        CHECK (REGEXP_LIKE(subject_hash, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_sand_system_auth_throttle_failed_count CHECK (failed_count >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='登录失败计数与锁定；清理任务删除过期行；配 Redis 时可改走 Redis，本表始终存在兜底';
CREATE INDEX ix_sand_system_auth_throttle_last_failed_time
    ON sand_system_auth_throttle (last_failed_time);

-- 登录点选验证码挑战；id 用 UUID 字符串，挑战编号对外不可猜
CREATE TABLE sand_system_captcha (
    id            char(36)  NOT NULL DEFAULT (UUID()) PRIMARY KEY,
    answer_hash   char(64)  NOT NULL,                       -- 点选答案的 SHA-256，不存明文坐标
    expire_time   datetime  NOT NULL,                       -- 挑战 5 分钟有效
    used_time     datetime  NULL,                           -- 校验通过即写，用过即作废防重放
    create_time   datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_sand_system_captcha_answer_hash
        CHECK (REGEXP_LIKE(answer_hash, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_sand_system_captcha_expire
        CHECK (expire_time > create_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='登录点选验证码挑战；只存答案哈希，用过即作废，过期由清理任务删除';
CREATE INDEX ix_sand_system_captcha_expire_time
    ON sand_system_captcha (expire_time);

-- 二、菜单与设置（默认定义在随包静态清单，库里只存覆盖与自建）

-- 菜单覆盖表：只存管理员对清单菜单的改动（改名、图标、换组、排序、显隐）。
-- 列为 NULL 表示这一项没改；「恢复默认」清空对应行；插件卸载默认保留，勾选
-- 「同时删除数据」卸载时由应用删除。
CREATE TABLE sand_system_menu_override (
    menu_key    varchar(128) NOT NULL PRIMARY KEY,           -- 清单里的菜单键（含插件前缀）
    title       varchar(6)   NULL,
    icon        varchar(64)  NULL,
    parent_key  varchar(128) NULL,                           -- 调整后的上级菜单键
    sort        int          NULL,
    visible     boolean      NULL,
    create_time datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_sand_system_menu_override_visible CHECK (visible IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='对随包菜单清单的覆盖（改名/图标/换组/排序/显隐）；列为 NULL 表示未改';

-- 自建菜单：分组（group）与外部链接（link）两种。menu_key 由应用生成，
-- 供子级 parent_key 引用；parent_key 指向合并后的菜单键空间（清单键或自建键），
-- 清单在静态文件里无法建外键，故不建。
CREATE TABLE sand_system_menu_custom (
    menu_key    varchar(128) NOT NULL PRIMARY KEY,
    kind        varchar(8)   NOT NULL,                       -- group / link
    title       varchar(6)   NOT NULL,
    icon        varchar(64)  NULL,
    parent_key  varchar(128) NULL,
    url         varchar(2048) NULL,                          -- 链接类自建菜单的导航地址（非任务执行目标）
    sort        int          NOT NULL DEFAULT 0,
    visible     boolean      NOT NULL DEFAULT true,
    create_time datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by  bigint NULL,
    updated_by  bigint NULL,
    CONSTRAINT ck_sand_system_menu_custom_visible CHECK (visible IN (0, 1)),
    CONSTRAINT ck_sand_system_menu_custom_kind CHECK (kind IN ('group', 'link')),
    CONSTRAINT ck_sand_system_menu_custom_url
        CHECK ((kind = 'link' AND url IS NOT NULL AND REGEXP_LIKE(url, '^https?://'))
               OR (kind = 'group' AND url IS NULL)),
    CONSTRAINT fk_sand_system_menu_custom_created_by
        FOREIGN KEY (created_by) REFERENCES sand_system_user (id) ON DELETE SET NULL,
    CONSTRAINT fk_sand_system_menu_custom_updated_by
        FOREIGN KEY (updated_by) REFERENCES sand_system_user (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='自建菜单（分组/外部链接）；url 仅是 link 类的网页导航地址';
CREATE INDEX ix_sand_system_menu_custom_parent_sort
    ON sand_system_menu_custom (parent_key, sort);

-- 系统设置。key 单列主键；value 用 JSON 存任意 JSON 值；不存密钥
-- （云存储/邮件密钥行在升级迁移里删除，插件密钥放插件自己的表）。
CREATE TABLE sand_system_setting (
    `key`       varchar(64) NOT NULL PRIMARY KEY,
    value       json        NOT NULL,
    group_code  varchar(32) NOT NULL,                        -- basic/login/users/watermark 等
    create_time datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='系统设置键值；value 为 JSON；禁止存明文密钥';
CREATE INDEX ix_sand_system_setting_group_code ON sand_system_setting (group_code);

-- 字典组（选项组）。code/name 唯一；系统自带组不能删由 is_system 标记 + 应用层保证。
CREATE TABLE sand_system_dict_type (
    id           bigint NOT NULL AUTO_INCREMENT,
    code         varchar(64)  NOT NULL,                      -- 系统自动生成，界面不展示
    name         varchar(20)  NOT NULL,
    remark       varchar(100) NULL,
    is_system    boolean      NOT NULL DEFAULT false,
    create_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by   bigint NULL,
    updated_by   bigint NULL,
    CONSTRAINT pk_sand_system_dict_type PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_dict_type_code UNIQUE (code),
    CONSTRAINT uk_sand_system_dict_type_name UNIQUE (name),
    CONSTRAINT ck_sand_system_dict_type_is_system CHECK (is_system IN (0, 1)),
    CONSTRAINT fk_sand_system_dict_type_created_by
        FOREIGN KEY (created_by) REFERENCES sand_system_user (id) ON DELETE SET NULL,
    CONSTRAINT fk_sand_system_dict_type_updated_by
        FOREIGN KEY (updated_by) REFERENCES sand_system_user (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='选项组（数据字典分组）；删除时选项级联删除';

-- 字典选项。组内名称与值各自唯一；一组只能有一个默认选中。
CREATE TABLE sand_system_dict_item (
    id           bigint NOT NULL AUTO_INCREMENT,
    type_id      bigint NOT NULL,
    label        varchar(20)  NOT NULL,
    value        varchar(64)  NOT NULL,                      -- 系统自动生成的存储值
    color        varchar(16)  NULL,                          -- 8 个预设色之一，空为默认
    is_default   boolean      NOT NULL DEFAULT false,
    is_system    boolean      NOT NULL DEFAULT false,        -- 系统自带选项不能删
    status       smallint     NOT NULL DEFAULT 1,            -- 1 启用 / 2 停用
    sort         int          NOT NULL DEFAULT 0,
    create_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by   bigint NULL,
    updated_by   bigint NULL,
    CONSTRAINT pk_sand_system_dict_item PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_dict_item_type_label UNIQUE (type_id, label),
    CONSTRAINT uk_sand_system_dict_item_type_value UNIQUE (type_id, value),
    CONSTRAINT ck_sand_system_dict_item_is_default CHECK (is_default IN (0, 1)),
    CONSTRAINT ck_sand_system_dict_item_is_system CHECK (is_system IN (0, 1)),
    CONSTRAINT ck_sand_system_dict_item_status CHECK (status IN (1, 2)),
    CONSTRAINT fk_sand_system_dict_item_type
        FOREIGN KEY (type_id) REFERENCES sand_system_dict_type (id) ON DELETE CASCADE,
    CONSTRAINT fk_sand_system_dict_item_created_by
        FOREIGN KEY (created_by) REFERENCES sand_system_user (id) ON DELETE SET NULL,
    CONSTRAINT fk_sand_system_dict_item_updated_by
        FOREIGN KEY (updated_by) REFERENCES sand_system_user (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='选项组里的选项；组内 label/value 唯一，一组一个默认';
-- 一组同时只能有一个默认选中
CREATE UNIQUE INDEX uk_sand_system_dict_item_default
    ON sand_system_dict_item ((CASE WHEN is_default = 1 THEN type_id ELSE NULL END));
CREATE INDEX ix_sand_system_dict_item_type_sort ON sand_system_dict_item (type_id, sort);

-- 三、文件、公告、通知

-- 插件登记表：记录已装插件的版本与声明的宿主兼容范围。
-- 卸载不勾「删除数据」时保留 state 为 uninstalled 的行，重装恢复调整；
-- 勾选删除数据的卸载删除本行（级联清掉插件扩展位覆盖等残留）。
CREATE TABLE sand_system_plugin (
    id              bigint NOT NULL AUTO_INCREMENT,
    code            varchar(64)  NOT NULL,                   -- 例：sand-iam
    name            varchar(64)  NOT NULL,
    version         varchar(32)  NOT NULL,                   -- Semver
    host_constraint varchar(64)  NOT NULL,                   -- 声明兼容的宿主范围，例：^1.2
    manifest_sha256 char(64)     NOT NULL,                   -- 安装包清单的 SHA-256
    state           varchar(16)  NOT NULL DEFAULT 'installed',
    install_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    uninstall_time  datetime     NULL,
    CONSTRAINT pk_sand_system_plugin PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_plugin_code UNIQUE (code),
    CONSTRAINT ck_sand_system_plugin_code
        CHECK (REGEXP_LIKE(code, '^[a-z0-9][a-z0-9_-]{0,63}$')),
    CONSTRAINT ck_sand_system_plugin_version
        CHECK (REGEXP_LIKE(version, '^(0|[1-9][0-9]*)[.](0|[1-9][0-9]*)[.](0|[1-9][0-9]*)(-[0-9A-Za-z.-]+)?$')),
    CONSTRAINT ck_sand_system_plugin_manifest_sha256
        CHECK (REGEXP_LIKE(manifest_sha256, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_sand_system_plugin_state CHECK (state IN ('installed', 'uninstalled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='已安装插件登记；version 为 Semver，host_constraint 为声明的宿主兼容范围';

-- 插件扩展位覆盖：只存管理员对插件扩展位的启停与排序覆盖，
-- 不存 payload/类名（扩展位定义随签名清单编译为静态文件）。
-- 没有行 = 用清单默认值；卸载不删数据时保留，重装恢复；勾选删除数据卸载时随插件行级联删除。
CREATE TABLE sand_system_plugin_extension (
    plugin_code   varchar(64)  NOT NULL,
    kind          varchar(32)  NOT NULL,                     -- 扩展位类别，见 CHECK
    extension_key varchar(128) NOT NULL,
    enabled       boolean      NOT NULL DEFAULT true,
    sort          smallint     NOT NULL DEFAULT 0,
    create_time   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_plugin_extension
        PRIMARY KEY (plugin_code, kind, extension_key),
    CONSTRAINT ck_sand_system_plugin_extension_enabled CHECK (enabled IN (0, 1)),
    -- 扩展位类别固定枚举（8 类）
    CONSTRAINT ck_sand_system_plugin_extension_kind CHECK (kind IN (
        'settings_category',
        'personal_settings_category',
        'search_source',
        'notification_source',
        'cron_task',
        'file_usage',
        'workbench_card',
        'option_group')),
    CONSTRAINT fk_sand_system_plugin_extension_plugin
        FOREIGN KEY (plugin_code) REFERENCES sand_system_plugin (code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='管理员对插件扩展位的启停与排序覆盖；无行即清单默认';
-- 按扩展位类别读取启用项与排序
CREATE INDEX ix_sand_system_plugin_extension_kind_enabled_sort
    ON sand_system_plugin_extension (kind, enabled, sort);

-- 文件元数据（软删除作墓碑：引用处显示「文件已删除」，磁盘文件另行清理）。
CREATE TABLE sand_system_file (
    id             bigint       NOT NULL AUTO_INCREMENT,
    original_name  varchar(255) NOT NULL,
    kind           varchar(16)  NOT NULL,                    -- image/document/sheet/archive/other
    media_type     varchar(128) NOT NULL,
    extension      varchar(16)  NOT NULL DEFAULT '',
    size_bytes     bigint       NOT NULL,
    sha256         char(64)     NOT NULL,
    storage_key    varchar(255) NOT NULL,                    -- 存储定位键；不对外暴露路径
    visibility     varchar(8)   NOT NULL DEFAULT 'private',  -- public/private
    purpose        varchar(16)  NOT NULL DEFAULT 'attachment', -- 用途分级 attachment=普通附件 / export=导出产物 / package=安装包 / plugin=插件文件；附件管理只列 attachment，导出产物只走任务下载，安装包与插件文件不对外下载
    usage_tracked  boolean      NOT NULL DEFAULT false,      -- 上传方是否登记用途；false 且无引用 = 「暂时看不出用在哪里」
    uploader_id    bigint NULL,                        -- 上传人；引用 sand_system_user
    create_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delete_time    datetime     NULL,
    CONSTRAINT pk_sand_system_file PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_file_storage_key UNIQUE (storage_key),
    CONSTRAINT ck_sand_system_file_usage_tracked CHECK (usage_tracked IN (0, 1)),
    CONSTRAINT ck_sand_system_file_kind
        CHECK (kind IN ('image', 'document', 'sheet', 'archive', 'other')),
    CONSTRAINT ck_sand_system_file_size CHECK (size_bytes >= 0),
    CONSTRAINT ck_sand_system_file_sha256 CHECK (REGEXP_LIKE(sha256, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_sand_system_file_visibility CHECK (visibility IN ('public', 'private')),
    CONSTRAINT ck_sand_system_file_purpose
        CHECK (purpose IN ('attachment', 'export', 'package', 'plugin')),
    CONSTRAINT fk_sand_system_file_uploader
        FOREIGN KEY (uploader_id) REFERENCES sand_system_user (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='文件元数据；软删除作墓碑；purpose 区分附件/导出产物/安装包/插件文件；1.0 只存本机';
CREATE INDEX ix_sand_system_file_create_time
    ON sand_system_file (create_time DESC, id DESC);
CREATE INDEX ix_sand_system_file_kind_create_time
    ON sand_system_file (kind, create_time DESC);

-- 文件用途登记（多态引用：subject_type/subject_id 指向使用方对象，无法建外键）。
CREATE TABLE sand_system_file_usage (
    file_id       bigint      NOT NULL,
    subject_type  varchar(64) NOT NULL,                      -- 使用方类型，例：announcement / user_avatar / 插件自定义
    subject_id    varchar(64) NOT NULL,                      -- 使用方对象编号（字符串形态，各使用方自定）
    label         varchar(128) NOT NULL,                     -- 给人看的用途说明，例：公告《标题》
    create_time   datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_file_usage
        PRIMARY KEY (file_id, subject_type, subject_id),
    CONSTRAINT fk_sand_system_file_usage_file
        FOREIGN KEY (file_id) REFERENCES sand_system_file (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='文件被谁用在哪里；随文件删除级联清理';
CREATE INDEX ix_sand_system_file_usage_subject
    ON sand_system_file_usage (subject_type, subject_id);

-- 登录日志。只增不改：无 update_time/delete_time；应用账号不授予 UPDATE，
-- DELETE 只给 180 天清理任务。保留 180 天。
CREATE TABLE sand_system_login_log (
    id              bigint       NOT NULL AUTO_INCREMENT,
    user_id         bigint NULL,                       -- 登录成功或账号存在时关联用户；账号不存在为 NULL
    username_input  varchar(64)  NOT NULL,                   -- 输入的账号原文（含不存在的账号）
    succeeded       boolean      NOT NULL,
    reason          varchar(24)  NULL,                       -- 失败原因枚举，见 CHECK；为空即成功
    ip              varchar(45)  NOT NULL,
    location        varchar(64)  NOT NULL,                   -- 到城市；内部网络/未知由应用写入
    device_label    varchar(64)  NOT NULL,                   -- 例：Mac 上的 Chrome（系统合成）
    user_agent      varchar(512) NOT NULL,
    login_time      datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_login_log PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_login_log_succeeded CHECK (succeeded IN (0, 1)),
    -- succeeded 与 reason 是否为空严格互斥：reason 为空即成功
    CONSTRAINT ck_sand_system_login_log_result
        CHECK (succeeded = (reason IS NULL)),
    CONSTRAINT ck_sand_system_login_log_reason
        CHECK (reason IS NULL OR reason IN
               ('bad_password', 'disabled', 'locked', 'captcha_failed',
                'user_not_found', 'rate_limited', 'otp_invalid', 'otp_expired')),
    CONSTRAINT ck_sand_system_login_log_ip
        CHECK (INET6_ATON(ip) IS NOT NULL),
    CONSTRAINT fk_sand_system_login_log_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='登录日志；只增不改；保留 180 天';
CREATE INDEX ix_sand_system_login_log_user_time
    ON sand_system_login_log (user_id, login_time DESC);
CREATE INDEX ix_sand_system_login_log_login_time
    ON sand_system_login_log (login_time DESC, id DESC);
CREATE INDEX ix_sand_system_login_log_failed_time
    ON sand_system_login_log (login_time DESC);

-- 操作日志（审计）。只增不改；「改前改后」在写入时已把口令/密钥类字段替换成标记。
-- 插件通过宿主公开接口写入，不直接插表。保留 180 天。
CREATE TABLE sand_system_audit_log (
    id            bigint       NOT NULL AUTO_INCREMENT,
    actor_type    varchar(8)   NOT NULL,                     -- user / system
    actor_id      bigint NULL,                         -- 操作人；系统自动行为为 NULL
    actor_name    varchar(20)  NOT NULL,                     -- 冗余姓名，用户删除后仍可读
    module        varchar(64)  NOT NULL,                     -- 所属功能，例：user / role / plugin
    action        varchar(96)  NOT NULL,                     -- 动作标识
    action_text   varchar(255) NOT NULL,                     -- 大白话描述，例：停用了用户张三
    target_type   varchar(64)  NOT NULL,                     -- 对象类型
    target_id     varchar(64)  NOT NULL,                     -- 对象编号（字符串形态）
    target_label  varchar(128) NOT NULL,                     -- 对象显示名
    succeeded     boolean      NOT NULL,
    changes       json         NULL,                         -- 改前/改后差异；敏感字段已在写入前替换为标记
    ip            varchar(45)  NULL,
    location      varchar(64)  NOT NULL DEFAULT '',
    device_label  varchar(64)  NOT NULL DEFAULT '',
    request_id    varchar(64)  NOT NULL,                     -- 请求关联编号
    create_time   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_audit_log PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_audit_log_succeeded CHECK (succeeded IN (0, 1)),
    CONSTRAINT ck_sand_system_audit_log_actor_type CHECK (actor_type IN ('user', 'system')),
    CONSTRAINT ck_sand_system_audit_log_ip
        CHECK (ip IS NULL OR INET6_ATON(ip) IS NOT NULL),
    CONSTRAINT fk_sand_system_audit_log_actor
        FOREIGN KEY (actor_id) REFERENCES sand_system_user (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='操作日志（审计）；只增不改；保留 180 天';
CREATE INDEX ix_sand_system_audit_log_actor_time
    ON sand_system_audit_log (actor_id, create_time DESC);
CREATE INDEX ix_sand_system_audit_log_create_time
    ON sand_system_audit_log (create_time DESC, id DESC);
CREATE INDEX ix_sand_system_audit_log_module_time
    ON sand_system_audit_log (module, create_time DESC);
CREATE INDEX ix_sand_system_audit_log_failed_time
    ON sand_system_audit_log (create_time DESC);

-- 公告。state 只有 draft/published/withdrawn；「已过期」不落库，由 expire_time 算出。
CREATE TABLE sand_system_announcement (
    id             bigint NOT NULL AUTO_INCREMENT,
    title          varchar(50)  NOT NULL,
    content        text         NOT NULL,                    -- 富文本正文
    scope          varchar(8)   NOT NULL,                    -- all / dept
    level          varchar(8)   NOT NULL DEFAULT 'normal',   -- normal / important
    pinned         boolean      NOT NULL DEFAULT false,
    state          varchar(12)  NOT NULL DEFAULT 'draft',    -- draft / published / withdrawn
    published_time datetime     NULL,
    expire_time    datetime     NULL,                        -- 空为长期有效
    create_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by     bigint NULL,
    updated_by     bigint NULL,
    CONSTRAINT pk_sand_system_announcement PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_announcement_pinned CHECK (pinned IN (0, 1)),
    CONSTRAINT ck_sand_system_announcement_scope CHECK (scope IN ('all', 'dept')),
    CONSTRAINT ck_sand_system_announcement_level CHECK (level IN ('normal', 'important')),
    CONSTRAINT ck_sand_system_announcement_state
        CHECK (state IN ('draft', 'published', 'withdrawn')),
    -- 草稿未发布（published_time 为空）；发布后及收回都保留发布时间
    CONSTRAINT ck_sand_system_announcement_published
        CHECK ((state = 'draft') = (published_time IS NULL)),
    CONSTRAINT fk_sand_system_announcement_created_by
        FOREIGN KEY (created_by) REFERENCES sand_system_user (id) ON DELETE SET NULL,
    CONSTRAINT fk_sand_system_announcement_updated_by
        FOREIGN KEY (updated_by) REFERENCES sand_system_user (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='公告；scope=dept 时范围见 sand_system_announcement_dept；收回只改 state';
-- 消息列表：置顶在前、按发布时间倒序；源库只取已发布，MySQL 展开为全表索引
CREATE INDEX ix_sand_system_announcement_published
    ON sand_system_announcement (pinned DESC, published_time DESC);
CREATE INDEX ix_sand_system_announcement_create_time
    ON sand_system_announcement (create_time DESC, id DESC);

-- 公告范围（指定部门）。两端都级联：公告删除或部门删除都清理。
CREATE TABLE sand_system_announcement_dept (
    announcement_id  bigint NOT NULL,
    dept_id          bigint NOT NULL,
    CONSTRAINT pk_sand_system_announcement_dept
        PRIMARY KEY (announcement_id, dept_id),
    CONSTRAINT fk_sand_system_announcement_dept_announcement
        FOREIGN KEY (announcement_id) REFERENCES sand_system_announcement (id) ON DELETE CASCADE,
    CONSTRAINT fk_sand_system_announcement_dept_dept
        FOREIGN KEY (dept_id) REFERENCES sand_system_dept (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='公告「指定部门」范围清单';
CREATE INDEX ix_sand_system_announcement_dept_dept_id
    ON sand_system_announcement_dept (dept_id);

-- 公告已读记录。收回公告只改 state、保留已读；删除公告时已读记录级联删除。
CREATE TABLE sand_system_announcement_read (
    announcement_id  bigint NOT NULL,
    user_id          bigint NOT NULL,
    read_time        datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_announcement_read
        PRIMARY KEY (announcement_id, user_id),
    CONSTRAINT fk_sand_system_announcement_read_announcement
        FOREIGN KEY (announcement_id) REFERENCES sand_system_announcement (id) ON DELETE CASCADE,
    CONSTRAINT fk_sand_system_announcement_read_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='公告已读记录；收回保留、删除公告级联删除';
CREATE INDEX ix_sand_system_announcement_read_user_id
    ON sand_system_announcement_read (user_id);

-- 个人消息（通知）。每人只看自己的；90 天后由清理任务删除。
CREATE TABLE sand_system_notification (
    id            bigint       NOT NULL AUTO_INCREMENT,
    user_id       bigint NOT NULL,
    source_code   varchar(64)  NOT NULL,                     -- 来源标识，例：host.announcement / 插件来源码
    text          varchar(255) NOT NULL,                     -- 大白话一句
    link          varchar(255) NULL,                         -- 点击后跳转的站内地址
    ref_type      varchar(64)  NULL,                         -- 来源对象类型，宿主/插件联动已读、去重、判断原内容用
    ref_id        varchar(64)  NULL,                         -- 来源对象编号
    create_time   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_time     datetime     NULL,
    CONSTRAINT pk_sand_system_notification PRIMARY KEY (id),
    CONSTRAINT fk_sand_system_notification_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='个人消息；保留 90 天；未读数查询用普通索引支撑';
CREATE INDEX ix_sand_system_notification_user_time
    ON sand_system_notification (user_id, create_time DESC, id DESC);
CREATE INDEX ix_sand_system_notification_unread
    ON sand_system_notification (user_id);
CREATE INDEX ix_sand_system_notification_create_time
    ON sand_system_notification (create_time);
-- 宿主/插件按来源对象联动已读、去重、判断原内容
CREATE INDEX ix_sand_system_notification_ref
    ON sand_system_notification (ref_type, ref_id);

-- 四、任务（通用任务运行记录、定时任务状态与执行记录）
-- 库里不存可执行目标：只存状态、时间、payload（payload 不得含口令密钥，
-- 由应用层在写入前保证剔除）。

-- 通用任务运行记录（后台任务/申请执行进度共用的运行态表）。
CREATE TABLE sand_system_task_run (
    id                bigint       NOT NULL AUTO_INCREMENT,
    public_id         char(36)     NOT NULL DEFAULT (UUID()),
    type              varchar(64)  NOT NULL,                 -- 任务类型标识，来自清单
    payload           json         NOT NULL DEFAULT (JSON_OBJECT()), -- 入参；不得含口令、密钥（应用层保证）
    state             varchar(16)  NOT NULL DEFAULT 'queued',
    stage             varchar(32)  NULL,                     -- 当前阶段的人话描述
    progress          smallint     NOT NULL DEFAULT 0,
    result            json         NULL,                     -- 结果摘要；不得含敏感数据
    error_code        varchar(64)  NULL,
    error_message     varchar(500) NULL,
    created_by        bigint NOT NULL,                 -- 发起人
    idempotency_key   varchar(128) NULL,                     -- 幂等键；同类型同键全库只允许一条
    locked_by         varchar(128) NULL,                     -- 执行者标识（认领者）
    lease_expire_time datetime     NULL,                     -- 租约到期；崩溃后可被重新认领
    attempt           smallint     NOT NULL DEFAULT 0,
    start_time        datetime     NULL,
    finish_time       datetime     NULL,
    create_time       datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time       datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_task_run PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_task_run_public_id UNIQUE (public_id),
    CONSTRAINT ck_sand_system_task_run_state
        CHECK (state IN ('queued', 'running', 'succeeded', 'failed', 'cancelled')),
    CONSTRAINT ck_sand_system_task_run_progress CHECK (progress BETWEEN 0 AND 100),
    CONSTRAINT ck_sand_system_task_run_attempt CHECK (attempt >= 0),
    CONSTRAINT fk_sand_system_task_run_created_by
        FOREIGN KEY (created_by) REFERENCES sand_system_user (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='后台任务运行记录；库里只存状态与载荷，不存可执行目标';
CREATE INDEX ix_sand_system_task_run_creator_time
    ON sand_system_task_run (created_by, create_time DESC);
-- 待处理队列（认领扫描）；源库过滤条件在 MySQL 展开为全表索引
CREATE INDEX ix_sand_system_task_run_queued
    ON sand_system_task_run (create_time, id);
CREATE INDEX ix_sand_system_task_run_lease
    ON sand_system_task_run (lease_expire_time);
-- 同一类型 + 幂等键全库只允许一条；MySQL 多 NULL 不冲突，与源库非空过滤语义等价
CREATE UNIQUE INDEX uk_sand_system_task_run_idempotency
    ON sand_system_task_run (type, idempotency_key);

-- 写接口幂等记录：同键同请求在有效期内重放首次结果；过期由清理任务删除。
-- user_id 为 NULL 表示匿名写操作（如登录）。
CREATE TABLE sand_system_idempotency_key (
    id            bigint       NOT NULL AUTO_INCREMENT,
    user_id       bigint NULL,                         -- 匿名写操作（如登录）为 NULL
    `key`         varchar(128) NOT NULL,                     -- Idempotency-Key 原文
    request_hash  char(64)     NOT NULL,                     -- 方法+路径+请求体 SHA-256
    response      json         NULL,                         -- 首次响应快照；处理中为 NULL
    create_time   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expire_time   datetime     NOT NULL,                     -- create_time + 24 小时
    CONSTRAINT pk_sand_system_idempotency_key PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_idempotency_key_request_hash
        CHECK (REGEXP_LIKE(request_hash, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_sand_system_idempotency_key_expire
        CHECK (expire_time > create_time),
    CONSTRAINT fk_sand_system_idempotency_key_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='写接口幂等记录；同键同请求 24 小时内重放首次结果，过期由清理任务删除';
-- user_id 为空的匿名写操作按 0 参与唯一键，等价源库 NULLS NOT DISTINCT
CREATE UNIQUE INDEX uk_sand_system_idempotency_key_user_key
    ON sand_system_idempotency_key ((COALESCE(user_id, 0)), `key`);
CREATE INDEX ix_sand_system_idempotency_key_expire_time
    ON sand_system_idempotency_key (expire_time);

-- 定时任务状态。任务定义（处理类、默认时间）来自签名静态清单，
-- 本表只存管理员可改的状态与上次/下次执行；plugin_code 为 NULL 表示宿主自带任务。
CREATE TABLE sand_system_schedule (
    code               varchar(128) NOT NULL PRIMARY KEY,    -- 插件标识 + 任务键，例：sand-iam.xxx / host.xxx
    plugin_code        varchar(64)  NULL,                    -- 宿主自带任务为 NULL
    enabled            boolean      NOT NULL DEFAULT true,
    schedule           json         NULL,                    -- 管理员改过的时间结构；NULL 用清单默认
    last_run_time      datetime     NULL,
    last_run_succeeded boolean      NULL,                    -- NULL 表示还没有成功记录可判
    next_run_time      datetime     NULL,
    create_time        datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time        datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_sand_system_schedule_enabled CHECK (enabled IN (0, 1)),
    CONSTRAINT ck_sand_system_schedule_last_run_succeeded CHECK (last_run_succeeded IN (0, 1)),
    CONSTRAINT ck_sand_system_schedule_plugin_code
        CHECK (plugin_code IS NULL OR REGEXP_LIKE(plugin_code, '^[a-z0-9][a-z0-9_-]{0,63}$')),
    CONSTRAINT fk_sand_system_schedule_plugin
        FOREIGN KEY (plugin_code) REFERENCES sand_system_plugin (code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='定时任务状态；schedule 为 JSON 时间结构（freq/interval/time/weekday/monthday），NULL 用清单默认';
CREATE INDEX ix_sand_system_schedule_plugin_code
    ON sand_system_schedule (plugin_code);

-- 定时任务执行记录。只增不改；保留 180 天。
-- 失败分两类：业务原因给人话 error_message；系统内部给 error_code + request_id
-- 供「复制问题信息」排查（error_code='interrupted' 表示进程中断被标记）。
CREATE TABLE sand_system_schedule_run (
    id             bigint       NOT NULL AUTO_INCREMENT,
    schedule_code  varchar(128) NOT NULL,
    `trigger`      varchar(8)   NOT NULL,                    -- schedule / manual
    start_time     datetime     NOT NULL,
    finish_time    datetime     NULL,
    succeeded      boolean      NULL,                        -- NULL 表示仍在执行/结果未知
    error_message  varchar(500) NULL,                        -- 失败原因（大白话）
    error_code     varchar(64)  NULL,                        -- 失败类别/排查码，interrupted=进程中断被标记
    request_id     varchar(64)  NULL,                        -- 排查用请求追踪编号
    CONSTRAINT pk_sand_system_schedule_run PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_schedule_run_succeeded CHECK (succeeded IN (0, 1)),
    CONSTRAINT ck_sand_system_schedule_run_trigger CHECK (`trigger` IN ('schedule', 'manual')),
    -- 未结束则无结果；结束必有结果
    CONSTRAINT ck_sand_system_schedule_run_finish_state
        CHECK ((finish_time IS NULL) = (succeeded IS NULL)),
    CONSTRAINT ck_sand_system_schedule_run_finish_start
        CHECK (finish_time IS NULL OR finish_time >= start_time),
    CONSTRAINT fk_sand_system_schedule_run_schedule
        FOREIGN KEY (schedule_code) REFERENCES sand_system_schedule (code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='定时任务执行记录；只增不改；保留 180 天；失败原因分人话 error_message 与排查码 error_code+request_id';
CREATE INDEX ix_sand_system_schedule_run_schedule_time
    ON sand_system_schedule_run (schedule_code, start_time DESC);
CREATE INDEX ix_sand_system_schedule_run_start_time
    ON sand_system_schedule_run (start_time);

-- 五、个人与工作台

-- 界面偏好（跟账号走）。各枚举值域见 CHECK；extra 放文件页视图、提示条关闭到期等零散项。
CREATE TABLE sand_system_user_preference (
    user_id        bigint NOT NULL,
    theme          varchar(8)   NOT NULL DEFAULT 'system',   -- light / dark / system（跟随电脑）
    density        varchar(8)   NOT NULL DEFAULT 'standard', -- standard / compact
    tabs_enabled   boolean      NOT NULL DEFAULT false,      -- 多标签，默认关
    sider_open     boolean      NOT NULL DEFAULT true,       -- 默认展开菜单
    locale         varchar(16)  NOT NULL DEFAULT 'zh-CN',
    extra          json         NOT NULL DEFAULT (JSON_OBJECT()),
    create_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_user_preference PRIMARY KEY (user_id),
    CONSTRAINT ck_sand_system_user_preference_tabs_enabled CHECK (tabs_enabled IN (0, 1)),
    CONSTRAINT ck_sand_system_user_preference_sider_open CHECK (sider_open IN (0, 1)),
    CONSTRAINT ck_sand_system_user_preference_theme CHECK (theme IN ('light', 'dark', 'system')),
    CONSTRAINT ck_sand_system_user_preference_density CHECK (density IN ('standard', 'compact')),
    CONSTRAINT fk_sand_system_user_preference_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='个人界面偏好；一人一行';

-- 工作台快捷入口。存在任一行即「手动模式」；最多 8 个由应用校验。
-- menu_key 指向合并后的菜单键空间（清单键或自建键），无法建外键。
CREATE TABLE sand_system_user_shortcut (
    user_id   bigint NOT NULL,
    menu_key  varchar(128) NOT NULL,
    sort      smallint     NOT NULL DEFAULT 0,
    CONSTRAINT pk_sand_system_user_shortcut PRIMARY KEY (user_id, menu_key),
    CONSTRAINT fk_sand_system_user_shortcut_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='工作台快捷入口（手动模式）；无行时按使用频率自动生成';

-- 页面访问日统计（自动快捷入口的数据源）。按系统设置的时区算「哪一天」；保留 35 天。
CREATE TABLE sand_system_page_visit_daily (
    user_id      bigint NOT NULL,
    menu_key     varchar(128) NOT NULL,
    visit_date   date         NOT NULL,
    visit_count  int          NOT NULL DEFAULT 0,
    CONSTRAINT pk_sand_system_page_visit_daily
        PRIMARY KEY (user_id, menu_key, visit_date),
    CONSTRAINT ck_sand_system_page_visit_daily_count CHECK (visit_count >= 0),
    CONSTRAINT fk_sand_system_page_visit_daily_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='每人每天访问各页面次数；保留 35 天';
CREATE INDEX ix_sand_system_page_visit_daily_date
    ON sand_system_page_visit_daily (visit_date);

-- 六、运行状态采样（近 1 小时折线数据源；保留约 24 小时）
-- 源库允许崩溃后丢弃采样表内容；MySQL 无同等表类型，按普通 InnoDB 表建立。

CREATE TABLE sand_system_metric_sample (
    sample_time      datetime     NOT NULL PRIMARY KEY,
    cpu_percent      decimal(5,2) NULL,                      -- 本系统占用；读不到为 NULL
    mem_used_bytes   bigint       NULL,
    mem_total_bytes  bigint       NULL,
    disk_free_bytes  bigint       NULL,                      -- 整台服务器磁盘剩余
    disk_total_bytes bigint       NULL,
    db_ok            boolean      NOT NULL,                  -- 数据库连接是否正常
    CONSTRAINT ck_sand_system_metric_sample_db_ok CHECK (db_ok IN (0, 1)),
    CONSTRAINT ck_sand_system_metric_sample_cpu
        CHECK (cpu_percent IS NULL OR cpu_percent >= 0),
    CONSTRAINT ck_sand_system_metric_sample_mem_used
        CHECK (mem_used_bytes IS NULL OR mem_used_bytes >= 0),
    CONSTRAINT ck_sand_system_metric_sample_mem_total
        CHECK (mem_total_bytes IS NULL OR mem_total_bytes >= 0),
    CONSTRAINT ck_sand_system_metric_sample_disk_free
        CHECK (disk_free_bytes IS NULL OR disk_free_bytes >= 0),
    CONSTRAINT ck_sand_system_metric_sample_disk_total
        CHECK (disk_total_bytes IS NULL OR disk_total_bytes >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='运行状态采样；MySQL 无源库可丢弃表类型，按普通 InnoDB 表建；保留约 24 小时';

-- 七、登录会话与首次设置

-- 登录会话。库里只存令牌的 SHA-256（char(64)），不存令牌本身；
-- 绝对过期时间落 expire_time，空闲超时（设置要求立即生效）在请求时按设置计算；
-- 吊销用 revoked_time，不删行。last_active_time 由应用节流更新（约每分钟一次）。
CREATE TABLE sand_system_session (
    id               bigint       NOT NULL AUTO_INCREMENT,
    user_id          bigint NOT NULL,
    token_hash       char(64)     NOT NULL,                  -- SHA-256(32 字节随机令牌) 的十六进制
    auth_method      varchar(16)  NOT NULL,                  -- password / bootstrap / dev
    ip               varchar(45)  NOT NULL,
    location         varchar(64)  NOT NULL DEFAULT '',       -- 只到城市
    user_agent       varchar(512) NOT NULL DEFAULT '',
    device_label     varchar(64)  NOT NULL DEFAULT '',       -- 例：Mac 上的 Chrome
    create_time      datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_active_time datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expire_time      datetime     NOT NULL,                  -- 绝对过期（登录保持天数）
    revoked_time     datetime     NULL,
    revoked_reason   varchar(24)  NULL,
    CONSTRAINT pk_sand_system_session PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_session_token_hash UNIQUE (token_hash),
    CONSTRAINT ck_sand_system_session_token_hash
        CHECK (REGEXP_LIKE(token_hash, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_sand_system_session_auth_method
        CHECK (auth_method IN ('password', 'bootstrap', 'dev')),
    CONSTRAINT ck_sand_system_session_expire CHECK (expire_time > create_time),
    CONSTRAINT ck_sand_system_session_ip
        CHECK (INET6_ATON(ip) IS NOT NULL),
    CONSTRAINT ck_sand_system_session_revoked
        CHECK ((revoked_time IS NULL AND revoked_reason IS NULL)
               OR (revoked_time IS NOT NULL AND revoked_reason IN
                   ('logout', 'kicked', 'password_changed',
                    'password_reset', 'user_disabled', 'user_deleted'))),
    CONSTRAINT fk_sand_system_session_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='登录会话；只存令牌 SHA-256；吊销用 revoked_time 不删行';
CREATE INDEX ix_sand_system_session_user_active
    ON sand_system_session (user_id, last_active_time DESC);
CREATE INDEX ix_sand_system_session_expire_time ON sand_system_session (expire_time);

-- 一次性口令（首次设置向导第 1 步用）。明文只在终端显示一次；
-- 24 小时有效；连错 5 次、重新生成、或向导第 1 步新密码保存成功（used_time）即失效。
CREATE TABLE sand_system_bootstrap_credential (
    id           bigint NOT NULL AUTO_INCREMENT,
    user_id      bigint NOT NULL,
    secret_hash  varchar(255) NOT NULL,                      -- Argon2id；明文不落库
    expire_time  datetime     NOT NULL,                      -- 生成后 24 小时
    failed_count smallint     NOT NULL DEFAULT 0,
    used_time    datetime     NULL,                          -- 向导第 1 步新密码保存成功才写
    revoked_time datetime     NULL,                          -- 连错 5 次 / 重新生成
    create_time  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_bootstrap_credential PRIMARY KEY (id),
    CONSTRAINT ck_sand_system_bootstrap_credential_failed CHECK (failed_count BETWEEN 0 AND 5),
    CONSTRAINT ck_sand_system_bootstrap_credential_expire CHECK (expire_time > create_time),
    CONSTRAINT fk_sand_system_bootstrap_credential_user
        FOREIGN KEY (user_id) REFERENCES sand_system_user (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='首次设置的一次性口令；每用户同时最多一条未用未作废';
-- 每用户同时最多一条未用未作废
CREATE UNIQUE INDEX uk_sand_system_bootstrap_credential_active
    ON sand_system_bootstrap_credential ((CASE WHEN used_time IS NULL AND revoked_time IS NULL THEN user_id ELSE NULL END));

-- 安装与首次设置状态（单行，CHECK id=1）。生产包启动时读它判断是否已初始化；
-- setup_state：pending_password（第 1 步未完成）→ pending_basics（第 2 步未完成）→ completed。
CREATE TABLE sand_system_installation (
    id                  smallint    NOT NULL DEFAULT 1 PRIMARY KEY,
    host_version        varchar(32) NOT NULL,
    install_time        datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    setup_state         varchar(24) NOT NULL DEFAULT 'pending_password',
    setup_complete_time datetime    NULL,
    update_time         datetime    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_sand_system_installation_single CHECK (id = 1),
    CONSTRAINT ck_sand_system_installation_setup_state
        CHECK (setup_state IN ('pending_password', 'pending_basics', 'completed')),
    CONSTRAINT ck_sand_system_installation_complete
        CHECK ((setup_state = 'completed') = (setup_complete_time IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='安装与首次设置状态；单行（id=1），由初始化流程创建';

-- 升级与插件申请：网页进程只插入和查询，
-- 独立执行进程用行锁认领；全系统同时只允许一个未完成申请。
CREATE TABLE sand_system_lifecycle_request (
    id                      bigint NOT NULL AUTO_INCREMENT,
    public_id               char(36)     NOT NULL DEFAULT (UUID()),
    kind                    varchar(24)  NOT NULL,           -- plugin_install/plugin_upgrade/plugin_uninstall/plugin_upgrade_batch/system_upgrade
    target_code             varchar(64)  NOT NULL,           -- 插件标识；系统升级写 host；批量升级写 *
    from_version            varchar(32)  NULL,               -- Semver
    to_version              varchar(32)  NULL,               -- Semver
    source                  varchar(16)  NOT NULL,           -- official / upload
    package_file_id         bigint       NULL,               -- 上传的安装包文件
    package_sha256          char(64)     NULL,
    signature_key_id        varchar(64)  NULL,               -- 验签通过的 Ed25519 公钥标识
    signature_verified_time datetime     NULL,
    purge_data              boolean      NOT NULL DEFAULT false, -- 卸载时是否同时删除插件数据
    items                   json         NULL,               -- 批量申请的逐项进度 [{code,from_version,to_version,state}]，仅 plugin_upgrade_batch 使用，必须为非空数组
    state                   varchar(16)  NOT NULL DEFAULT 'queued',
    stage                   varchar(32)  NULL,               -- 执行阶段的人话描述
    progress                smallint     NOT NULL DEFAULT 0,
    rolled_back             boolean      NOT NULL DEFAULT false, -- 失败且已自动恢复
    error_code              varchar(64)  NULL,
    error_message           varchar(500) NULL,
    requested_by            bigint NOT NULL,           -- 申请人（仅超管可申请）
    request_id              varchar(64)  NOT NULL,           -- 客户端幂等键
    executor_id             varchar(128) NULL,               -- 认领执行的进程标识
    heartbeat_time          datetime     NULL,
    create_time             datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    start_time              datetime     NULL,
    finish_time             datetime     NULL,
    CONSTRAINT pk_sand_system_lifecycle_request PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_lifecycle_request_public_id UNIQUE (public_id),
    CONSTRAINT uk_sand_system_lifecycle_request_request_id UNIQUE (request_id),
    CONSTRAINT ck_sand_system_lifecycle_request_purge_data CHECK (purge_data IN (0, 1)),
    CONSTRAINT ck_sand_system_lifecycle_request_rolled_back CHECK (rolled_back IN (0, 1)),
    CONSTRAINT ck_sand_system_lifecycle_request_target_code
        CHECK (target_code = '*' OR REGEXP_LIKE(target_code, '^[a-z0-9][a-z0-9_-]{0,63}$')),  -- 插件标识、host 或批量占位 *
    CONSTRAINT ck_sand_system_lifecycle_request_kind
        CHECK (kind IN ('plugin_install', 'plugin_upgrade', 'plugin_uninstall',
                        'plugin_upgrade_batch', 'system_upgrade')),
    -- 批量升级申请：kind=plugin_upgrade_batch 当且仅当 target_code='*' 且 items 为非空数组
    CONSTRAINT ck_sand_system_lifecycle_request_batch
        CHECK (((kind = 'plugin_upgrade_batch') = (target_code = '*'))
               AND ((kind = 'plugin_upgrade_batch') = (items IS NOT NULL))),
    CONSTRAINT ck_sand_system_lifecycle_request_items
        CHECK (items IS NULL
               OR (JSON_TYPE(items) = 'ARRAY' AND JSON_LENGTH(items) > 0)),
    CONSTRAINT ck_sand_system_lifecycle_request_source CHECK (source IN ('official', 'upload')),
    CONSTRAINT ck_sand_system_lifecycle_request_state
        CHECK (state IN ('queued', 'running', 'succeeded', 'failed', 'cancelled')),
    CONSTRAINT ck_sand_system_lifecycle_request_progress CHECK (progress BETWEEN 0 AND 100),
    CONSTRAINT ck_sand_system_lifecycle_request_semver
        CHECK ((from_version IS NULL OR REGEXP_LIKE(from_version,
                '^(0|[1-9][0-9]*)[.](0|[1-9][0-9]*)[.](0|[1-9][0-9]*)(-[0-9A-Za-z.-]+)?$'))
               AND (to_version IS NULL OR REGEXP_LIKE(to_version,
                '^(0|[1-9][0-9]*)[.](0|[1-9][0-9]*)[.](0|[1-9][0-9]*)(-[0-9A-Za-z.-]+)?$'))),
    CONSTRAINT ck_sand_system_lifecycle_request_package_sha256
        CHECK (package_sha256 IS NULL OR REGEXP_LIKE(package_sha256, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_sand_system_lifecycle_request_upload
        CHECK (source <> 'upload' OR package_file_id IS NOT NULL),
    CONSTRAINT fk_sand_system_lifecycle_request_package_file
        FOREIGN KEY (package_file_id) REFERENCES sand_system_file (id) ON DELETE RESTRICT,
    CONSTRAINT fk_sand_system_lifecycle_request_requested_by
        FOREIGN KEY (requested_by) REFERENCES sand_system_user (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='升级与插件申请；网页只提交，独立进程执行；同时只允许一个未完成';
-- 全系统同时只允许一个 queued/running 的申请（单飞）
CREATE UNIQUE INDEX uk_sand_system_lifecycle_request_single_flight
    ON sand_system_lifecycle_request ((CASE WHEN state IN ('queued', 'running') THEN 1 ELSE NULL END));
-- 执行进程认领待处理申请；源库过滤条件在 MySQL 展开为全表索引
CREATE INDEX ix_sand_system_lifecycle_request_pending
    ON sand_system_lifecycle_request (create_time, id);
CREATE INDEX ix_sand_system_lifecycle_request_create_time
    ON sand_system_lifecycle_request (create_time DESC);

-- 迁移账本（全仓唯一）。每份迁移文件头声明所属版本与 compatible/breaking，
-- CI 据此卡 Semver；迁移只能由命令行执行，HTTP 与任务进程运行期不建表。
CREATE TABLE sand_system_schema_migration (
    version         varchar(128) NOT NULL PRIMARY KEY,       -- 迁移编号/文件名
    checksum        char(64)     NOT NULL,                   -- 迁移文件 SHA-256
    release_version varchar(32)  NOT NULL,                   -- 随哪个宿主版本发布
    applied_time    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    execution_ms    int          NOT NULL DEFAULT 0,
    CONSTRAINT ck_sand_system_schema_migration_checksum
        CHECK (REGEXP_LIKE(checksum, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_sand_system_schema_migration_execution_ms CHECK (execution_ms >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
  COMMENT='迁移账本；全仓唯一；记录版本归属与校验和';

-- 八、循环外键补加（全部 CREATE TABLE 完成之后执行）
-- sand_system_user 与 sand_system_dept / sand_system_post / sand_system_file
-- 存在互相引用：
--   user.dept_id → dept.id        dept.leader_id → user.id
--   user.post_id → post.id        （post.created_by → user.id 已内联）
--   user.avatar_file_id → file.id file.uploader_id → user.id
-- 处理方式：user 表上的这三个外键延后到这里用 ALTER TABLE 补加；
-- 反方向的外键（dept.leader_id、file.uploader_id、各 created_by/updated_by）
-- 在建表时已内联声明，被引用表均先建好。
ALTER TABLE sand_system_user
    ADD CONSTRAINT fk_sand_system_user_dept_id
        FOREIGN KEY (dept_id) REFERENCES sand_system_dept (id) ON DELETE RESTRICT,
    ADD CONSTRAINT fk_sand_system_user_post_id
        FOREIGN KEY (post_id) REFERENCES sand_system_post (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_sand_system_user_avatar_file_id
        FOREIGN KEY (avatar_file_id) REFERENCES sand_system_file (id) ON DELETE SET NULL;
