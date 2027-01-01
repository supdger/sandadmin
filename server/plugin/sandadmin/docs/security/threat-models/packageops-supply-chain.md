# PackageOps 插件安装与供应链威胁模型

范围：插件发行包（zip）的构建、签名、分发、catalog 元数据、安装/升级/
卸载执行（CLI 与网页登记通道）、插件契约收集、系统升级入口。共同口径
（规模、数据库版本、状态五分法、#109/3k 编号、未合并 PR）见
`README.md`，本文不再重复。

## 一、核心前提：插件等于完全信任

**插件代码权限等同内核。** 1.x 没有插件沙箱：插件 PHP 代码在内核进程
内执行，能拿到的能力 = 内核能拿到的能力——数据库全量连接、Redis、
文件系统、出网、环境变量里的密钥材料、其他插件与内核本身的全部代码
与数据。签名只是「包来自受信来源且未被篡改」的**准入证明**，不构成
沙箱、不限制插件运行期能力、不对外暗示有隔离。这一口径与
`server/docs/plugin-signing-keys.md:8-14`（信任模型节）一致。

后果必须写穿：一个恶意的、被篡改的或被供应链污染的插件一旦装上，
可导致——

- 内核失陷：在内核进程内执行任意代码，植入持久化后门；
- 数据全量泄露/篡改：直连数据库读写所有表，包括会话、审计、用户
  口令哈希；
- 密钥与令牌泄露：读环境变量、配置文件与内存中的密钥材料、机器
  令牌、会话令牌；
- 横向移动：以宿主身份出网、读写文件系统任意可达路径、访问 Redis
  与内网服务；
- 审计抵赖：以内核身份改写或删除审计线索（受审计表只追加约束与
  库账号分离限制的部分除外）。

因此**信任根、审批、审计、发版门禁和回滚是唯一防线**：防线全部在
「装进来越过边界之前」，越过之后没有任何运行期限制。这决定了本文
所有威胁条目的严重度基调：准入链路上任何一个环节的缺口都是
高危。

## 二、非目标

- 不分析插件运行期资源隔离（CPU/内存配额）——E2 明确 1.0/1.1 不做，
  属于「不做」项，理由与代价见 E2 行与设计稿。
- 不分析插件业务逻辑自身的漏洞（那归各插件自己的威胁模型）。
- 不重复 3i/3j 的异步、性能容量分析；连接预算相关只在与安装闸
  交叉处引用（D2）。

## 三、攻击者画像

| 攻击者 | 能力 | 目标 |
| --- | --- | --- |
| 供应链攻击者 | 污染插件仓、CI、依赖或发行资产；盗用或仿冒签名密钥 | 让受信渠道发出含后门的包 |
| 恶意插件作者 | 合法上架或诱骗部署方安装其插件 | 借完全信任面持久化驻留、窃数据 |
| 外部攻击者（无账号） | 构造恶意 zip 诱使管理员安装；攻击下载与元数据链路 | 以安装通道为跳板进内核 |
| 低权限/被盗号的管理员 | 持有后台账号但无超管或 sudo | 滥用安装/升级/卸载通道提权 |
| 失控的部署脚本或 CI | 凭据外泄后被用于签名或安装 | 绕过双人复核与审批 |

## 四、信任边界图

```mermaid
flowchart LR
    subgraph 供应链[CI 与供应链 密钥域]
        repo[插件独立仓库 已提交修订]
        ci[CI 构建 zip+SBOM+provenance]
        privkey[签名私钥 离线或 KMS]
        catalog[catalog.json 元数据]
    end
    subgraph 部署侧[部署与构建环境]
        cli[tools/package-ops CLI]
        workdir[隔离暂存目录]
    end
    subgraph 内核[Webman 内核]
        gate[PackageGate 编译版闸]
        ops[PackageOps 网页登记通道]
        exec[PackageExecutor 执行器]
        registry[插件账本 sand_system_plugin]
    end
    subgraph 插件域[插件完全信任域 装好后与内核无隔离]
        plugindir[server/plugin 运行目录]
    end
    subgraph 数据[数据库与文件存储]
        db[(主库: 账本/生命周期/审计)]
        fs[安装包文件存储]
    end
    repo -->|tag 触发构建| ci
    privkey -->|签名接口 拿不到私钥本体| ci
    ci -->|发行 zip+签名+SHA-256| catalog
    catalog -->|元数据| ops
    cli -->|先验签后解包| exec
    ops -->|只登记生命周期申请| db
    gate -->|编译版整体拒绝| exec
    exec -->|解包落位后无边界| plugindir
    exec -->|记账| registry
    ops -->|上传字节整读+JSON 解析后落存储| fs
```

