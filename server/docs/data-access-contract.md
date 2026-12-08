# 数据访问契约补充：乐观锁与消息游标

本文登记当前接口里的并发版本口径，避免新协议误改旧资源。权威接口形状仍以 `contract/openapi.yaml` 为准。

## 既有 STALE_VERSION 资源盘点

核对口径：OpenAPI `x-error-codes` 是否声明、请求是否携带并发字段、实际写谓词。并发保护分四档：**A** 原子版本谓词写（`WHERE … AND version`）、**B** 写前读取比对但写谓词不含版本（先查后写有竞态）、**C** 名义声明但无任何并发载体、**D** 未声明亦无保护。本期只登记事实，不改变部门以外任何资源的旧协议。

| 资源/操作 | OpenAPI 声明 | 实际写条件 | 档位 |
| --- | --- | --- | --- |
| 部门编辑、删除 | 声明 | 事务内锁行后 `WHERE id AND version` 原子写（本批新增） | A |
| 角色数据范围保存 | 声明 | 请求体 `base_version` 对照 `authz_version`，不符抛 409；最终写回 `UPDATE … authz_version + 1 … WHERE id`，写谓词本身不含版本 | B |
| 菜单编辑、移动、可见性 | 声明 | 请求体 `base_version` 经 `assertVersion()` 对照整树版本，不符抛 409；节点写本身按 `menu_key`，写谓词不含版本 | B |
| 菜单删除 | 声明（`menusDestroy` 含 `STALE_VERSION`） | 删除请求不带任何版本字段，`removeNode()` 无 `assertVersion()`，删除按 `menu_key` | C |
| 用户编辑、启停、删除 | 声明 | 无 `version`/`base_version` 请求字段；写谓词仅 `WHERE id [AND delete_time IS NULL]` | C |
| 角色编辑、启停、删除 | 声明 | 无并发请求字段；写谓词仅 `WHERE id` | C |
| 岗位编辑、启停、删除 | 声明（含 `postsDestroy`） | 无并发请求字段；写谓词仅 `WHERE id`（`DELETE FROM sand_system_post WHERE id = ?`） | C |
| 用户重置密码 | **未声明**（`usersResetPassword` 错误码仅 `USER_NOT_FOUND/LAST_ADMIN`） | 写谓词仅 `WHERE id` | D |
| 字典类型编辑、字典项编辑/新增/启停 | 未声明 | 无并发请求字段；编辑谓词 `WHERE id` | D |
| 字典项排序 | 未声明 | 写谓词 `WHERE id AND type_id`（同类型内排序范围限定，非并发版本） | D |
| 公告写操作 | 未声明 | 无并发请求字段 | D |
| 插件配置写操作 | 未声明 | 无并发请求字段 | D |

说明：B 档的 `base_version` 是先读取再比对的前置检查，写谓词本身不含版本，存在检查后写前被并发推进的竞态窗口；角色 `authz_version` 是授权代次，不作为角色所有业务字段的通用编辑版本。C 档是 OpenAPI 名义声明与实现的差异，登记在此避免误以为已有保护。本期保留以上全部旧协议，未来逐资源处理。

`STALE_VERSION` 的用户文案与 HTTP 409 语义不变；本表只说明并发载体，不扩大任何接口权限。

## 部门 version

- `sand_system_dept.version` 是有符号 `bigint NOT NULL DEFAULT 1`，接口用十进制字符串表示，合法范围 `1..9223372036854775807`。
- 创建、树、删除预检响应返回 `version`。
- `PUT /api/admin/v1/depts/{dept_id}` 在请求体携带 `version`；主库事务内先 `SELECT ... FOR UPDATE`，业务校验后用 `WHERE id AND version` 原子写入并执行 `version = version + 1`。
- `DELETE /api/admin/v1/depts/{dept_id}` 用 `If-Match: "<version>"` 携带同一版本；删除同样锁行后在事务内判定。
- 版本不一致返回 `409 STALE_VERSION`；部门不存在返回 `DEPT_NOT_FOUND`；格式错误以及严格模式缺失返回 `422 VALIDATION_FAILED`。
- `DB_REQUIRE_DEPT_VERSION=false` 是排旧兼容窗：仍接受旧 `base_version`；旧写入端排净后切 `true`。`base_version` 不能替代部门 `version`。
- 负责人批量清理（用户删除联动）执行 `version = version + 1`，不能只靠外键 `SET NULL` 静默改变部门。

## 消息中心游标分页

`GET /api/admin/v1/notifications` 同时支持两种分页形状：

- 旧形状：`page`/`page_size`，响应含 `total/page/page_size`。它只为旧客户端保留，`OFFSET > 1000` 返回 `422`，新前端不得使用。
- 新形状：`pagination=cursor&limit=1..100[&cursor=...]`，响应只含 `items/next_cursor/has_more`；末页 `next_cursor=null`。不能与 `page/page_size/sort` 混用。

游标内容包含排序位置、范围摘要和过期时间，使用 32 字节 HMAC 密钥签名；密钥来自 `DB_CURSOR_HMAC_KEY`（base64 编码），不热更新，改动需重启。伪造、过期、跨用户、跨部门范围、跨未读筛选或跨页大小复用都返回 `422`。密钥缺失时游标模式返回 `503 DEPENDENCY_UNAVAILABLE`，不影响旧分页。

合并顺序为 `(event_time DESC, kind_rank DESC, numeric_id DESC)`；个人通知源秩为 0，公告源秩为 1。公告只取 `state='published'`、未过期且 `published_time` 非空的行；已读状态实时读取，不作为游标稳定键。两个源分别用字典序边界取 `limit+1` 后在应用层合并裁切，不做 `COUNT`，不使用 `OFFSET`。

前端 URL 只保留未读筛选等稳定条件；游标留在页面状态。刷新、后退或分享链接都回到第一页，避免把临时位置当成永久地址。
