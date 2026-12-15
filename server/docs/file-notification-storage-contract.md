# 安全文件存储、分片上传与站内通知契约

本文是文件存储、分片上传与站内通知契约说明。上传会话表已落为 0014 正式双库迁移（PostgreSQL 15+ 与 MySQL 8.4 LTS+）；不修改已封存的 0001–0007 数据库底座。

## 1. 对象存储契约

`Sandadmin\Domain\File\SecureObjectStorage` 是统一端口：`write/put/read/exists/delete/temporaryUrl`。

硬约束：

- 对象键组织前缀固定为 `org/<org_id>/`，与多组织键契约一致；绑定组织的适配器拒绝跨组织键，多组织适配器要求写入方显式传组织号。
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
5. `abort` 与 `sweepExpired` 先做终态迁移再清分片；对象删除成功后才删除分片到账行，到账行就是回收清单，失败行会留给调度重试。
6. 会话账本必须通过共享存储端口 `UploadSessionStore` 读写，禁止放在 Workerman 进程内存；进程重启、worker 切换后会话仍可续传。
7. HTTP 契约：`POST /api/admin/v1/file-upload-sessions` 初始化，`GET` 查询进度，`PUT .../chunks/{chunk_index}` 写原始二进制分片，`POST .../complete` 合并，`DELETE` 中止。会话只允许上传人本人读写，其他用户按不存在处理。

## 3. 正式迁移与并发口径

`sand_system_upload_task` / `sand_system_upload_chunk` 的权威结构见：

- PostgreSQL：`server/database/migrations/0013_create_upload_task.sql` 至 `0017_create_upload_chunk.sql`
- MySQL：`server/database/migrations/mysql/0013_create_upload_task.sql` 至 `0017_create_upload_chunk.sql`

两条迁移都有同名 `.down.sql`；测试库按「升级 → 回退 → 再升级」验证，生产回退靠制品回滚与备份，不执行回退脚本。表结构包含会话幂等键、组织号、分片参数、状态、上传人、最终对象键与文件元数据关联；分片表以 `(session_key, chunk_index)` 为主键幂等去重。

状态写入口径：账本保存在事务内先 `SELECT ... FOR UPDATE` 锁定会话行并复核当前状态，再写下一状态。`writeChunk`、`complete`、`abort` 与过期清理都以 `open` 为期望当前状态；并发请求晚到只能看到状态已变化，不能覆盖 `completed/aborted/expired` 终态。分片到账行用主键幂等，重复同尺寸同摘要接受，内容冲突拒绝。

配额口径：初始化会话按同一组织汇总所有未过期 `open` 会话的在途字节，同时检查上传人上限与组织上限；PostgreSQL 用事务内咨询锁、MySQL 用命名锁按组织串行化复核与插入，避免并发会话绕过总量。过期清理由 `upload_session_cleanup` 常驻进程每分钟限量处理一批：先把过期 open 会话转终态，再扫描所有仍留有分片到账行的终态会话回收对象；删除失败时到账行保留，下一轮按行重试。

既有 `sand_system_file.storage_key` 若仍是早期 32 位十六进制扁平键，本地适配器只给已登记对象保留读/删兼容口，保证升级前附件与导出文件仍可下载；新写入与分片对象一律拒绝扁平键。附件通过下载授权并解析到可信组织后，服务把旧对象确定性搬入 `org/<org_id>/` 前缀，再用「旧键仍匹配」的条件更新改写元数据；并发或中断后重试同一目标键。未通过授权与归属核验时不迁移、不做批量改写。

## 4. 站内通知契约

- 模板只能由受信任代码在装配期注册（业务模块经 `NotificationRuntime::fromWebman` 的追加模板参数传入），模板号形如 `system.notice`；注册表冻结后只读，常驻进程内不保存请求态。
- 模板变量只支持 `{{ name }}` 形态；正文变量做 HTML 转义，链接变量做 URL 编码；只做一轮替换，变量值里的花括号不会被再次当模板执行。缺变量、残缺占位符、非法链接直接拒绝。
- 投递目标支持组织、角色、指定用户组合，最终收件人取并集去重；1.x 单组织部署只接受组织 1，其他组织解析为空，不静默跨组织投递。
- 渲染结果经 `NotificationDeliveryStore` 同事务批量写入既有 `sand_system_notification`；通知不存模板原文，避免后续改模板影响历史消息。
- 已读/未读沿用 `read_time`；支持单条已读、全部已读和 `POST /api/admin/v1/notifications/read` 指定编号批量已读。分页查询沿用 `GET /api/admin/v1/notifications` 的 `page/page_size/unread_only` 契约。

## 5. 明确边界

- 本契约不放开任意用户在线编辑通知模板；模板属于受信任代码，不从请求体接受模板语法。
- `SAND_FILE_URL_SECRET` 未配置时，本机临时 URL 生成失败关闭；上传、下载主链不受影响。
