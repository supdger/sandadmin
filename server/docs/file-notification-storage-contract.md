# 安全文件存储、分片上传与站内通知契约

本文是独立候选迁移草案与模块契约说明，不是已批准迁移；不修改 0001–0003 数据库底座，也不在任何环境自动建表。目标数据库：PostgreSQL 15+ 与 MySQL 8.4 LTS+。

## 1. 对象存储契约

`Sandadmin\Domain\File\SecureObjectStorage` 是统一端口：`write/put/read/exists/delete/temporaryUrl`。

硬约束：

- 对象键第一段必须是正整数组织号，形态为 `<org_id>/<object>`；本地与 S3 适配器实例绑定组织号，跨组织键返回 `PERMISSION_DENIED`。
- 对象键只允许小写字母、数字、`.`、`_`、`-` 和 `/` 分段；拒绝绝对路径、反斜杠、百分号编码、空段与 `..` 段。
- 本地适配器经 `SafeFs` 做根内限定、`lstat` 符号链接拦截、同目录临时文件原子落位与 0640 权限。
- 上传入口同时校验扩展名白名单、finfo MIME 白名单与文件头魔数；`txt/csv/md` 没有魔数，按有效 UTF-8 且无危险控制字节做全文件流式识别。
- 本机临时 URL 用 HMAC-SHA256 签名 `key + expires`，常数时间比较；缺密钥时拒绝生成，不退化成无签名地址。S3 适配器使用 SigV4 预签名 GET。
- `POST /api/admin/v1/files/{file_id}/temporary-url` 在沿用附件下载授权后生成 300 秒链接；`GET /api/admin/v1/file-objects/download` 免登录校验签名与过期时间，并回查元数据删除状态，过期或篡改一律拒绝。
- S3 网络传输边界是 `S3ObjectTransport`；适配器已实现对象键、流式哈希、大小切断、SigV4 与状态码语义，实际 HTTP 客户端由部署层实现该端口。

## 2. 分片上传状态机

状态：`open → completed|aborted|expired`。只有 `open` 接受分片。

规则：

1. `begin` 校验组织号、总大小、单片大小、总 SHA-256、分片数与扩展名白名单；会话号使用 32 位小写十六进制随机串，不用雪花号作对外不可猜令牌。
2. 分片可乱序写入；每个分片必须等于该序号应有大小，可提供单片 SHA-256 再校验。
3. 分片对象键包含序号与内容 SHA-256 前缀，内容冲突不会互相覆盖；同序号同尺寸同 SHA-256 重复写入幂等返回，同序号不同内容由账本唯一约束与复核拒绝。
4. `complete` 依序号合并，核对每片真实字节数、总字节数、文件头/MIME/扩展名与总 SHA-256；全部通过才写由会话号与内容摘要确定的最终对象、按存储键幂等登记 `sand_system_file` 附件元数据并把会话置为 `completed`，随后尽最大努力删除分片对象。
5. `abort` 与 `sweepExpired` 做状态迁移并清分片；清理不是事务的一部分，孤儿分片可再次清扫。
6. 会话账本必须通过共享存储端口 `UploadSessionStore` 读写，禁止放在 Workerman 进程内存；进程重启、worker 切换后会话仍可续传。
7. HTTP 契约：`POST /api/admin/v1/file-upload-sessions` 初始化，`GET` 查询进度，`PUT .../chunks/{chunk_index}` 写原始二进制分片，`POST .../complete` 合并，`DELETE` 中止。会话只允许上传人本人读写，其他用户按不存在处理。

## 3. 候选表结构（PostgreSQL 15+）