关键边界只有一条真正有效：**验签与安装闸之前 vs 之后**。插件运行
目录与内核之间无边界，图上如实画出。

## 五、资产清单

| 资产 | 所有者 | 机密性 | 完整性 | 可用性 | 存放位置 | 泄露后果 | 篡改后果 | 不可用后果 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 签名私钥 | 技术总监指定保管人 | 极高 | 高 | 低（离线） | 离线/HSM/云 KMS，不进仓不进库 | 攻击者可签发受信包，等于信任根失陷 | 同左 | 无法发新版签名包 |
| 官方验签公钥与信任根 | 内核发行方 | 低（公开） | 极高 | 中 | 设计：内嵌内核发行包（未落地） | 无 | 信任根被换等于全部包可伪造 | 无法验签即无法安装 |
| 吊销列表与 kid 映射 | 内核发行方 | 低 | 高 | 中 | 设计：随内核更新下发（未落地） | 无 | 已泄露密钥继续被信任 | 无法表达吊销 |
| 发行 zip 与 SBOM/provenance | CI | 低 | 高 | 中 | CI 制品与发布资产 | 无 | 包被换即供应链投毒 | 无法发版 |
| catalog.json 条目（仓库/tag/资产/digest） | 宿主仓 | 低 | 高 | 中 | 仓库根 `catalog.json` | 无 | 指向恶意资产或错误版本 | 市场元数据不可用 |
| 插件账本 sand_system_plugin 与生命周期账本 | 内核 | 中 | 高 | 高 | 主库 | 安装状态泄露（低危） | 账本与实际文件不一致、卸载复活 | 无法判定安装状态 |
| 插件运行目录 server/plugin | 内核+插件 | 高（等同内核） | 极高 | 高 | 文件系统 | 源码与配置泄露 | 即内核失陷 | 业务不可用 |
| 上传待装包字节 | 内核 | 中 | 高 | 低 | sand_system_file/存储根 | 未发行包内容提前泄露 | 装错内容 | 无法安装 |

## 六、安全不变量清单

