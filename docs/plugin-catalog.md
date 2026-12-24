# SandAdmin 1.x 插件市场目录与发行元数据规范

本文是根目录 `catalog.json` 的人读规范；机器可读结构以
`docs/contracts/catalog.schema.json` 为准。两者冲突时先修文档或 schema，不允许以
实现代码覆盖契约。

本规范对齐 N00 冻结的插件全生命周期、`manifest.json`、内核 API 分级、数据库兼容
声明与供应链签名要求。目录只提供**可核验的发行元数据**；读取目录、展示市场页面、
下载或读取说明文档本身不得产生安装、迁移、注册或执行副作用。

## 1. 正式目录红线

正式 `catalog.json` 只登记同时满足以下条件的真实资产：

1. 插件独立仓库中已有不可变 release tag；
2. zip 资产真实存在、可下载、字节数与 SHA-256 可复核；
3. zip 外有真实分离签名，签名算法为 Ed25519，并带可审计的公钥标识；
4. 下载地址只指向契约锁定的规范 GitHub Release 来源；
5. 条目已写明数据库支持范围、最低版本、内核 API 兼容范围、依赖与不兼容提示；
6. 发行包符合 N00 的 `manifest.json`、非空 `composer.lock`、非空 CycloneDX SBOM
   与标准 zip 布局要求。

禁止写入虚构版本号、编造下载地址、编造或占位 SHA-256、占位签名、示例域名、
`TODO` 或任何“以后再补”的元数据。当前仓库正式目录的 `plugins` 为空数组 `[]`；
带条目的合法样例和边界样例只放在 `tests/catalog/fixtures/` 中。

空目录不是“市场不存在”，而是“当前没有满足全部上架核验条件的条目”。市场页面应
把空目录展示为“暂无可安装插件”，不得把测试夹具、历史条目或未核验资产混入正式
目录。

## 2. 顶层结构

`catalog.json` 顶层固定包含：

| 字段 | 含义 |
| --- | --- |
| `schema_version` | 目录 schema 版本，当前固定 `1.0.0` |
| `contract.status` | N00 冻结状态，当前固定 `frozen_n00` |
| `contract.catalog_format` | 目录格式标识，当前固定 `sandadmin.plugin-catalog/1` |
| `contract.kernel_api_version` | 本目录对齐的内核 API 版本 |
| `contract.manifest_contract_version` | 对齐的插件 `manifest.json` 契约版本 |
| `contract.updated_time` / `revision` | 目录修订时间与单调递增修订号 |
| `distribution.trusted_sources` | 首期固定且只能登记一条规范 GitHub Release 来源；该校验值由契约硬编码锁定，不作为可变信任输入 |
| `distribution.signature` | 签名要求、算法、分离签名规则与可信公钥标识集合 |
| `database_policy` | 支持的驱动全集与宿主最低版本：PostgreSQL 15+、MySQL 8.4+ |
| `retirement_policy` | deprecated/retired 语义与数据保护承诺 |
| `plugins` | 市场条目列表；没有合格资产时必须是空数组 |

目录修订号只能递增。删除条目、改摘要、改签名、改下载地址或改兼容声明都属于新发
目录修订；不能静默改写已被客户实例看到过的同一修订。

## 3. 插件条目必备字段

每个插件条目固定包含：

| 字段 | 规则 |
| --- | --- |
| `slug` | 小写连字符插件标识，与 `manifest.json` 的 app 一致，如 `sand-ai` |
| `display_name` | 普通管理员看得懂的显示名 |
| `summary` | 简短用途说明，不夸大、不写营销口号 |
| `license` | 当前正式市场固定 `MIT` |
| `publisher.name` | 发布方名称 |
| `publisher.repository` | `owner/repo` 形态的权威独立仓库 |
| `lifecycle` | `active`、`deprecated` 或 `retired` |
| `retirement` | 非 active 时必填，写明原因、已安装用户提示和迁移建议 |
| `versions` | 非空版本列表，同一插件内版本号不得重复 |

`slug` 不得命中 N00 保留字：`system`、`host`、`sandadmin`、`sand-admin`、`core`、
`kernel`、`plugin`、`plugins`、`default`、`pgsql`、`mysql`、`public`、`admin`、
`api`、`setup`、`health`、`auth`、`mcp`、`security`、`lifecycle`，也不得以保留字
组合规避检查。跨插件不得共用规范化后的 slug、词干、表前缀、路由前缀、权限域、
MCP 工具前缀或错误码前缀。

## 4. 版本与发行资产字段

每个版本条目固定包含：