```sql
CREATE TABLE sand_system_upload_task (
    id            bigint        NOT NULL,  -- 应用层雪花号；接口不暴露
    session_key   char(32)      NOT NULL,  -- 对外不可猜上传会话号
    org_id        bigint        NOT NULL,
    original_name varchar(255)  NOT NULL,
    extension     varchar(16)   NOT NULL,
    size_bytes    bigint        NOT NULL,
    chunk_size    integer       NOT NULL,
    chunk_count   integer       NOT NULL,
    sha256        char(64)      NOT NULL,
    state         varchar(16)   NOT NULL,
    uploader_id   bigint        NOT NULL,
    visibility    varchar(16)   NOT NULL,
    storage_key   varchar(240)  NULL,
    file_id       bigint        NULL,
    create_time   timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time   timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expire_time   timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_system_upload_task PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_upload_task_session_key UNIQUE (session_key),
    CONSTRAINT ck_sand_system_upload_task_size CHECK (size_bytes > 0),
    CONSTRAINT ck_sand_system_upload_task_chunk CHECK (chunk_size > 0 AND chunk_count > 0),
    CONSTRAINT ck_sand_system_upload_task_state CHECK (state IN ('open', 'completed', 'aborted', 'expired')),
    CONSTRAINT ck_sand_system_upload_task_sha256 CHECK (sha256 ~ '^[0-9a-f]{64}$'),
    CONSTRAINT ck_sand_system_upload_task_visibility CHECK (visibility IN ('private', 'public')),
    CONSTRAINT fk_sand_system_upload_task_uploader
        FOREIGN KEY (uploader_id) REFERENCES sand_system_user (id) ON DELETE RESTRICT,
    CONSTRAINT fk_sand_system_upload_task_file
        FOREIGN KEY (file_id) REFERENCES sand_system_file (id) ON DELETE SET NULL
);
CREATE INDEX ix_sand_system_upload_task_expire_time
    ON sand_system_upload_task (expire_time, session_key) WHERE state = 'open';
CREATE INDEX ix_sand_system_upload_task_org_time
    ON sand_system_upload_task (org_id, create_time DESC);

CREATE TABLE sand_system_upload_chunk (
    session_key  char(32)      NOT NULL,
    chunk_index  integer       NOT NULL,
    size_bytes   integer       NOT NULL,
    sha256       char(64)      NOT NULL,
    create_time  timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_upload_chunk PRIMARY KEY (session_key, chunk_index),
    CONSTRAINT fk_sand_system_upload_chunk_task
        FOREIGN KEY (session_key) REFERENCES sand_system_upload_task (session_key) ON DELETE CASCADE,
    CONSTRAINT ck_sand_system_upload_chunk_index CHECK (chunk_index >= 0),
    CONSTRAINT ck_sand_system_upload_chunk_size CHECK (size_bytes > 0),
    CONSTRAINT ck_sand_system_upload_chunk_sha256 CHECK (sha256 ~ '^[0-9a-f]{64}$')
);
```

## 4. 候选表结构（MySQL 8.4 LTS+）