| 编号 | 不变量 | 违反后果 | 检验形式 | 检验位置/用例 | 现状 |
| --- | --- | --- | --- | --- | --- |
| PKG-INV-1 | 验签失败（含未签名、签名不可读、公钥缺失、字节不符）一律拒绝，不解包、零写入 | 恶意包落盘即内核失陷 | 测试 | `PackageSignature::checkPackage` 各分支负向用例（`server/plugin/sandadmin/src/Module/Package/PackageSignature.php:25-54`） | main 已落地 |
| PKG-INV-2 | 先验签后解包：验签在 zip 目录项解析与任何写入之前 | 解包期路径攻击绕过验签 | 测试 + 代码走查 | `PackageExecutor.php:224-232` 顺序；PackageArchive 不 extractTo（`PackageArchive.php:11-14`） | main 已落地 |
| PKG-INV-3 | 编译版/生产宿主不执行安装、升级、卸载；未设置编译标记时按编译版处理 | 生产网页通道被当安装入口 | 测试 + 启动断言（设计） | `PackageGate.php:22-49`；`PackageExecutor.php:391-394` isLocked 还要求开发构建标记文件 | main 已落地（环境变量可放宽的问题见 PKG-E2） |
| PKG-INV-4 | zip 条目逐条过白名单：拒绝绝对路径、`..` 段、vendor/node_modules、install/update/uninstall.sql、.env、.phar/.so | zip slip 与禁带内容落盘 | 测试 | `PackageArchive.php:169-196` entryProblem；逐条流式写 `PackageArchive.php:198-216` | main 已落地（大小写归一缺失见 PKG-T1、zip bomb 上限缺失见 PKG-D1） |
| PKG-INV-5 | signature_verified 如实记录：真验签通过才为 true，allow-unsigned 放行记 false | 审计与输出说谎，验签形同虚设 | 测试 | `server/docs/plugin-signing-keys.md:52-59`；`PackageExecutor.php:289` | main 已落地 |
| PKG-INV-6 | 官方公钥内嵌内核发行包，部署方公钥只经 CLI 加白名单并记审计；网页通道不能加公钥 | 信任根被网页面替换 | 测试 + CI（设计） | 未实现：`server/docs/plugin-signing-keys.md:61-70` 对照表 | 设计已定但未落地（HR1-a 输入） |
| PKG-INV-7 | 任何环境变量都不能放宽生产判定；生产判定只认构建期标记 | 漏配或伪造环境变量打开安装面 | 反向测试（设计：环境变量放宽不了的用例） | 现状：`PackageGate.php:29-40` 读 `SAND_COMPILED`/`APP_ENV`；6f HR1-b 要求全仓只留一个判定点 | 现状缺口（见 PKG-E2） |
| PKG-INV-8 | 安装/升级失败回滚到操作前状态；进程中断由 journal 恢复，不留半成品 | 半成品插件=不可预知行为面 | 测试 | `PackageExecutor` settle / rollForward / recover、`PackageJournal`；迁移改过库后只前滚不回退，结案前拒绝其他包操作（`PackageRecoveryTest`） | main 已落地 |
| PKG-INV-9 | 迁移执行器未实现前，安装器拒收带 migrations 的包 | 装了包表不存在，半成品库 | 测试（设计） | 设计：6f M-22；迁移执行器现状为未实现（3k R8） | 设计已定但未落地 |
| PKG-INV-10 | 下载包或读 README 不产生副作用：不执行 SQL、不部署文件、不建注册 | 看市场页面即被投毒 | 测试 + 代码走查 | 现状：网页上传通道把上传字节整读入内存（`server/plugin/sandadmin/src/Http/PackageController.php:53`）、`json_decode` 解析并查硬编码 catalog、拒绝编译态内容（`server/plugin/sandadmin/src/Module/Package/PackageOps.php:214-227`、`:381-397` rejectUpload），随后只落存储+登记生命周期申请——包内容不执行 SQL、不解包、不部署运行时文件、不执行任何包内代码 | main 已落地（指「无副作用」部分；整读入内存的放大风险是缺口，见 PKG-D3） |

## 七、STRIDE 逐项分析

### Spoofing 仿冒

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-S1 |
| STRIDE | Spoofing |
| 场景 | 攻击者伪造或替换发行 zip 与签名侧车，诱使部署方经 CLI 安装；或盗用泄露的私钥签发恶意包 |
| 攻击者/前置条件 | 供应链攻击者；需能投递包到部署侧或污染下载源 |
| 受影响资产/边界 | 发行 zip、签名私钥；供应链→内核边界 |
| #109 编号 | X3、E2 |
| 3k 高危编号 | S6（HR1/M-05） |
| 现有防护 | Ed25519 分离签名验证 `server/plugin/sandadmin/src/Module/Package/PackageSignature.php:60-76`；验不过一律拒 `PackageSignature.php:31-53`；私钥保管与双人复核规范 `server/docs/plugin-signing-keys.md:32-38` |
| 缺口 | 现状缺口：公钥由 `--pubkey` 逐次传入（`tools/package-ops` 头部注释、`plugin-signing-keys.md:67`），无官方公钥内嵌、无 kid、无吊销列表、无部署方白名单——信任链的根是「操作者手头那把公钥」，操作者被钓即全盘失陷。规模化后新增缺口：多部署方、多插件渠道并存时缺少密钥轮换与吊销的运转载体，泄露后的处置窗口无限大 |
| 归属 | 1.0（HR1-a 定稿 + HR1-c 实现） |
| 验证/门禁 | 签名带 kid 信封格式 + 吊销列表命中即拒的测试；公钥内嵌后 `--pubkey` 路径删除的静态检查 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-S2 |
| STRIDE | Spoofing |
| 场景 | 仿冒或篡改 catalog 元数据（仓库/tag/资产/digest），让部署侧解析到攻击者控制的资产 |
| 攻击者/前置条件 | 能改宿主仓 catalog.json 或污染其分发的人 |
| 受影响资产/边界 | catalog.json 条目；供应链→部署侧边界 |
| #109 编号 | 无直接对应（catalog 元数据完整性在 #109 中无对应条目，3k S6/S9 已覆盖） |
| 3k 高危编号 | S6（HR1/M-05）、S9（HR3/M-01） |
| 现有防护 | 条目含 SHA-256（`catalog.json` 各版本行）；契约要求仓库+tag+资产+版本+digest 钉死（`.agents/skills/sandadmin1x-plugin/references/packaging.md:41-44`） |
| 缺口 | 现状缺口：main 的 `catalog.json` 仍是旧 `host_min` 单版本形态（如 `catalog.json:16`），`signature`/`kernel_api` 字段未落地；条目 digest 与签名的消费侧（安装闸比对）未接入 main 网页通道；catalog 仓修订与加载证明的验收口径只在规范层。规模化后新增缺口：多插件多渠道后元数据量级上来，人工核对 digest 不可行，需要构建期派生+门禁比对 |
| 归属 | 1.0（随 HR1 与契约构建 Q3 一起收口） |
| 验证/门禁 | catalog schema 静态校验 + digest/签名字段必填的 CI 检查；安装闸 digest 不一致拒绝的测试 |

