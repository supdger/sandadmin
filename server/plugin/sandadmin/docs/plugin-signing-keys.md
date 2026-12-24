# 插件包签名密钥管理规范（PLG-02，定稿）

本文是 SandAdmin 1.x 离线插件包签名的密钥管理规范：信任模型、信任根、
私钥保管、轮换、吊销、构建门禁与验签语义。验签实现见
`server/plugin/sandadmin/src/Module/Package/PackageSignature.php` 与 `tools/package-ops`。

## 信任模型

- 插件等于完全信任：插件是权限等同内核的完全受信代码；宿主不提供
  插件沙箱，文档与对外口径不得暗示存在隔离。签名只是「包来自受信
  来源且未被篡改」的准入证明。
- 验签失败一律拒绝：未提供签名、签名文件不可读、签名信封格式不符、
  信任配置缺失或损坏、kid 未知或已吊销、签名与包字节不符，全部按验签
  失败处理——不解包、零写入。

## 信任根与公钥管理

- 官方验签公钥随内核发行版本内嵌分发，每把公钥带 key id（kid）与
  指纹；后台界面不提供新增、修改或删除入口。
- 仓内生产信任根是 `server/plugin/sandadmin/config/package-trust-root.json`。公开仓库
  不含正式官方公钥，因此仓内该文件的 `keys` 必须为空；空信任根不是
  「放行全部」，而是没有可用官方钥、签名验签 fail-closed。
- 发布构建通过 `tools/build-release.sh --package-trust-root <path>`
  接收受控输入并注入正式信任根；构建前用
  `tools/package-trust-root-check.php` 校验 schema、kid 范围、密钥长度、
  base64、重复项与指纹。该参数是构建期显式输入，不是运行时环境变量，
  也不能放宽验签。
- 出正式包必须给 `--assembly-signing-command <signtool>` 和
  `--assembly-signing-key-id <kid>`：构建进程只把规范化待签载荷文件和 kid
  交给外部签名程序，程序 stdout 返回严格 `{ "kid", "alg", "sig" }` JSON
  信封；宿主随后按信任根完成数学验签并激活 `assembly/current.json`。
  `<signtool>` 必须是一个可执行程序；KMS 或签名服务需要额外参数时，用
  部署方受控的包装脚本固定参数，不把签名命令当 shell 文本拼接。
  kid 对应公钥须在注入的信任根内；缺任一项不出包。生产私钥离线保管或放入
  HSM/云 KMS，构建进程、CI、应用服务器都不读取私钥本体。
  `--assembly-signing-key-file` 只保留为本地演练/应急兼容入口，不是正式
  发布路径；任何私钥文件都不得进入制品。已有插件实例升级时在启动前运行
  `tools/upgrade-assembly.sh`，按实例插件账本重编 instance 装配并走同一
  外部签名与验签闭环。升级入口按同一源哈希刷新宿主聚合契约产物和受管插件的
  生成路由文件，不改写插件契约、源码、清单或前端源码；它会按实例配置读取
  Worker 进程数与数据库连接容量，候选构建、签名或激活失败时恢复原运行期产物，
  不让现役装配在重启时被摘要门禁拒启。候选生成后的本代次运行期产物快照作为
  `runtime-backup.json` 随候选清单一起验签封入；回退代次时先核验目标代次签名
  与成员摘要，再按目标代次快照恢复运行期产物并复核目标代次，避免跨多代回退
  时错用当前代次的上一现场。
- 信任根 schema：`version` 固定 1，`keys` 是对象列表，`revoked_kids`
  是 kid 列表；schema 严格闭合，未知字段按损坏处理。每个 key 对象为：

```json
{
  "kid": "official-2026-main",
  "alg": "Ed25519",
  "public_key": "<base64 raw 32-byte public key>",
  "fingerprint": "<sha256(raw public key) lowercase hex>"
}
```

- kid 冻结为 `^[a-z0-9][a-z0-9._-]{1,63}$`，最长 64 字符。正式官方
  kid 前缀 `official-`；development-only 测试 kid 前缀 `official-test-`。
  指纹加载时重算，mismatch、重复 kid、重复公钥、坏 base64、错误长度
  都使整个信任配置 fail-closed。