```sql
CREATE TABLE sand_system_upload_task (
    id            bigint        NOT NULL,
    session_key   char(32)      NOT NULL,
    org_id        bigint        NOT NULL,
    original_name varchar(255)  NOT NULL,
    extension     varchar(16)   NOT NULL,
    size_bytes    bigint        NOT NULL,
    chunk_size    int unsigned  NOT NULL,
    chunk_count   int unsigned  NOT NULL,
    sha256        char(64)      NOT NULL,
    state         varchar(16)   NOT NULL,
    uploader_id   bigint        NOT NULL,
    visibility    varchar(16)   NOT NULL,
    storage_key   varchar(240)  NULL,
    file_id       bigint        NULL,
    create_time   datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time   datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    expire_time   datetime      NOT NULL,
    CONSTRAINT pk_sand_system_upload_task PRIMARY KEY (id),
    CONSTRAINT uk_sand_system_upload_task_session_key UNIQUE (session_key),
    CONSTRAINT ck_sand_system_upload_task_size CHECK (size_bytes > 0),
    CONSTRAINT ck_sand_system_upload_task_chunk CHECK (chunk_size > 0 AND chunk_count > 0),
    CONSTRAINT ck_sand_system_upload_task_state CHECK (state IN ('open', 'completed', 'aborted', 'expired')),
    CONSTRAINT ck_sand_system_upload_task_sha256 CHECK (REGEXP_LIKE(sha256, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_sand_system_upload_task_visibility CHECK (visibility IN ('private', 'public')),
    CONSTRAINT fk_sand_system_upload_task_uploader
        FOREIGN KEY (uploader_id) REFERENCES sand_system_user (id) ON DELETE RESTRICT,
    CONSTRAINT fk_sand_system_upload_task_file
        FOREIGN KEY (file_id) REFERENCES sand_system_file (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX ix_sand_system_upload_task_expire_time
    ON sand_system_upload_task (expire_time, session_key);
CREATE INDEX ix_sand_system_upload_task_org_time
    ON sand_system_upload_task (org_id, create_time DESC);

CREATE TABLE sand_system_upload_chunk (
    session_key  char(32)      NOT NULL,
    chunk_index  int unsigned  NOT NULL,
    size_bytes   int unsigned  NOT NULL,
    sha256       char(64)      NOT NULL,
    create_time  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    update_time  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT pk_sand_system_upload_chunk PRIMARY KEY (session_key, chunk_index),
    CONSTRAINT fk_sand_system_upload_chunk_task
        FOREIGN KEY (session_key) REFERENCES sand_system_upload_task (session_key) ON DELETE CASCADE,
    CONSTRAINT ck_sand_system_upload_chunk_index CHECK (chunk_index >= 0),
    CONSTRAINT ck_sand_system_upload_chunk_size CHECK (size_bytes > 0),
    CONSTRAINT ck_sand_system_upload_chunk_sha256 CHECK (REGEXP_LIKE(sha256, '^[0-9a-f]{64}$'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

正式迁移时还必须补同名 `.down.sql`、做测试库「升级 → 回退 → 再升级」验证；生产不执行回退脚本。MySQL 使用 `datetime` 与写入层统一 UTC 口径，编号列与底座外键同为有符号 `bigint`，避免 2038 年范围与外键类型不一致。

既有 `sand_system_file.storage_key` 若仍是早期 32 位十六进制扁平键，本地适配器只给已登记对象保留读/删兼容口，保证升级前附件与导出文件仍可下载；新写入、分片对象与临时签名 URL 一律拒绝扁平键。正式迁移仍必须同事务把键改成 `1/<旧键>`，并用停机/对象搬运脚本把根下对象移入对应组织目录；多组织隔离不能依赖该兼容口。

## 5. 站内通知契约

- 模板只能由受信任代码在装配期注册（业务模块经 `NotificationRuntime::fromWebman` 的追加模板参数传入），模板号形如 `system.notice`；注册表冻结后只读，常驻进程内不保存请求态。
- 模板变量只支持 `{{ name }}` 形态；正文变量做 HTML 转义，链接变量做 URL 编码；只做一轮替换，变量值里的花括号不会被再次当模板执行。缺变量、残缺占位符、非法链接直接拒绝。
- 投递目标支持组织、角色、指定用户组合，最终收件人取并集去重；1.x 单组织部署只接受组织 1，其他组织解析为空，不静默跨组织投递。
- 渲染结果经 `NotificationDeliveryStore` 同事务批量写入既有 `sand_system_notification`；通知不存模板原文，避免后续改模板影响历史消息。
- 已读/未读沿用 `read_time`；支持单条已读、全部已读和 `POST /api/admin/v1/notifications/read` 指定编号批量已读。分页查询沿用 `GET /api/admin/v1/notifications` 的 `page/page_size/unread_only` 契约。

## 6. 明确边界

- 本契约不放开任意用户在线编辑通知模板；模板属于受信任代码，不从请求体接受模板语法。
- 本契约不执行生产建库或迁移。
- `SAND_FILE_URL_SECRET` 未配置时，本机临时 URL 生成失败关闭；上传、下载主链不受影响。