### Tampering 篡改

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-T1 |
| STRIDE | Tampering |
| 场景 | zip 条目携带绝对路径、`..` 段、禁带目录/文件（vendor、install.sql、.env、.phar/.so），解包时逃逸出目标目录或带入可执行/敏感内容 |
| 攻击者/前置条件 | 恶意包作者；部署方安装了该包 |
| 受影响资产/边界 | 插件运行目录及一切可写路径；供应链→文件存储边界 |
| #109 编号 | 无直接对应（解包路径安全在 #109 无对应条目，由 3k S4/M-03 承接） |
| 3k 高危编号 | S4（M-03） |
| 现有防护 | 逐条白名单检查 `server/plugin/sandadmin/src/Module/Package/PackageArchive.php:169-196`；解包逐条流式写不 extractTo `PackageArchive.php:110-166`；unpack 二次复检 `PackageArchive.php:139-141` |
| 缺口 | 现状缺口：名单比较大小写敏感（`.ENV`、`Vendor` 变体可绕过，1d/3k S4 已指）；解包无条目数/总大小/压缩比上限（见 PKG-D1）；验签/inspect/unpack 在同一 zip 路径上多次打开，存在 TOCTOU 窗口（验签后包文件被替换，3k S6③已指，需隔离工作目录先拷后验）。规模化后新增缺口：包体积增大后流式上限缺失的代价放大 |
| 归属 | 1.0（M-03 SafeFs + HR1-c 隔离目录） |
| 验证/门禁 | SafeFs 负向用例清单（见 file-upload.md SafeFs 需求输入）；大小写变体拒绝用例；TOCTOU 隔离目录的测试 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-T2 |
| STRIDE | Tampering |
| 场景 | 已装插件目录被网页通道或其他写面篡改/替换，账本与文件不一致；或利用降级安装把含已知漏洞的旧版装回 |
| 攻击者/前置条件 | 有文件系统写权限或后台写通道的低权限攻击者 |
| 受影响资产/边界 | 插件运行目录、插件账本；内核→插件域边界 |
| #109 编号 | E2、M3 |
| 3k 高危编号 | S6（HR1/M-05）降级拒绝部分 |
| 现有防护 | 安装闸拒绝覆盖已存在目录与同版本「升级」`server/plugin/sandadmin/src/Module/Package/PackageExecutor.php:305-321`；kernel_api 区间与数据库匹配检查 `PackageExecutor.php:322-328`；依赖插件版本区间检查 `PackageExecutor.php:329-342`；卸载后契约收集复跑 `PackageExecutor.php:104-109` |
| 缺口 | 现状缺口：无拒绝降级（版本回退安装）的显式闸（1d:137 已指）；无运行目录完整性巡检（装后文件被改无感知）；网页通道的账本写（`PackageOps.php:485` apply）与 CLI 执行器是两条路径，一致性靠契约收集兜底而非统一执行面。规模化后新增缺口：多实例部署时插件目录与账本的分布式一致性没有机制 |
| 归属 | 1.0（拒绝降级归 HR1-c；完整性巡检归 1.1） |
| 验证/门禁 | 降级安装被拒的测试；契约冲突门禁失败用例（Q3） |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-T3 |
| STRIDE | Tampering |
| 场景 | 迁移脚本被篡改或恶意编写：插件 migrations 内的 SQL 直接改写内核表、删数据、加后门账号 |
| 攻击者/前置条件 | 恶意包作者 |
| 受影响资产/边界 | 数据库全量；插件域→数据库边界 |
| #109 编号 | M5、E2 |
| 3k 高危编号 | R8（M-22）执行器缺失部分 |
| 现有防护 | 包内禁带 install.sql/update.sql/uninstall.sql `server/plugin/sandadmin/src/Module/Package/PackageArchive.php:19`；迁移走声明式序列+内核执行器的设计（`.agents/skills/sandadmin1x-plugin/references/packaging.md:22,28`） |
| 缺口 | 现状缺口：迁移执行器未实现（3k R8：设计完整、代码为零），含 migrations 的包能 PASS 但表不存在；反过来若执行器缺审签与内容约束，恶意 SQL 将以内核权限执行——声明式迁移的字段级约束（只允许哪些 DDL 形态）未定稿。规模化后新增缺口：大表在线变更通道（M5）未实现前，恶意或劣质迁移可锁表拖垮库 |
| 归属 | 1.0（M-22 拒收闸先行，执行器随 B4/N-c） |
| 验证/门禁 | 执行器未实现前安装器拒收带 migrations 包的测试；声明式迁移 schema 校验用例 |

