# 上传与文件威胁模型

范围： `/api/admin/v1/files` 上传、读取、删除、下载、清理链路；本机
文件存储与对象键管理；PackageOps 解包等一切写文件系统行为的公共
需求（SafeFs，M-03）。分段上传设计资料
（`/Users/supdger/agent-work/grokbot/review-1117-r3/分段上传方案-1119.md`）
为只读参考，其能力尚未落地。共同口径见 `README.md`。

## 一、非目标

- 不实现 SafeFs——本文只给出它作为后续 12i 设计输入的需求清单。
- 不分析对象存储驱动的实现细节（S1 驱动抽象为设计已定但未落地，
  main 只有本机驱动）。
- 不分析前端上传组件的行为。

## 二、攻击者画像

| 攻击者 | 能力 | 目标 |
| --- | --- | --- |
| 外部未认证攻击者 | 直接打文件端点 | 未授权写入/读取/删除 |
| 已登录低权限用户 | 合法调用文件接口 | 越权读/删他人文件、上传恶意内容 |
| 恶意包作者（供应链） | 借 PackageOps 解包路径写文件 | zip slip 逃逸、炸弹耗资源 |
| 服务器同机低权进程 | 能写部分目录 | 软链陷阱诱导内核误删/误写 |

## 三、信任边界图

```mermaid
flowchart LR
    subgraph 公网客户端
        browser[浏览器/调用方]
    end
    subgraph 内核[Webman 内核]
        ctl[FileController]
        up[UploadService 限长+嗅探+双白名单]
        fs[LocalFileStorage Flysystem Local]
        safe[SafeFs 公共文件操作层 未实现]
    end
    subgraph 存储[文件存储域]
        tmp[php 临时流 php://temp]
        root[存储根 runtime/files web 根外]
        pkg[插件暂存/备份目录]
    end
    subgraph 数据[数据库]
        meta[(sand_system_file 元数据)]
        idem[(幂等记录)]
    end
    browser -->|multipart 上传| ctl
    ctl --> up
    up -->|限长流式复制| tmp
    up -->|随机键写入| fs
    fs --> root
    up --> meta
    up --> idem
    pkg -.解包/删除/移动 应统一走 SafeFs.-> safe
```

## 四、资产清单

| 资产 | 所有者 | 机密性 | 完整性 | 可用性 | 存放位置 | 泄露后果 | 篡改后果 | 不可用后果 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 用户上传文件内容 | 内核 | 中-高（含业务附件） | 高 | 中 | 存储根 `runtime/files`（web 根外） | 业务数据外泄 | 内容被替换、传播恶意文件 | 业务附件不可用 |
| 文件元数据 sand_system_file | 内核 | 中 | 高 | 高 | 主库 | 文件名/归属泄露 | 元数据与对象错位 | 无法寻址文件 |
| 存储对象键（随机 32 hex） | 内核 | 中（不可猜是防护之一） | 高 | 中 | 元数据行 | 键被猜到可配合其他缺口直读 | 键错乱指向错误对象 | 找不到对象 |
| 存储根与插件目录的目录结构 | 内核 | 低 | 极高 | 高 | 文件系统 | 低 | 误删/误写可致内核失陷或数据丢失 | 服务不可用 |
| 安装包字节（purpose=package） | 内核 | 中 | 高 | 低 | 同一存储根 | 未发行包泄露 | 装错包 | 无法安装 |

## 五、安全不变量清单