- `server/plugin/sandadmin/config/package-trust-test-keys.json` 只放 development-only
  官方测试公钥。只有 `server/build-manifest.json` 的 `build_kind` 严格等于 `development`
  的未编译构建才并入受信集合；编译制品绝不接受 `official-test-` 钥。
  测试种子只许存在于测试代码，用来重放测试签名，不是生产私钥，不得
  充当正式信任根。
- 部署方自有签名公钥只能经 CLI 加入本地信任白名单；后台界面不提供
  新增、修改或删除入口，也没有 HTTP 写入口。部署方 kid 不得使用
  `official-` 前缀，防止冒充官方钥。

## 本地白名单与审计

- 白名单文件是 `server/runtime/package-trust/whitelist.json`；
  `server/runtime/` 不进 git。文件缺失按空白名单处理，文件损坏按
  fail-closed 处理。目录与文件尽量使用 0700/0600 权限；候选文件先写在
  同目录，再 rename 生效。白名单只允许登记公钥，`revoked_kids` 必须为空；
  吊销只由内核信任根下发，部署方本地文件不能吊销官方 key。
- CLI 子命令：`php tools/package-ops trust-add <kid> <pubkey-file>`
  加入白名单，`php tools/package-ops trust-list` 只列 kid 与指纹，
  不输出公钥材料。原来的 `--pubkey` 逐次传入任意公钥入口已退役；
  check/install/upgrade 只按信任根与白名单选钥。
- `trust-add` 顺序：锁定白名单 → 暂存候选 → 写审计成功 → rename 生效。
  审计失败、数据库不可用或白名单损坏都不激活 key。文件 rename 与数据库
  插入无法做到真正跨系统原子；若审计成功而 rename 失败，命令按失败返回，
  公钥不激活，但可能留下一条审计记录，需要运维按审计复核。
- 审计复用 `sand_system_audit_log`：`actor_type='system'`、
  `actor_id=null`、`actor_name` 来自 `SAND_PACKAGE_OPS_ACTOR` 或操作系统
  用户名（截断到表字段长度），`module='plugin'`。target 与 changes 至少
  记录 kid、公钥指纹、动作与时间；不记录公钥全文、私钥、DSN 或连接串。

## 签名格式

- 算法固定为 Ed25519，对插件包 zip 字节整体做分离签名；所有安装、
  升级与检查通道都必须先验签后解包。
- 签名侧车文件严格为 JSON 信封：
  `{ "kid": "<key id>", "alg": "Ed25519", "sig": "<base64>" }`。
  `alg` 必须严格等于 `Ed25519`，`sig` 解码后必须是 64 字节签名。
- 验签按 kid 选钥；未知 kid、无 kid、kid 格式非法、不在信任根/白名单、
  命中吊销表、旧裸签名/base64 格式、信封带多余字段或缺字段，全部验签
  失败。只有签名文件完全不存在时，显式 `--allow-unsigned` 才可按未签名
  处理且 `signature_verified=false`；任何 malformed signature 都不得被
  `--allow-unsigned` 放行。
- 多把未吊销受信公钥可以并存，构成轮换窗口；任一签名 kid 对应未吊销
  受信公钥且签名数学验证通过，才是真实验签通过。

## 私钥保管

- 生产发布私钥由技术总监书面指定的一名密钥保管人持有，保管人登记在
  受控密钥台账中；公开仓库文档不登记个人姓名，姓名与交接登记只写入
  受控台账。私钥离线保管或放入 HSM/云 KMS。
- 仓库、CI、应用服务器和后台账号都不是生产发布私钥的持有者；CI/构建
  环境只拿得到签名接口，拿不到私钥本体；每次签名动作双人复核。
- 私钥永不进代码仓库、数据库、日志、Issue 或会话记录；任何环节不出
  私钥明文。
- 本仓不含生产签名私钥，也不含正式官方公钥；仓库内测试密钥只用于
  开发/测试，不得充当正式信任根。

## 轮换

- 新公钥随内核版本下发，新旧公钥并存一段窗口期；窗口内任一未吊销
  受信公钥验签通过的包都可安装。