### Repudiation 抵赖

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-R1 |
| STRIDE | Repudiation |
| 场景 | 安装/升级/卸载动作事后无法证明谁发起、谁批准、用了哪个包；或签名动作本身无双人复核记录 |
| 攻击者/前置条件 | 恶意或被追责的管理员、CI 操作人 |
| 受影响资产/边界 | 生命周期账本、审计行 |
| #109 编号 | X2、O1 |
| 3k 高危编号 | 无直接对应（S7 审计防篡改为中危，非原子高危项） |
| 现有防护 | 生命周期账本含 requested_by/request_id/executor_id `server/plugin/sandadmin/src/Module/Package/PackageOps.php:431-444`；journal 记录操作序列 `PackageJournal`；签名动作双人复核与审计规范 `server/docs/plugin-signing-keys.md:32-44` |
| 缺口 | 现状缺口：网页登记通道的 actor 依赖未接通的生产鉴权（见 PKG-E1），requested_by 的可信度随身份链缺口打折；部署方加公钥、轮换、吊销的审计载体未实现（plugin-signing-keys.md:68-70）；审计防篡改 1.0 只靠库账号权限（3k S7）。规模化后新增缺口：多操作方协作时缺少签发-批准分离的强制 |
| 归属 | 1.0（随审计 X2 与 HR1 白名单审计一起收口） |
| 验证/门禁 | 高危动作审计行完整性契约测试；审计表 INSERT/SELECT-only 库账号检查 |

### Information Disclosure 信息泄露

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-I1 |
| STRIDE | Information Disclosure |
| 场景 | 安装/验签失败时错误输出回显敏感值（DSN、路径内密钥、口令）；CLI 报错把连接串或环境内容打出来 |
| 攻击者/前置条件 | 能看到 CLI/网页报错输出的人 |
| 受影响资产/边界 | 密钥材料、连接串；内核→操作者终端边界 |
| #109 编号 | X3、O1 |
| 3k 高危编号 | S5（M-04）——1d M2 DSN 回显即本类实例 |
| 现有防护 | 规范：密钥不进日志不进仓 `server/docs/plugin-signing-keys.md:36-38`；SensitiveString 统一脱敏（#121，**PR 未合并，不计入 main 已落地**） |
| 缺口 | 现状缺口：main 无统一脱敏器 enforcement，CLI 与 HTTP 输出的脱敏靠各处自觉（3k S5 缺口①）；主密钥轮换周期未定。规模化后新增缺口：无直接对应——脱敏缺失在首期即是高危，不随规模变化 |
| 归属 | 1.0（M-04，依赖 #121 合并） |
| 验证/门禁 | CLI/HTTP 输出对 DSN/口令类 fixture 零命中的回归测试；日志脱敏器统一入口静态检查 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-I2 |
| STRIDE | Information Disclosure |
| 场景 | 恶意插件安装后读环境变量、配置、内存中的密钥材料与令牌，经出网通道外泄 |
| 攻击者/前置条件 | 已装恶意插件 |
| 受影响资产/边界 | 全部密钥与数据；插件域→出网边界 |
| #109 编号 | X3、E2 |
| 3k 高危编号 | S6（HR1/M-05） |
| 现有防护 | 无运行期防护——这是「插件等于完全信任」的必然推论；唯一防线在准入（PKG-S1/PKG-T1）与统一出网（#117，**PR 未合并**） |
| 缺口 | 现状缺口：出网未收口，插件可直连任意地址外泄数据；插件依赖审计（SBOM 扫描拒装）未实现（packaging.md:62-65 为设计）。规模化后新增缺口：插件数量增多后供应链扫盲与已装插件每日复扫（packaging.md:65）缺失的暴露面线性放大 |
| 归属 | 1.0（出网客户端 + 安装闸依赖审计） |
| 验证/门禁 | 出网统一入口静态门禁（禁直连）；SBOM High/Critical 拒装测试 |