| 编号 | 不变量 | 违反后果 | 检验形式 | 检验位置/用例 | 现状 |
| --- | --- | --- | --- | --- | --- |
| FILE-INV-1 | 上传内容按上限限长流式复制，超限即停，不整读入内存 | 大文件耗尽内存/磁盘 | 测试 | `server/src/Application/File/BoundedCopier.php:13-40`；`UploadService.php:61-64` | main 已落地 |
| FILE-INV-2 | 类型双白名单：finfo 内容嗅探 MIME + 扩展名白名单，两者都过才收 | 伪装类型上传 webshell/恶意文件 | 测试 | `UploadService.php:66-74`；`server/src/Infra/File/FinfoMimeSniffer.php` | main 已落地 |
| FILE-INV-3 | 对象键随机生成、原始文件名只进元数据；存储根在 web 根外；禁符号链接 | 路径猜测直读、链接穿越、web 根直接执行 | 测试 + 配置检查 | `server/src/Infra/File/LocalFileStorage.php:22` KEY_PATTERN、`:38-49` realpath+DISALLOW_LINKS；`server/config/file.php` root 在 runtime | main 已落地 |
| FILE-INV-4 | 下载强制附件形态输出，文件名做 ASCII 回退+编码，媒体类型不符白名单即 octet-stream | 存储型 XSS/内容嗅探执行 | 测试 | `server/app/controller/FileController.php:246-259` | main 已落地 |
| FILE-INV-5 | 元数据未落库时回收已写对象，不留孤儿；孤儿由清理任务兜底 | 存储泄漏放大磁盘占用 | 测试 | `UploadService.php:120-127` deleteQuietly、`179-186` | main 已落地 |
| FILE-INV-6 | 一切文件系统写/删/移操作：realpath 后必须落在约定根内、lstat 不跟随链接、原子写/改名 | 软链陷阱误删误写（1d M3 事故形态） | 测试 + 静态门禁（设计） | SafeFs 未实现——见第八节需求输入 | 未实现（12i 设计输入） |
| FILE-INV-7 | 文件接口鉴权失败即拒，无身份不放行 | 未认证读写删 | 测试 | `server/src/Domain/File/UnavailableFileActorProvider.php` 恒 null；`FileRuntime.php:68-69` | main 已落地（fail-closed 占位；生产认证未接通，见 FILE-E1） |
| FILE-INV-8 | 幂等：同键同内容重放返回原结果，同键不同内容拒绝 | 重复上传/重复删除产生不一致 | 测试 | `UploadService.php:137-177` | main 已落地 |

## 六、STRIDE 逐项分析

### Spoofing 仿冒

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | FILE-S1 |
| STRIDE | Spoofing |
| 场景 | 未认证或盗用他人身份调用文件接口；或用伪造身份字段冒充上传人 |
| 攻击者/前置条件 | 外部攻击者、被盗会话 |
| 受影响资产/边界 | 全部文件资产；公网客户端→内核边界 |
| #109 编号 | X1 |
| 3k 高危编号 | S1（HR4-a/M-06） |
| 现有防护 | FileActorProvider 恒 null fail-closed（`server/src/Domain/File/UnavailableFileActorProvider.php`）；控制器注释明确身份底座未合入前默认拒绝（`server/app/controller/FileController.php:19-23`） |
| 缺口 | 现状缺口：FileRuntime 当前装配的是 `UnavailableFileActorProvider`/`UnavailableUsageAccess`（`server/src/Application/File/FileRuntime.php:68-69`），**生产认证未接通**—— fail-closed 保证安全但也意味着文件接口在 main 对真实用户不可用；接通依赖 runtime context（#114，**PR 未合并，不计入 main 已落地**）。uploaderId 由接缝注入而非客户端传参这一点需在接通后以测试锁死。规模化后新增缺口：无额外 |
| 归属 | 1.0（随 HR4-a/#114 接通） |
| 验证/门禁 | 未认证 401、他人文件 403 的契约测试；身份只从 RequestContext 取的静态门禁 |