| 字段 | 规则 |
| --- | --- |
| `version` | `x.y.z` 语义化版本（不带预发布或构建后缀）；必须与包内 `manifest.json` 的版本一致 |
| `release_tag` | 不可变 release tag；不得复用 tag 发布不同资产 |
| `release_time` | 真实发布时间 |
| `artifact.file_name` | 精确 zip 资产文件名 |
| `artifact.download_url` | 规范 GitHub Release 下载地址；客户端不得改写成任意地址 |
| `artifact.sha256` | zip 的 64 位小写十六进制 SHA-256 |
| `artifact.size_bytes` | zip 真实字节数 |
| `artifact.signature` | 分离签名元数据，含算法、公钥标识、`.sig` 或 `.asc` 签名地址和签名文件摘要 |
| `artifact.sbom` | 可选但推荐的外部 SBOM 元数据；包内 SBOM 仍是必带物 |
| `kernel_api.min` / `kernel_api.max` | 与 `manifest.json` 相同口径；`min` 必填，`max` 仅在有真实不兼容上限时填写；有 `max` 时 `min ≤ max` 且不跨主版本 |
| `database_requirements` | 按 `pgsql`/`mysql` 分别声明最低版本和扩展要求 |
| `unsupported_database_notices` | 对不支持的驱动提供可直接展示的大白话说明 |
| `requires` | 可选插件依赖，形态为 `{ "插件slug": "min,max" }` 闭区间或单下限 `"min"`；`min ≤ max` 且不跨主版本，无依赖时省略 |
| `notes` | 真实发行说明摘要，不写占位文字 |

目录中的下载地址、文件名、tag、摘要、字节数和签名字段必须彼此一致。服务端使用
仓库、tag、资产名推导并校验地址，不接受浏览器提交或覆盖下载地址。

## 5. 签名与可信来源

供应链规则继承 N00：先验签再解包；验签失败、签名元数据缺失、来源不可信或摘要
不一致时一律拒绝，不给“跳过验签”的界面入口。

- 签名算法固定 Ed25519；`.sig` 或 `.asc` 签名文件与 zip 分离发布。
- `key_id` 只标识内核编译进信任根的公钥；公钥本身不通过市场目录下发。
- 目录可登记多个可信 key id 以支持轮换；已吊销 key id 不得再用于新条目。
- 可信来源当前固定为插件独立仓库的规范 GitHub Release：主机只能是 `github.com`，
  使用 HTTPS 默认 443 端口（URL 不写显式端口），路径必须是
  `/{owner}/{repo}/releases/download/{tag}/{file}`。zip、`.sig`/`.asc` 分离签名和
  外部 SBOM 共用同一套可信源校验。三类路径都必须是未编码的规范路径：不得含
  `.` / `..` 点段、空段、反斜杠、百分号编码或 `%2e` 等穿越变体。后续新增来源
  必须先扩展 schema、测试与审计规则，再登记条目。
- `distribution.trusted_sources` 在首期只能登记上述规范 GitHub Release 模板；
  它是供核验器比对的一致性强声明，不是可信主机白名单输入。核验器必须把可信主机、
  端口和路径模板硬编码在校验逻辑中，绝不从待校验目录原文读取信任列表。
- 所有 URL 必须是 HTTPS，不能带用户凭据、查询串或片段；不得使用短链接、跳转页、
  对象存储临时签名地址或客户端可控镜像地址。schema 与核验器必须双层拦截非规范化路径。

## 6. 数据库兼容与用户提示

N00 的数据库底线是 PostgreSQL 15+ 与 MySQL 8.4 LTS+。插件默认应尽量支持双库；
确实只支持一种数据库时，必须在 `database_requirements` 中如实只声明该驱动。

`unsupported_database_notices` 是必填对象：

- 双库插件可以是空对象 `{}`，因为没有不支持的受支持驱动；
- 仅 PostgreSQL 插件必须提供 `mysql` 文案；
- 仅 MySQL 插件必须提供 `pgsql` 文案；
- 不允许给已声明支持的驱动写“不支持”提示；
- 文案必须说明原因和下一步建议，普通管理员能直接读懂，不得只写错误码。

例如，宿主运行在 MySQL 8.4，而市场插件只支持 PostgreSQL 时，市场页面应直接展示
类似意思：这个插件需要使用 PostgreSQL 15 或更高版本，当前 MySQL 环境不能安装；
请先准备 PostgreSQL，或选择明确支持 MySQL 的版本/插件。页面可以同时保留技术细
节供排查，但第一行必须是这种可执行建议。

数据库版本比较按 `database_requirements.<driver>.min_version` 与宿主实际版本执行；
扩展要求分 `required` 与 `optional`。缺少必需扩展时也应给出同样的原因与处理建
议，不得只报冷错误码。

## 7. 内核 API 与依赖兼容

- `kernel_api.min` 必须来自插件真实使用到的 stable contract / controlled service
  API，不得为了扩大可装范围随意降低。
- `kernel_api.max` 仅在真实不兼容边界出现时填写，必须与包内 `manifest.json` 一致；填写时 `min ≤ max` 且不跨主版本，
  不得为了形式随意填写未核验的上限。
- 插件只能依赖 N00 `kernel-api-surface.json` 中的 `stable_contract` 与
  `controlled_service`；目录审查时发现依赖内部实现类或直查宿主原始表，禁止上架。
- `requires` 只声明真实插件依赖，区间只能写宿主 manifest 同款 `min,max` 闭区间或单下限 `min`；
  `min ≤ max` 且不跨主版本。无依赖必须省略该字段，不写空对象。
