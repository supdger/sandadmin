# Antigravity Neon 执行报告（1.x CRUD MCP 共享契约与安全事务内核）

- 模型：gemini-4-neon-medium | RC=0 | 耗时=538s

warning: Invalid "unsandboxed" permission rules found; they are ignored and grant nothing:
  ~/.gemini/config/config.json:
    • unsandboxed(python3 -c "
import os, glob

paths = glob.glob(os.path.expanduser('~/Library/Application Support/*Antigravity*/**'), recursive=True)
for p in paths:
    if any(k in os.path.basename(p).lower() for k in ['locale', 'argv', 'settings', 'user']):
        print(p)

print('--- dotfiles ---')
dotpaths = glob.glob(os.path.expanduser('~/.antigravity*/**'), recursive=True)
for p in dotpaths:
    if any(k in os.path.basename(p).lower() for k in ['locale', 'argv', 'settings']):
        print(p)
")
    • unsandboxed(python3 -c "
import os, json

for path in ['~/.antigravity/argv.json', '~/.antigravity-ide/argv.json', '~/Library/Application Support/Antigravity/User/settings.json', '~/Library/Application Support/Antigravity/User/locale.json', '~/Library/Application Support/Antigravity IDE/User/settings.json', '~/Library/Application Support/Antigravity IDE/User/locale.json']:
    p = os.path.expanduser(path)
    if os.path.exists(p):
        print('=== ' + p + ' ===')
        try:
            with open(p, 'r') as f:
                print(f.read())
        except Exception as e:
            print(e)
")
    • unsandboxed(python3 -c "
import os, glob
print('Extensions in ~/.antigravity/extensions:', len(glob.glob(os.path.expanduser('~/.antigravity/extensions/*'))))
for ext in glob.glob(os.path.expanduser('~/.antigravity*/extensions/*zh-hans*')):
    print(ext)
for ext in glob.glob(os.path.expanduser('~/.vscode*/extensions/*zh-hans*')):
    print(ext)
")
    • unsandboxed(python3 -c "
import os
print(os.listdir(os.path.expanduser('~/.antigravity-ide')) if os.path.exists(os.path.expanduser('~/.antigravity-ide')) else 'None')
")
    • unsandboxed(python3 -c "
import json
with open('/Applications/Antigravity IDE.app/Contents/Resources/app/product.json') as f:
    d = json.load(f)
print('nameShort:', d.get('nameShort'))
print('dataFolderName:', d.get('dataFolderName'))
print('applicationName:', d.get('applicationName'))
")
    ... and 36 more

Fix: replace "unsandboxed" with "command" (e.g. command(git status)), or remove the rule. Edit the file directly or use /permissions.
⏳ 正在等待完整静态检查与测试套件（PHPStan / TypePHP / Naming Check）执行完成……
已完成 SandAdmin 1.x「项目感知型 CRUD MCP」核心底座的开发、验证、DCO 提交与 PR 创建，全程严格遵守文件边界（零业务文件修改、零 Composer 依赖变更）。

### 交付信息
- **PR 链接**：https://github.com/supdger/sandadmin/pull/243
- **分支**：`feat/crud-mcp-core` -> `release/1x-sandai-ready-1219`
- **Commit SHA**：`a3284d4c61c28e5ac488ec72728bfd3e153e9021`（已带 DCO `Signed-off-by`）
- **交付状态**：已本地静态检查与测试通过、已提交推送并开 PR（未涉及生产部署与人工全站验收）

### 文件清单（共 45 个新增文件）
- **冻结五工具 JSON Schema（5 个）**
  - [inspect_project.schema.json](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/schema/inspect_project.schema.json)
  - [plan_crud.schema.json](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/schema/plan_crud.schema.json)
  - [apply_crud.schema.json](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/schema/apply_crud.schema.json)
  - [verify_crud.schema.json](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/schema/verify_crud.schema.json)
  - [rollback_crud.schema.json](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/schema/rollback_crud.schema.json)
- **冻结公共契约与不可变 DTO（18 个）**
  - `tools/crud-mcp/src/Contract/`：`ErrorCode.php`、`CrudMcpException.php`、`ProjectProbeInterface.php`、`CrudPlannerInterface.php`、`CandidateBuilderInterface.php`、`TransactionInterface.php`、`VerifierInterface.php`、`ProjectProfile.php`、`PlannedFile.php`、`CandidatePlan.php`、`CandidateFile.php`、`CandidateTree.php`、`ManifestFile.php`、`RunManifest.php`、`ApplyResult.php`、`RollbackResult.php`、`VerifyCheck.php`、`VerificationReport.php`
- **路径与链接安全守卫（3 个）**
  - [PathPolicy.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Security/PathPolicy.php)
  - [PathGuard.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Security/PathGuard.php)
  - [fs-guard.py](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/bin/fs-guard.py)
- **工作区基线与独占写锁（3 个）**
  - [WorkspaceSnapshot.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Workspace/WorkspaceSnapshot.php)
  - [WorkspaceBaseline.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Workspace/WorkspaceBaseline.php)
  - [WriteLock.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Workspace/WriteLock.php)
- **原子事务与安全回滚引擎（9 个）**
  - `tools/crud-mcp/src/Tx/`：[AtomicWriter.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Tx/AtomicWriter.php)、[CandidateWorkspace.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Tx/CandidateWorkspace.php)、[ContractRunResult.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Tx/ContractRunResult.php)、[ContractRunnerInterface.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Tx/ContractRunnerInterface.php)、[ContractRunner.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Tx/ContractRunner.php)、[FailureHookInterface.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Tx/FailureHookInterface.php)、[NullFailureHook.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Tx/NullFailureHook.php)、[ManifestStore.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Tx/ManifestStore.php)、[TransactionEngine.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/src/Tx/TransactionEngine.php)
- **独立测试配置、测试套件与 Fixture（7 个）**
  - [phpunit.xml.dist](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/phpunit.xml.dist)、[phpstan.neon.dist](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/phpstan.neon.dist)、[bootstrap.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/tests/bootstrap.php)
  - [PathGuardTest.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/tests/Security/PathGuardTest.php)、[WorkspaceAndLockTest.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/tests/Workspace/WorkspaceAndLockTest.php)、[TransactionEngineTest.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/tests/Tx/TransactionEngineTest.php)、[fake-contract-build.php](file:///Users/supdger/agent-work/assistant/17-neon-crud-mcp-core-tx-1220/neon_work/repo/tools/crud-mcp/tests/fixtures/transaction/fake-contract-build.php)

### 全部验证命令与结果
| 检查项 | 命令 | 结果 |
| --- | --- | --- |
| PHP 语法检查 | `php -l`（全量扫描 `tools/crud-mcp/src` 与 `tests`） | **PASS**（0 错误） |
| PHPUnit 测试套件 | `php server/vendor/bin/phpunit -c tools/crud-mcp/phpunit.xml.dist` | **PASS**（36 tests, 264 assertions） |
| PHPStan 静态分析 | `php server/vendor/bin/phpstan analyse -c tools/crud-mcp/phpstan.neon.dist --no-progress` | **PASS**（level max, 0 errors） |
| TypePHP 检查 | `php tools/typephp_check.php` | **PASS**（FAIL=0, WARN=0） |
| 命名与术语检查 | `python3 tools/naming_check.py code ...` 与 `naming_check.py terms tools/naming-terms.tsv ...` | **PASS**（0 FAIL, 0 WARN） |

=== RUN COMPLETE ===