### Denial of Service 拒绝服务

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-D1 |
| STRIDE | Denial of Service |
| 场景 | zip bomb：高压缩比或海量条目在解包时耗尽磁盘/内存/inode；超大包在验签读全文（`file_get_contents` 整读）时耗尽内存 |
| 攻击者/前置条件 | 恶意包作者或能投递包的人 |
| 受影响资产/边界 | 文件存储、进程内存；供应链→文件存储边界 |
| #109 编号 | A8、P6 |
| 3k 高危编号 | S4（M-03）zip bomb 上限部分 |
| 现有防护 | 无条目数/总大小/压缩比上限（1d:117 已指）；验签整读文件 `server/plugin/sandadmin/src/Module/Package/PackageSignature.php:62` |
| 缺口 | 现状缺口：三条上限全缺；验签与哈希均为整读字节流，大文件内存峰值无界。规模化后新增缺口：多并发安装/批量升级时内存放大倍数上升 |
| 归属 | 1.0（M-03 SafeFs 统一上限） |
| 验证/门禁 | 超限条目数/总大小/压缩比的拒绝用例；大文件流式验签的内存上限断言 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-D2 |
| STRIDE | Denial of Service |
| 场景 | 并发或中断的安装/升级/卸载留下半成品：暂存目录、备份目录、账本状态分叉，后续操作被锁死或行为不可预知；插件装坏导致内核启动失败（全站不可用） |
| 攻击者/前置条件 | 失控操作或恶意插件 |
| 受影响资产/边界 | 插件运行目录、账本可用性 |
| #109 编号 | M3、E2 |
| 3k 高危编号 | 无直接对应（R8 覆盖迁移侧） |
| 现有防护 | journal 中断恢复 `server/plugin/sandadmin/src/Module/Package/PackageExecutor.php:141-209`；失败原地回滚 `PackageExecutor.php:290-296,351-372`；生命周期并发占用检查 `PackageOps.php:371` |
| 缺口 | 现状缺口：插件代码缺陷或恶意构造可使内核启动即 fatal——无插件隔离的必然面，缓解只有安装前验收（packaging.md 第 8 节隔离环境安装验收为流程要求，非自动化门禁）；连接预算随插件命名连接重算（D2/E2）是评审动作不是自动闸。规模化后新增缺口：多实例滚动中插件版本不一致窗口的行为未定 |
| 归属 | 1.0（安装验收流程进门禁）；多实例一致性 1.1 |
| 验证/门禁 | 隔离环境安装验收清单（packaging.md:78-86）执行记录；坏插件启动失败的恢复 runbook |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-D3 |
| STRIDE | Denial of Service |
| 场景 | 网页上传通道把上传包整读入内存再 JSON 解析：`PackageController::upload` 用 `file_get_contents($upload->getPathname())` 将整个上传文件读成字符串（`server/plugin/sandadmin/src/Http/PackageController.php:53`），`PackageOps::upload` 随后对字节串 `json_decode` 并查 catalog（`server/plugin/sandadmin/src/Module/Package/PackageOps.php:214-227`）——单个大上传即占数倍文件体积的内存（原始字节串 + JSON 解析产物），并发上传内存按倍数放大，可打垮进程 |
| 攻击者/前置条件 | 任何能通过 guard 的调用方；身份链未接通时攻击面评估见 PKG-E1 |
| 受影响资产/边界 | PHP 进程内存、宿主可用性；公网客户端→内核边界 |
| #109 编号 | A8、P6、T1 |
| 3k 高危编号 | R5（HR7/M-17）。说明：M-03/SafeFs 承接的是文件系统统一上限与写入面收口，本条威胁的主要高危面是上传整读、内存放大与并发资源耗尽/背压，归 R5 |
| 现有防护 | Workerman 层 `max_package_size` 全局包大小上限：`server/config/server.php:25-26` 设为 `StorageConfig::DEFAULT_MAX_BYTES`+1MiB（100MiB 本地上传默认 + multipart 框架余量），超限请求在连接层被拒——这是已有边界，但它是全局通用上限而非上传端点专属闸，100MiB 量级对内存放大而言仍然过大；`rejectUpload` 的内容检查在整读之后，挡不住读取本身 |
| 缺口 | 现状缺口：没有插件上传端点专属的更小上限（100MiB 全局上限对元数据登记通道过于宽松）；`file_get_contents` 之前无 `$upload->getSize()` 或流式预校验，超限字节已进入内存才发现；仍 `file_get_contents()` 整读进字符串、仍整串 `json_decode`，内存峰值随文件体积倍数放大；无并发上传闸——并发中等上传即可耗尽进程内存。规模化后新增缺口：并发放大倍数随实例与管理员数量上升 |
| 归属 | 1.0（M-03 统一上限收口：应用层显式大小上限+超限即拒+流式/分片读取改造） |
| 验证/门禁 | 超限上传（如大于上限 1 字节）返回 4xx 且进程内存无峰的契约测试；并发上传压测的内存上限断言 |