- 旧私钥停用即吊销，不再产生新签名。
- 轮换计划、执行人、窗口起止、完成确认全部写审计。

## 吊销

- 吊销列表随内核更新下发，按 kid 生效；验签时 kid 命中吊销列表即拒绝，
  即使同名公钥仍在 `keys` 中也不例外。
- 私钥疑似泄露：立即吊销该 kid、发安全公告、用新密钥重签受影响包；
  疑似泄露的密钥一律作废，不得沿用。

## 构建门禁与验签结果

- 编译版禁止插件安装、升级、卸载；生产只保留查看、启用、停用。
- 生产/编译判定只认 `server/build-manifest.json` 的构建期标记，
  `Sandadmin\Infra\BuildKind` 是 PackageOps 插件生命周期的唯一判定点：
  只有文件存在、JSON 合法且 `build_kind` 严格等于 `development` 时才是
  未编译开发构建；文件缺失、不可读、JSON 非法、`build_kind` 缺失或任何
  其他值都按编译制品处理。
- 环境变量不能放宽构建门禁。`SAND_PACKAGE_OPS=1` 只是未编译开发构建里
  的网页申请通道开关，不是生产判定；`APP_ENV`、`SAND_COMPILED` 不参与
  构建形态判定。`SAND_PACKAGE_OPS_ACTOR` 只作为 CLI 审计操作人显示名，
  不参与任何信任或放行判定。
- 验签结果 `signature_verified` 如实出现在执行结果与 CLI 输出：
  真实验签通过才为 true；`--allow-unsigned` 放行必须为 false。`--allow-unsigned`
  只在未编译开发构建的显式 CLI 演练中可用，不能进入编译版。

## 制品签名保护现状

- 目标仍是「信任根公钥随内核制品一起受签名保护」。当前发布链产出
  tar.gz、SHA-256、SBOM 与 provenance，但尚未实现内核制品本身的签名
  与验签链；本文不把 SHA-256 或 provenance 冒充为制品签名。
- 在该缺口闭合前，正式信任根注入机制只能保证构建期受控替换与 schema
  校验，不能声称信任根已经随制品签名保护。该事项是发布安全链剩余缺口，
  不得在 release notes 或验收结论中写成已完成。

## 实现现状对照

| 规范条目 | 当前实现 | 差距 |
| --- | --- | --- |
| 构建期标记与 fail-closed 判定 | 已实现：`server/build-manifest.json` 源码检出为 `development`，发布构建改写为 `compiled`；`BuildKind` 是 PackageOps 插件生命周期的唯一判定点 | 一致 |
| 编译版禁安装/升级/卸载，环境变量不能放宽 | 已实现：CLI 生命周期闸只看构建清单；网页闸经 `PackageGate` 委托 `BuildKind` | 一致 |
| 先验签后解包、验签失败一律拒绝 | 已实现：Ed25519 分离签名，验签先于 zip 解析，问题清单即拒绝 | 一致 |
| `signature_verified` 真值 | 已实现：真验签通过才为 true，`allow-unsigned` 为 false | 一致 |
| 官方公钥内嵌内核发行包 | 机制已实现：仓内生产信任根为空，发布构建用 `--package-trust-root` 注入受控正式信任根 | 正式 key 的受控签发/保管流程需在发布链执行；制品签名保护未闭合 |
| 部署方公钥 CLI 白名单 + 审计 | 已实现：`trust-add`/`trust-list`，审计失败不激活 | 文件与数据库无法完全原子，失败残留按上文口径复核 |
| 签名带 kid、多密钥并存 | 已实现：严格 JSON 信封，按 kid 选钥，轮换窗口可多钥并存 | 一致 |
| 吊销列表随内核更新下发 | 已实现：`revoked_kids` 随信任根加载，命中即拒绝 | 一致 |
| 制品签名保护信任根 | 未实现：发布链只有 SHA-256/SBOM/provenance，无制品签名验证 | 剩余缺口 |
| 隔离目录安装闭环 | 已实现：验签后解包到隔离暂存目录，失败按 journal 回滚 | 一致 |