### Tampering 篡改

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | FILE-T1 |
| STRIDE | Tampering |
| 场景 | 上传 webshell/恶意 HTML/伪装类型文件，后续经下载或预览执行；原始文件名注入路径字符或控制字符 |
| 攻击者/前置条件 | 已登录低权限用户 |
| 受影响资产/边界 | 存储内容、下载方浏览器；存储域→客户端边界 |
| #109 编号 | 无直接对应（内容类型/文件名校验属输入校验面，#109 无对应条目，由 3k S4/M-03 承接） |
| 3k 高危编号 | S4（M-03） |
| 现有防护 | 双白名单 `server/src/Application/File/UploadService.php:66-74`；文件名消毒 `server/src/Application/File/OriginalName.php`；存储键随机不落地原始名 `server/src/Infra/File/LocalFileStorage.php:113-122`；下载强制 attachment `server/app/controller/FileController.php:252-258` |
| 缺口 | 现状缺口：MIME/扩展名白名单的具体内容决定残留面（如 SVG、HTML 是否在内需复核 `StorageConfig` 默认值与业务需要）；图片类内容无重编码/净化的明确口径。规模化后新增缺口：文件量大后恶意内容扫面（杀毒/内容扫描）无机制 |
| 归属 | 1.0（白名单口径复核）；内容扫描=首期正式风险接受（确定不做）——接受人=技术总监，理由=首期私有部署+强制附件下载+双白名单已压住主要执行面，补偿控制=attachment 强制下载+随机存储键+文件名消毒，**接受期限=至 1.1 版本规划评审（2027 年上半年）**，复审触发=首例存储型 XSS/恶意内容事件、部署形态开放为公网多租户，任一先到即提前复审；届时若做，接入为存储侧增强、契约不变 |
| 验证/门禁 | 白名单外类型上传拒绝用例；SVG/HTML 类下载不内联渲染的测试 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | FILE-T2 |
| STRIDE | Tampering |
| 场景 | 删除/移动/解包路径被软链或竞态诱导：删除跟随软链误删根外目标（1d M3 的实际事故形态）；realpath 检查后路径被替换（TOCTOU） |
| 攻击者/前置条件 | 同机低权进程或能控制部分目录内容的攻击者 |
| 受影响资产/边界 | 整个文件系统可达面；存储域内部边界 |
| #109 编号 | 无直接对应（软链/TOCTOU 属文件系统安全面，#109 无对应条目，由 3k M-03 SafeFs 承接） |
| 3k 高危编号 | S4（M-03）——1d M3 即本类实例 |
| 现有防护 | 上传侧：Flysystem Local DISALLOW_LINKS（`LocalFileStorage.php:42-47`）；PackageOps 解包侧：逐条白名单（见 packageops-supply-chain.md PKG-T1）。**删除/移动侧无统一防护**——3k S4 缺口①原文：「上传侧防了软链，删除/卸载侧没写同一条不变量」 |
| 缺口 | 现状缺口：无公共 SafeFs，删除/移动/解包各处自行实现，lstat/realpath/根内约束没有一处收口；PackageArchive 名单大小写敏感、无 zip bomb 上限（见 packageops 文档）。规模化后新增缺口：多实例共享存储（NFS/对象存储）下 realpath 语义与链接语义变化，单机假设失效，需在扩展路径上重估 |
| 归属 | 1.0（M-03/12i，需求输入见第八节） |
| 验证/门禁 | SafeFs 负向用例清单全过；全仓文件删除/移动操作必须经 SafeFs 的静态门禁 |

### Repudiation 抵赖

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | FILE-R1 |
| STRIDE | Repudiation |
| 场景 | 上传/删除他人文件后无法追责；删除动作无审计或审计身份不可取信 |
| 攻击者/前置条件 | 恶意内部用户 |
| 受影响资产/边界 | 审计行；元数据 |
| #109 编号 | X2、O1 |
| 3k 高危编号 | 无直接对应 |
| 现有防护 | 元数据记 uploader_id（`UploadService.php:95`）；request_id 贯穿响应（`FileController.php:203-211`） |
| 缺口 | 现状缺口：文件操作是否进统一审计（X2 AuditSinkInterface）未找到证据；uploader_id 的可信度依赖身份链接通（FILE-S1）。规模化后新增缺口：无额外 |
| 归属 | 1.0（随 X2 审计落地补齐） |
| 验证/门禁 | 上传/删除动作审计行存在性与身份的契约测试 |

### Information Disclosure 信息泄露

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | FILE-I1 |
| STRIDE | Information Disclosure |
| 场景 | 越权读取/下载他人文件（IDOR）：直接遍历 file_id 或猜测存储键；列表接口返回不该看的行 |
| 攻击者/前置条件 | 已登录低权限用户 |
| 受影响资产/边界 | 文件内容与元数据 |
| #109 编号 | X1、D4 |
| 3k 高危编号 | S2（HR4-b/M-07） |
| 现有防护 | 下载经 usageAccess 校验接缝（`FileController.php:139-145` 传 `$runtime->usageAccess`），当前实现 `UnavailableUsageAccess` fail-closed（`FileRuntime.php:68`）；随机键不可猜（FILE-INV-3） |
| 缺口 | 现状缺口：可见性/用途授权规则（private 谁可读、usage_tracked 如何判定）依赖未接通的鉴权底座；data_scope 查询侧不过滤的同类问题在文件列表同样存在（3k S2）。file_id 形态若可枚举需复核（雪花 id 字符串，防猜依赖 D4 口径）。规模化后新增缺口：下载链接分享/过期签名 URL（S1 设计）未实现，外链传播无控制 |
| 归属 | 1.0（随 HR4-b 与 usageAccess 接通） |
| 验证/门禁 | IDOR 用例模板：他人 private 文件读/下载/删除全拒；列表不含他人行 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | FILE-I2 |
| STRIDE | Information Disclosure |
| 场景 | 错误响应/日志泄露存储绝对路径、配置或系统信息 |
| 攻击者/前置条件 | 能触发错误的调用方 |
| 受影响资产/边界 | 部署拓扑信息 |
| #109 编号 | O1 |
| 3k 高危编号 | S5（M-04） |
| 现有防护 | 错误信封统一为契约错误码+中文提示（`FileController.php:272-283`），异常细节走 error_log 不外显（`FileController.php:285-290`） |
| 缺口 | 现状缺口：error_log 未走统一脱敏器（M-04/#121 未合并）；`FileException::internal` 携带的上游异常 message 是否可能进响应需逐处复核。规模化后新增缺口：无额外 |
| 归属 | 1.0（M-04） |
| 验证/门禁 | 响应对路径/DSN fixture 零命中回归测试 |

