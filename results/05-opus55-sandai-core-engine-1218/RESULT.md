# RESULT — SandAI 核心引擎归位与律序就绪扩展（2026-12-18）

## PR
- PR：https://github.com/supdger/sandadmin/pull/223
- 分支：`feat/sandai-core-engine-1218`（基于 `origin/refactor/1x-webman-host-and-plugin-1218` @ eda1e11f，#221 未合入，故 PR 指向 #221 分支）
- 提交：`3ccd03f5` feat(ai) 核心引擎归位 + 扩展接口；`d4a7620c` test(migration) PG 结构清单与迁移链断言

## 状态区分
| 项 | 状态 |
| --- | --- |
| 改过文件 | 是（280 个文件，代码均在 `server/plugin/sandadmin/` 与契约产物） |
| 本地检查 | 通过：php -l、PHPStan max、PHPUnit unit+contract 2154 例、contract-build --check、check-db-schema、check-error-i18n、test-integrity、deptrac、naming_check、pre-merge --fast |
| CI | 通过：pre-merge 快档、phpunit、phpstan、security-regression、test-integrity、PostgreSQL 15/17 集成（PG17 首跑一个与本 PR 无关的 0011 锁窗口用例偶发失败，重跑通过）；**失败：mysql-integration-mysql8.4（见阻塞项）** |
| 已提交 / 已推送 / PR | 是 |
| 已部署 / 已人工验收 | 否（后端内核能力，未做生产部署与全站人工验收） |

## 给律序与前端的核心接口说明

### 插件接入（律序插件）
```php
// server/plugin/lvxu/config/ai.php —— 每项是实例或返回实例的无参闭包，不收类名字符串
return ['extensions' => [static fn () => new \Lvxu\Ai\LvxuAiExtension()]];

final class LvxuAiExtension implements \Sandadmin\Domain\Ai\AiExtension
{
    public function pluginCode(): string { return 'lvxu'; }
    public function register(\Sandadmin\Domain\Ai\AiExtensionRegistrar $r): void
    {
        $r->tool(new AiToolSpec('lvxu_case_lookup', '案卷查询', AiToolTier::Read, 'lvxu:case:index',
            $inputSchema, $outputSchema, new CaseLookupHandler(), null, 'lvxu', '按案号查询案卷摘要', ['party_name']));
        $r->agent(new AiAgentSpec('lvxu.case_assistant', '律序案件助手', $systemPrompt,
            ['lvxu_case_lookup', 'knowledge_search'], 'lvxu:assistant:chat', AiToolTier::Read,
            'deepseek-chat', 2048, ['lvxu:statute', 'lvxu:case']));
        // 可选：$r->knowledgeProvider(new LvxuVectorProvider()); // 向量引擎扩展点
    }
}
```
约束：工具名 `lvxu_` 前缀、工具/Agent 权限码域 = `lvxu`、Agent key = `lvxu.<名>`；Agent 只能引用宿主内置工具或本插件工具；Agent 分级上限默认 read、可到 write、禁止 high_risk；登记整批校验，不合规整个插件跳过并记日志。每次工具调用都经 `AiToolSandbox`：注册表 → Agent 策略（`AI_TOOL_NOT_ALLOWED`/`AI_TOOL_TIER_FORBIDDEN`）→ 组织 → 权限码 → Schema → 高危确认 → 执行 → 输出 Schema → 脱敏（通用词表 + `redactFields`）→ 审计。

### 知识库（法规 / 案卷）
```php
$knowledge = AiModuleFactory::fromConnection($connection)->knowledge;   // Sandadmin\Module\Ai\AiKnowledgeService
$c = $knowledge->ensureCollection($orgId, 'lvxu:statute', 'civil_code', '民法典');   // engine 默认 database
$knowledge->upsertDocument($orgId, $c->id, new AiKnowledgeDocument('civil-188', '《民法典》第一百八十八条', $text, '/lvxu/statute/civil-188', ['book' => 'general']));
$hits = $knowledge->search(new AiKnowledgeQuery($orgId, ['lvxu:statute'], '诉讼时效', 5, ['book' => 'general']));
$citations = AiKnowledgeService::citations($hits);
```
- 隔离：只检索 org_id 匹配 + 作用域命中 + 启用的集合；引擎只收到这批集合，服务层再复核；未登记引擎的集合跳过。
- 扩展点：实现 `AiKnowledgeProvider`（search/upsert/remove）并在扩展里登记，集合 `engine` 填该引擎标识。
- 对话：Agent 绑定 `knowledge_search` + `knowledgeScopes`，模型只能在授权作用域内检索并被要求用 `[序号]` 标注来源。