- 依赖求解必须按 `pgsql` 与 `mysql` 分别验证：每个声明支持的数据库上都要存在一套
  未退役、可新装、满足版本与数据库约束的无环版本组合；retired 条目只作历史元数据，
  不能作为新装依赖候选。
- 安装闸需要同时检查内核 API、数据库、依赖、SBOM 漏洞结果、签名和来源证明。

## 8. 历史目录条目升级兼容策略

0.x/早期目录中的 `app`、`repository`、`title`、`about`、`author`、`versions[].tag`、
`versions[].asset`、`versions[].sha256`、`host_min` 等字段属于旧格式。升级规则是：

1. 可以把旧条目作为**历史线索**离线核对，不得把旧条目直接视为 1.x 合格条目；
2. `app` 映射为 `slug`，`title` 映射为 `display_name`，`host_min` 不自动映射为
   `kernel_api.min`，必须回到插件 `manifest.json` 与真实 API 使用面重新确认；
3. 旧条目没有分离签名、可信 URL、数据库要求、SBOM 或用户提示时，不得补写猜测值；
4. 只有重新下载真实 release 资产并核验摘要、签名、包内清单与 SBOM 后，才能重新
   上架为 1.x `active` 条目；
5. 无法完成核验但确有历史安装的资产，只能在外部迁移材料或测试夹具中保留记录，
   不进入正式 `plugins` 列表；
6. 已安装实例不受正式目录清空影响：宿主不得因为目录不再登记某插件就删除插件
   数据、迁移账本、权限授权或审计历史。

旧目录读取器遇到不认识的新字段时应忽略并提示升级；1.x 读取器遇到旧 schema 时
必须 fail-closed，不得静默按新格式解释。迁移工具可以生成“待核验草案”，但草案
必须放在仓外或测试夹具中，不能提交为正式目录。

## 9. deprecated 与 retired 语义

`deprecated` 表示仍允许已经了解风险的管理员安装或继续使用，但不再推荐新装。条
目必须写明弃用原因、替代方案和至少一个次版本周期的支持口径。

`retired` 表示停止对新安装开放，只保留元数据用于识别历史安装、升级决策与迁移
指引。 retired 条目不得出现在“可安装”列表；宿主可在“已安装/历史”区域展示原
因和建议。其历史版本只核验自身 `kernel_api` 闭区间格式，不要求覆盖当前目录对齐的
内核 API 版本。

两种状态都必须遵守：

- 不强制删除业务数据，不自动清理表、文件、权限或审计记录；
- 不阻断宿主启动、登录和基础管理；
- 已安装用户看到的原因说明必须是人话，包含影响、是否还能用、建议下一步；
- 重新激活 retired 插件等同重新上架，必须重新完成签名、来源、数据库与安装验收。

## 10. 正式上架核验清单

每个新条目上架前逐项核对，证据随发行流程归档：

- [ ] release 来自插件独立仓库的已提交修订与不可变 tag；
- [ ] zip、签名、可选外部 SBOM 的下载地址全部是规范 GitHub Release 地址；
- [ ] 重新下载后的 zip SHA-256、字节数与目录一致；
- [ ] 分离签名使用 Ed25519 验签通过，`key_id` 属于内核信任根且未吊销；
- [ ] 包内 `manifest.json`、非空 `composer.lock`、非空 SBOM、LICENSE 与标准目录
      布局符合 N00；
- [ ] manifest 版本、slug、数据库声明、内核 API 范围、依赖与目录条目一致；
- [ ] 数据库最低版本不低于 PostgreSQL 15 / MySQL 8.4，扩展要求真实；
- [ ] 不支持的数据库有直接可展示的中文原因和建议；
- [ ] 依赖插件在目录中可解析且版本范围有匹配条目；每个声明支持的数据库都有未退役、可新装的无环组合，无循环依赖、自身依赖或表前缀包含冲突；
- [ ] deprecated/retired 语义、用户提示与数据保护承诺完整；
- [ ] 隔离宿主完成真实安装、核心业务、真实旧版本升级与卸载边界验收；目录证据
      只证明发行身份，不替代安装验收；
- [ ] `php tests/catalog/run.php` 通过，`git status` 无测试残留。

## 11. 测试边界

`tests/catalog/run.php` 是唯一一键校验入口，负责：

- 用 schema 和语义规则校验根目录正式 `catalog.json`；
- 扫描正式目录中的占位符、示例域名、假摘要和 `TODO`；
- 校验合法夹具：双库插件、仅 PostgreSQL 插件、合法多跳依赖链和已退役历史条目；
- 精准拦截非法夹具：缺摘要/签名元数据、非 HTTPS、目录自报新来源、非规范 GitHub
  Release 端口或路径、工件 URL 点段/空段/编码穿越、非内核信任根公钥、不可信
  zip/签名/SBOM 来源、非法数据库声明、缺少不兼容提示、保留词 slug 或保留别名、
  规范化重名、表前缀包含冲突、无匹配依赖版本、单库缺依赖、仅剩退役依赖与多插件依赖环；
- 不写临时文件，测试结束后无残留。