### Denial of Service 拒绝服务

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | FILE-D1 |
| STRIDE | Denial of Service |
| 场景 | 超大上传/海量并发上传耗尽磁盘、inode、内存或连接；恶意构造 Content-Length 与实际不符的请求 |
| 攻击者/前置条件 | 外部攻击者（若认证接通前即暴露）或滥用的合法用户 |
| 受影响资产/边界 | 存储可用性、进程内存 |
| #109 编号 | A8、T1、P6 |
| 3k 高危编号 | R5（HR7/M-17） |
| 现有防护 | maxBytes 限长（`UploadService.php:61-64` + `BoundedCopier`）；webman 层上传大小限制（配置面，未复核） |
| 缺口 | 现状缺口：文件端点无限流（T1 全局限流未实现，3k R5：生产 API 无限流）；无每用户/全局存储配额，磁盘写满无闸；Content-Length 缺失时的实际长度只在复制过程中发现，超大请求体的连接占用无控制。规模化后新增缺口：多实例共享存储时配额计数需要共享存储而非本地统计 |
| 归属 | 拆分定案：(a) 限流与磁盘水位告警/上传前水位闸=1.0（限流随 HR7/M-17，水位闸随 M-03 统一上限）；(b) 每用户/组织存储配额=1.1（多租户公平性需求，单租户私有部署非刚需）——首期无配额按风险接受：接受人=技术总监，补偿控制=maxBytes 限长+限流+水位告警，**接受期限=至 1.1 版本规划评审（2027 年上半年）**，复审触发=磁盘写满事件、首个多租户部署，任一先到即提前复审 |
| 验证/门禁 | 超限请求 429 用例；磁盘水位告警规则（O4） |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | FILE-D2 |
| STRIDE | Denial of Service |
| 场景 | zip bomb 经 PackageOps 解包耗尽磁盘/内存/inode（与 packageops 文档 PKG-D1 同一威胁在文件域的投影） |
| 攻击者/前置条件 | 恶意包作者 |
| 受影响资产/边界 | 存储与进程可用性 |
| #109 编号 | A8 |
| 3k 高危编号 | S4（M-03） |
| 现有防护 | 无——条目数/总大小/压缩比上限均缺 |
| 缺口 | 现状缺口：三条上限全缺，见第八节 SafeFs 需求输入。规模化后新增缺口：无额外 |
| 归属 | 1.0（M-03） |
| 验证/门禁 | 三类超限拒绝用例 |

### Elevation of Privilege 提权

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | FILE-E1 |
| STRIDE | Elevation of Privilege |
| 场景 | 借文件写面把内容写进可执行/可解析位置（web 根、插件目录、配置目录），把存储写入能力升级为代码执行 |
| 攻击者/前置条件 | 已登录低权限用户或恶意包 |
| 受影响资产/边界 | 内核执行面；存储域→插件完全信任域边界 |
| #109 编号 | 无直接对应（写入面根外逃逸属文件系统安全面，#109 无对应条目，由 3k M-03 承接） |
| 3k 高危编号 | S4（M-03） |
| 现有防护 | 存储根 web 根外+随机键（FILE-INV-3）；上传只允许写存储根——写入面单一 |
| 缺口 | 现状缺口：SafeFs 缺位时，任何未来新增的「按指定路径写文件」需求（导出、移动、插件解包）都可能 reopen 本威胁；当前 FileRuntime 用 UnavailableFileActorProvider（生产认证未接通，如实说明：接口实际上对所有人关闭，风险被 fail-closed 压住，但接通之日即打开）。规模化后新增缺口：无额外 |
| 归属 | 1.0（M-03 统一写入面） |
| 验证/门禁 | 写入目标必须 realpath 落在登记根内的 SafeFs 用例；新增文件写入点必须过 SafeFs 的静态门禁 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | FILE-E2 |
| STRIDE | Elevation of Privilege |
| 场景 | visibility/usage 参数由客户端提交，若服务端不校验归属与权限即采信，调用方可把文件挂到他人业务对象上或提升可见性 |
| 攻击者/前置条件 | 已登录低权限用户 |
| 受影响资产/边界 | 元数据完整性、访问控制判定 |
| #109 编号 | X1 |
| 3k 高危编号 | S2（HR4-b/M-07） |
| 现有防护 | usage 登记进元数据同事务（`UploadService.php:98-119`）；usageAccess 授权接缝存在（未接通） |
| 缺口 | 现状缺口：客户端提交的 usage.subjectType/subjectId 是否校验「调用方有权引用该业务对象」未找到证据（FileRuntime 装配的 UsageAccess 为不可用占位）；visibility 提升的权限规则未找到证据。规模化后新增缺口：无额外 |
| 归属 | 1.0（随 HR4-b 接通时强制） |
| 验证/门禁 | 挂载他人对象的 usage 拒绝用例；visibility 提升需权限码的契约测试 |