### Elevation of Privilege 提权

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-E1 |
| STRIDE | Elevation of Privilege |
| 场景 | 网页安装/升级/卸载通道被非超管或被盗会话调用：通道本身的鉴权依赖生产身份链，而生产身份链在 main 未接通 |
| 攻击者/前置条件 | 低权限账号或未认证调用方 |
| 受影响资产/边界 | 网页登记通道；公网客户端→内核边界 |
| #109 编号 | X1、E2 |
| 3k 高危编号 | S1（HR4-a/M-06）、S2（HR4-b/M-07） |
| 现有防护 | guard 有实质检查：`$actor->userId <= 0` 返 401、`!$actor->isSuper` 返 403「只有超级管理员能安装和升级」（`server/plugin/sandadmin/src/Module/Package/PackageOps.php` guard，约 355-362 行）；并发占用检查（同文件约 371 行）；`PackageGate::opsEnabled()` 双条件 `PackageGate.php:42-49`；设计：仅平台后台超管+sudo+内网+默认关闭（packaging.md:50-55） |
| 缺口 | 现状缺口：**超管判定代码已存在，但输入可信度不足**——guard 信任的 `OrgActor` 从哪来取决于身份链，而生产 PrincipalProvider 恒 null（`server/plugin/sandadmin/src/Http/BizKernel.php:88-93` 哨兵外即 `UnavailablePrincipalProvider`），生产身份链未接通时 isSuper 断言的输入无法被证明真实，通道在真实生产身份下如何收口无法用 main 证据证明；五个硬条件中的 sudo 二次验证与内网限制（网络层）两条未实现。规模化后新增缺口：无额外，首期即高危 |
| 归属 | 1.0（依赖 HR4-a 身份链落地后通道才可开） |
| 验证/门禁 | 未认证/非超管/无 sudo 调用 install/upgrade/uninstall/upload 一律 401/403 的契约测试 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-E2 |
| STRIDE | Elevation of Privilege |
| 场景 | 生产判定被环境变量放宽：`SAND_COMPILED=0` 或未设置时按非编译处理，配合 `SAND_PACKAGE_OPS=1` 打开网页通道；`--allow-unsigned` 口子在误判环境下进入生产 |
| 攻击者/前置条件 | 能影响部署环境变量或利用漏配的人 |
| 受影响资产/边界 | 编译版闸本身；CI/供应链→内核边界 |
| #109 编号 | 无直接对应（构建/部署完整性在 #109 无对应条目，3k S6②与 S9 已覆盖） |
| 3k 高危编号 | S6（HR1/M-05）②生产判定点 |
| 现有防护 | `PackageGate::production()` 对 `APP_ENV=production` 短路 `server/plugin/sandadmin/src/Module/Package/PackageGate.php:22-27`；`PackageExecutor::isLocked` 另要求开发构建标记文件存在 `PackageExecutor.php:391-394` |
| 缺口 | 现状缺口：判定点不止一处（`PackageGate` 读环境变量 vs `isLocked` 读标记文件），`APP_ENV` 不设或错设时 `SAND_COMPILED` 成为唯一防线而它是纯环境变量——6f HR1-b 要求「生产判定只认构建期标记文件，任何环境变量都放宽不了，全仓只留一个判定点」，该收口未做。注：3k 复核确认 main 在 `APP_ENV=production` 时不可被环境变量绕过，问题在 production 未显式设置的场景。规模化后新增缺口：无额外 |
| 归属 | 1.0（HR1-b） |
| 验证/门禁 | 反向测试：各种环境变量组合下生产制品的安装面恒关闭；全仓判定点唯一性的静态检查 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | PKG-E3 |
| STRIDE | Elevation of Privilege |
| 场景 | 恶意或劣质插件借「完全信任」面在内核内持久化：改写自身以外的内核文件、加计划任务、改契约生成物，越过卸载清理存活 |
| 攻击者/前置条件 | 已装恶意插件 |
| 受影响资产/边界 | 内核全部；插件域内部 |
| #109 编号 | E2、X2 |
| 3k 高危编号 | S6（HR1/M-05） |
| 现有防护 | 卸载残留清理 `server/plugin/sandadmin/src/Infra/Plugin/PluginResidue.php`（suspend）；卸载数据处理策略 `PackageExecutor.php:67-133`；契约收集与冲突检查（Q3/E2 设计） |
| 缺口 | 现状缺口：无插件行为审计（插件以内核身份写的审计行无法区分）；卸载后残留巡检只覆盖登记扩展，不覆盖插件私自写的文件/表/计划任务——这是完全信任模型的固有残余风险，必须靠准入与审计压低而不是根除。规模化后新增缺口：插件生态扩大后「插件版本拒启用清单」（packaging.md:65）缺失会使已知恶意版本继续运行 |
| 归属 | 1.0 部分（拒启用清单与依赖复扫）；残余风险接受——接受人=技术总监，期间补偿=准入签名+安装验收+审计，**接受期限=至 1.1 版本规划评审（2027 年上半年，首个多实例需求出现前）**，复审触发=首例供应链事件、首个恶意插件情报，二者任一先到即提前复审 |
| 验证/门禁 | 插件版本拒启用清单命中即拒启用的测试；插件每日依赖复扫任务存在性检查 |