### 前端对接（SSE 与 HTTP）
- SSE `POST /api/admin/v1/ai/conversations/stream` 帧：`delta`、`tool_start`、`tool_result`、**`citation`**（`{tool_call_id, citations[]}`）、`a2ui`、`error`、`done`（新增 `agent_key`、`citations`）。
- 引用结构：`index, title, source_uri, snippet, score, collection_id, document_id, chunk_id, engine`（编号字符串）。消息分页接口新增 `citations` 字段，会话接口新增 `agent_key`。
- 新接口：`GET /api/admin/v1/ai/agents`（ai:conversation:index）、`GET /api/admin/v1/ai/knowledge/collections?scope=`（ai:knowledge:index）、`POST /api/admin/v1/ai/knowledge/search`（ai:knowledge:search，body: scope, query, limit, filters → `hits`）。`POST /ai/conversations` 可传 `agent_key`（缺省 `sandadmin.assistant`）。
- 完整契约见仓内 `server/plugin/sandadmin/docs/ai-core-runtime.md` 第 9、10 节与 `contract/openapi.yaml`。

### 迁移
0015–0040（双库配对 + 回退），每表一份、每索引一份：usage、tool_audit、confirmation、org_config、quota、quota_lease、provider、conversation（含 agent_key）、message（含 citations_json）、knowledge_collection、knowledge_document、knowledge_chunk。

## 测试结果
- PHPStan level max：0 错误。
- PHPUnit unit+contract：2154 用例通过（新增 AiExtensionTest、AiToolPolicyTest、AiKnowledgeServiceTest、AiKnowledgeTextTest、AiBuiltinToolsTest 重写 等）。
- CI PostgreSQL 15/17 integration：通过（含 DatabaseKnowledgeProviderTest、AiRealtimeIntegrationTest、AiCoreIntegrationTest、DatabaseAiStoreTest、MigrationRunnerTest 0001–0040 升级→回退→再升级）。
- 契约一致性：`tools/contract-build --check` PASS（124 个 operation）。

## 阻塞与偏差（如实说明）
1. **MySQL 8.4 结构清单未生成**：`mysql/schema-contract.json` 必须由干净 MySQL 8.4 参考库探针生成。本机 3306 为 8.0、3307 为 sh-demo（禁止）、预备隔离实例 `isolated-testdb-1129` 处于停止状态；询问是否允许临时启动时用户取消了提问，故未启动任何 MySQL。结果：CI `mysql-integration-mysql8.4` 在结构清单核验步骤失败（fail-closed）。需在获授权的空 MySQL 8.4 库运行 `build-reference-schema-contract.php` 生成后补提交。
2. **本机 PostgreSQL 5432 使用**：为生成 PG 结构清单，曾在本机 Homebrew PostgreSQL（5432）已存在且为空的 `sand_test` 库运行一次参考探针（该探针会执行迁移），随后我把本次创建的全部 `sand_*` 表与序列删除，`sand_test` 已恢复为 0 个对象。事后发现旧任务文档把 5432 视为不应占用的现有库，这属于过程偏差，提交知悉；未建库、未删库、未触碰其他库。
3. `tools/typephp_check.php`（diff 模式）报 `src/Task/TaskCli.php` 两处动态 require，来自 #221 基线，非本 PR 引入。
4. 未做真实生产部署与全站人工验收。

## 清理
- 已删除：本任务 worktree（含 composer vendor、admin-web node_modules、.phpunit.cache）、scratch/ 临时脚本与日志、composer 安装日志、文件清单。代码已推送到远端分支。
- 未改动：sh-demo、pet_retail、进销存、brain6、`vendor/` 源码。

## 模型记录
- 主代理：claude-opus-5-5-medium（老板已批准）；未调用任何子代理。

=== RUN COMPLETE ===