## 七、现状缺口与规模化后新增缺口汇总

现状缺口（首期即存在）：

1. SafeFs 未实现，删除/移动/解包无统一防护（FILE-T2/FILE-E1/FILE-D2）；
2. 生产认证未接通，文件接口靠 fail-closed 占位（FILE-S1）；
3. 文件端点无限流无配额（FILE-D1）；
4. usage/visibility 归属校验未找到证据（FILE-E2）；
5. 文件操作审计未找到证据（FILE-R1）。

规模化后新增缺口（扩展路径上才出现）：

1. 多实例共享存储下 realpath/链接语义与配额计数机制失效，
   随 S1 对象存储驱动落地重估；
2. 文件量增大后的恶意内容扫描与外链签名 URL 控制。

以上均非「第一版未做=未来不能做」：SafeFs 抽象、usageAccess 接缝、
驱动抽象（S1）已留接口；但 SafeFs 若不在 12i 按本文需求一次做对，
存量写面逐个回改的代价随时间增大。

## 八、SafeFs（M-03）需求输入——供 12i 设计使用

以下条目是后续 12i（SafeFs 实现工作包）的设计输入，本文件**不实现**。
每条均对应至少一个负向用例：

1. 统一根目录约束：所有文件操作声明归属根（上传存储根、插件暂存
   根、备份根、导出根），realpath 之后必须落在登记根内，根外一律
   拒绝；
2. realpath/lstat 语义：存在性判断与类型判断用 lstat，不跟随符号
   链接；realpath 解析失败按拒绝处理；检查与使用之间的 TOCTOU
   用「先打开句柄再操作」或工作目录隔离消解；
3. 软链处理：目标路径任一级是符号链接即拒绝（含中间级），删除/
   移动永不跟随链接；
4. 大小写不敏感文件系统：名单比较与根内判定按大小写归一处理
   （macOS/Windows 开发环境与 Linux 生产语义对齐），`.ENV`、`Vendor`
   变体与正写同罪；
5. 原子写/改名：写入先落临时文件再 rename 落位；rename 跨设备
   失败时显式报错不静默降级为复制；
6. 逐条流式解压：zip 条目不整读入内存，逐条流式写出；
7. zip slip：条目含 `..` 段、绝对路径、驱动器盘符、反斜杠变体、
   编码绕过（双重编码、NUL 字节）一律拒绝；
8. zip bomb 三条上限：条目数上限、解压后总大小上限、压缩比上限，
   任一命中即拒并清理已写部分；
9. 禁带名单大小写归一：vendor/node_modules/install.sql 等禁带项
   的比较归一大小写与路径分隔符后进行；
10. 验签/inspect/extract 的 TOCTOU 隔离工作目录：包先拷入调用方
    独占的隔离目录，之后所有操作只针对隔离副本，原路径不再使用；
11. 失败清理：任何一步失败回收已写内容，不留半成品；清理本身
    失败要上报而不是吞掉；
12. 权限位/所有权：创建目录与文件的权限位显式（如目录 0700/0755、
    文件 0600/0640 按用途），不依赖 umask 巧合；
13. 并发安全：同一目标路径的并发操作有互斥或唯一名分配，两个
    进程同时写不互相截断；
14. 可测试负向用例清单：以上每条至少一个负向用例（应拒绝的输入
    确实被拒绝且无副作用），进模块测试套件；
15. 统一调用面：上传写入、PackageOps 解包/暂存/备份/卸载删除、
    导出文件、清理任务，全部经 SafeFs 同一调用面；静态门禁禁止
    绕过 SafeFs 直接调用 unlink/rmdir/rename/mkdir/file_put_contents
    于受管根内。