## 八、规模化后新增缺口汇总（跨条目）

- 多实例部署下插件目录、账本、契约生成物的实例间一致性无机制
  （PKG-T2/PKG-D2）；首期单实例可接受，扩到多实例前必须先答。
- 多渠道多密钥的密钥轮换/吊销运转载体缺失（PKG-S1）。
- 插件数量增多后依赖复扫与拒启用清单成为刚需（PKG-I2/PKG-E3）。
这些均为「留了接口、以后能补」类，前提是 HR1-a 信任根按 kid+白名单
+吊销的结构定稿——若信任根结构定错，全量重签重发的代价不可逆。

## 九、供 HR1-a 信任根定稿的输入清单

本文作为 11a 之后 HR1-a（信任根定稿）的输入，以下要点必须被覆盖，
来源：`server/docs/plugin-signing-keys.md` 全文、3k S6、6f M-05 与
上文各条目：

1. 官方公钥内嵌内核发行包、随内核制品受签名保护，后台界面无修改
   入口（PKG-INV-6）；
2. 部署方白名单：CLI 唯一加入通道、加入记审计（操作人/时间/kid/
   指纹）；
3. kid：签名侧车 JSON 信封带 kid，验签按 kid 选钥，多密钥并存；
4. 轮换：新旧公钥并存窗口、窗口期内任一受信公钥可验、轮换全程
   审计；
5. 吊销：吊销列表随内核更新下发、按 kid 生效、命中即拒、疑似
   泄露立即吊销+安全公告+重签；
6. 验签与解包 TOCTOU：先拷入隔离工作目录再验再解（PKG-T1）；
7. 安装闸：验签+来源证明+SHA-256+kernel_api 区间+数据库匹配+
   依赖满足+SBOM 漏洞扫描+前端依赖白名单（packaging.md 第 6 节）；
8. 拒绝降级与反向依赖缺失（PKG-T2）；
9. 迁移执行器与声明式迁移约束（PKG-T3），执行器未实现前拒收
   含 migrations 的包；
10. SBOM/provenance：CI tag 触发构建、个人电脑打的包不发布、安装
    闸校验来源证明；
11. 审计：验签结果如实落账（PKG-INV-5）、加公钥/轮换/吊销/安装
    动作全链路审计；
12. 生产判定点唯一、只认构建期标记（PKG-E2）。
