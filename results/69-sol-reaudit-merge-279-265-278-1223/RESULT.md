# PR #279/#265/#278 Sol 终审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

### PR #279 `ba7537d` 未通过

- **P1 · 字段 ID 与墓碑历史仍可被跳过。** `server/app/Mcp/Contract/ContractRegistry.php:59–89` 已强制单份契约预检，但允许传入的基线覆盖已登记历史，冷启动也允许无历史基线注册。`server/app/Mcp/Contract/BlueprintValidator.php:309–329` 仅识别两个字段互换。最低验收是使用权威的最新发布基线，拒绝缺失或过期历史、墓碑 ID 复用和多字段身份轮换。
- **P1 · 敏感字段保护可跨版本降级。** `server/app/Mcp/Contract/BlueprintValidator.php:637–652、1042–1081、1131–1147、1251–1286` 已对词典命中的凭据强制 `secret_never`，也会从引用字段推导指标敏感性。但演进只对比 ID 与名称，字段分类仍依赖可修改的元数据。最低验收是按权威字段来源分类，确保同一已发布 ID 在改名或移除注释后仍保持 `secret_never`，并拒绝指标引用该字段。
- **P1 · 双库标识符和指标数值边界有缺口。** `server/app/Mcp/Contract/BlueprintValidator.php:70–79、737–773` 已校验主键策略与类型组合，但正则接受末尾换行，63 字节上限仍可被突破。`:1238–1244` 与 `server/app/Mcp/Contract/FixedMetricBlueprint.php:93–101` 还会把越界浮点贡献上限转成负数。最低验收是严格匹配完整标识符，并覆盖 63/64 字节、末尾换行及整数溢出边界。
- **P1 · PHPUnit 和 CI 未收录新增测试。** 两个测试类在 `server/tests/Unit/Mcp/Contract/`，而 `server/plugin/sandadmin/phpunit.xml.dist:9–18` 只扫描插件内测试。快慢门禁均使用该配置，见 `.github/workflows/merge-gates.yml:129–130` 和 `.github/workflows/merge-gates-slow.yml:191–192`。最低验收是同一候选 SHA 的 PHPUnit 清单和门禁日志均证实两个类实际执行。

### PR #265 `802ecf5` 未通过

- **P1 · 目录与安装闸的兼容范围不一致。** `docs/contracts/catalog.schema.json:410–424、493–498` 允许缺少内核 API 上限，并接受比较器形式的依赖范围。实际 `server/plugin/sandadmin/src/Module/Package/PluginPackageManifest.php:59–71、88–101、125–135` 要求同主版本的上下限及 `min,max` 闭区间。只读 PHP 对照已确认目录正例被宿主解析器拒绝。最低验收是同一发行条目与包清单在两个入口对兼容边界得出一致结论。
- **P1 · 版本无环组合仍可能无法安装。** `tests/catalog/lib/CatalogValidator.php:526–575、617–645` 已拦截纯版本依赖环，但求解未纳入数据库驱动和退役状态。正例 `tests/catalog/fixtures/valid/market-multi-plugin.json:185–202、290–308` 中，双库插件唯一匹配的依赖版本仅支持 PostgreSQL。最低验收是每个声称支持的目标库都有可新装、满足全部约束的无环组合。
- **P1 · 三类工件的来源校验仍有缺口。** `tests/catalog/lib/CatalogValidator.php:286–396` 已把 ZIP、签名和 SBOM 锁到 `github.com` 的 Release 路径，目录自报主机已被封住。但 `docs/contracts/catalog.schema.json:245、322` 仍允许路径点段，校验器只比对原始路径，签名公钥 ID 也仅与目录自报列表比对（`CatalogValidator.php:130–136、309–315`）。最低验收是三类工件均拒绝非规范路径，签名公钥 ID 由独立内核信任根确认。
- 规范化重名和表前缀相等或包含冲突已有拦截。正式目录及现有夹具在只读内存验证中 **28/28** 达到既有预期。正式目录为空，本轮没有真实资产的下载、验签或安装证据。

### PR #278 `ed4ffa4` 未通过

- **P1 · 用户和角色写权限仍可越级。** `server/plugin/sandadmin/src/Http/OrgController.php:43–108、205–231、314–324` 只核验动作权限。`server/plugin/sandadmin/src/Module/Org/UserService.php:130–138、441–449、480–533、794–805、893–916` 缺少目标权限和超管约束，最后一名超管的检查也未与写入串行化。`server/plugin/sandadmin/src/Module/Org/RoleService.php:179–230、243、346–410` 的替换、复制、数据范围及权限保存仍有越级缺口。最低验收是在写事务内核对目标当前与拟授权限和数据范围，对高危写强制二次确认，并验证并发下始终保留有效超管。
- **P1 · 登录日志仍可确认被遮罩账号。** `server/plugin/sandadmin/src/Module/Audit/AuditLogQueryService.php:41–44、58–68、276–284` 用原始账号过滤列表并计算 `total`，返回时才遮罩。最低验收是对普通日志读取者，账号隐藏部分的差异无法改变返回结果或计数。
- **P1 · 菜单移动与删除仍可能留下孤儿。** `server/plugin/sandadmin/src/Module/Menu/MenuService.php:162–186、217–260、290–323` 已拦截分组嵌套及自移，但删前查空、创建时查父节点及移动版本检查仍在锁外。最低验收是增、移、删共用事务锁，锁后重验版本和树约束，并在 PostgreSQL 与 MySQL 双连接测试中覆盖两种提交顺序。
- **与主干的语义缺口。** #273 的 7 个共改文件均可三方文本合并。本批 PR 两两无同路径改动。#275 的内置只读审计员未获新增的两类日志权限，且现有种子不会更新该角色，该角色也不可通过管理入口编辑。见主干 `server/plugin/sandadmin/src/Module/Auth/AdminInitializer.php:163–168、221–264`，候选 `server/plugin/sandadmin/src/Http/LogController.php:24–52` 与 `server/plugin/sandadmin/src/Module/Org/RoleService.php:498–503`。最低验收是明确该角色的日志权限，并覆盖新装和存量实例。

基线为 `origin/main` `a4ab14b`。三张候选的 `git diff --check` 及 65 个 PHP 文件的语法检查通过。远程 CI 作业记录未取得，本轮未运行 PHPUnit 或双库集成测试。`./repo` 工作树保持干净，未执行提交、合并或部署。

模型记录：主 Agent 为 `gpt-6.2-sol / high / openai`。`audit_pr279`、`audit_pr265`、`audit_pr278` 均请求继承模型并使用 `high`。`audit_pr279` 和 `audit_pr278` 的实际记录均为 `gpt-6.2-sol / high / openai`，`audit_pr265` 的实际配置未独立证实。
=== RUN COMPLETE ===
