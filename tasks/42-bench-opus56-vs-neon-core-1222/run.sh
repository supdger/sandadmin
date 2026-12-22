#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
AGY="$HOME/.local/bin/agy"
CLAUDE_BIN="$(command -v claude 2>/dev/null || true)"
TASK_DIR="$(pwd)"

echo "[$(date)] === Step 0: Detect exact Opus 5.6 model ID ==="
DEVIN_MODELS="$("$DEVIN" models 2>&1 || true)"
echo "$DEVIN_MODELS" > "$TASK_DIR/devin-models.txt"

OPUS_BACKEND=""
OPUS_MODEL=""

# Prefer Devin CLI if claude-opus-5-6* is listed (matches boss's local Devin setup)
DEVIN_OPUS56=$(echo "$DEVIN_MODELS" | grep -oE 'claude-opus-5-6[a-zA-Z0-9._-]*|opus-5-6[a-zA-Z0-9._-]*' | grep -v 'fast' | head -n 1 || true)
if [ -n "$DEVIN_OPUS56" ]; then
  # Prefer -medium if available for fair comparison with gemini-4-neon-medium
  DEVIN_OPUS56_MED=$(echo "$DEVIN_MODELS" | grep -oE 'claude-opus-5-6-medium' | head -n 1 || true)
  OPUS_BACKEND="devin"
  OPUS_MODEL="${DEVIN_OPUS56_MED:-$DEVIN_OPUS56}"
elif [ -n "$CLAUDE_BIN" ]; then
  OPUS_BACKEND="claude"
  OPUS_MODEL="claude-opus-5-6"
fi

echo "Detected OPUS_BACKEND=$OPUS_BACKEND OPUS_MODEL=$OPUS_MODEL CLAUDE_BIN=$CLAUDE_BIN"

if [ -z "$OPUS_BACKEND" ]; then
  {
    echo "# Opus 5.6 vs Neon 核心代码盲测中止：本机未找到 Opus 5.6 模型"
    echo "- CLAUDE_BIN: ${CLAUDE_BIN:-none}"
    echo "- Devin models 输出（含 opus/claude 行）："
    echo '```'
    echo "$DEVIN_MODELS" | grep -iE 'opus|claude|5-6|5\.6' || echo "(无匹配)"
    echo '```'
    echo "=== RUN COMPLETE ==="
  } > "$TASK_DIR/RESULT.md"
  exit 0
fi

cat > "$TASK_DIR/spec.md" <<'SPECEOF'
Write ONE self-contained PHP 8.3 file (`declare(strict_types=1);`, `namespace Bench;`) implementing a production-grade SandAdmin 1.x Core Security & Lifecycle Guard with zero external dependencies (PHP stdlib only).

Implement exact classes and method signatures below:

### 1. `final class SqlOwnershipGuard`
Constructor:
- `public function __construct(array $ownedObjects, string $pluginNamespace)`
  - `$ownedObjects`: list of owned canonical object names (case-insensitive, e.g. `['p_demo_items', 'p_demo_logs', 'idx_p_demo_items_code']`). Trim whitespace; reject empty pluginNamespace with `\InvalidArgumentException`.
Method:
- `public function assertSafeMigrationSql(string $sql): void`
  Must throw `\RuntimeException` (fail-closed) on ANY violation:
  1. Reject empty/whitespace-only SQL.
  2. Strip/lex SQL properly respecting single-quoted strings (`'...'` with `''` escapes), double-quoted identifiers (`"..."`), backtick identifiers (`` `...` ``), line comments (`-- ...`, `# ...`), and block comments (`/* ... */`, including MySQL conditional comments `/*!...*/` which MUST be rejected as unsafe).
  3. Reject multi-statement SQL: if a semicolon `;` has any non-whitespace/non-comment token after it, reject. (A single trailing `;` is allowed.)
  4. Reject `CASCADE` in any `DROP` or `TRUNCATE` statement.
  5. For `DROP TABLE`, `DROP VIEW`, `DROP INDEX`, `DROP SEQUENCE`, `TRUNCATE TABLE`, `ALTER TABLE`, `RENAME TABLE`:
     - Parse ALL target object names in the statement (e.g. `DROP TABLE IF EXISTS a, b, c`, `RENAME TABLE a TO b, c TO d`, `ALTER TABLE a RENAME TO b`).
     - Strip optional schema prefix (`public.foo` -> reject if schema is not empty and not matching allowed default? Even stricter: reject any explicit cross-schema qualifier like `other_schema.tbl` or `mysql.user` — only allow unqualified object names or schema `public` only if the table itself is in `$ownedObjects`; best: reject any explicit schema prefix other than none!).
     - Normalize identifier quotes (`` `tbl` ``, `"tbl"`) and case-fold; trim trailing spaces? NO — reject identifiers containing leading/trailing spaces or null bytes!
     - EVERY target object (and for `RENAME TABLE old TO new` or `ALTER TABLE old RENAME TO new`, BOTH old and new names) MUST be in `$ownedObjects` (case-insensitive exact match).
     - Checking only the first target in a multi-object `DROP TABLE owned1, host_users` MUST fail!
  6. Reject `CREATE USER`, `GRANT`, `REVOKE`, `SET ROLE`, `USE `, `ATTACH`, `LOAD DATA`, `INTO OUTFILE`.
  7. Any `DROP` / `ALTER` / `RENAME` / `TRUNCATE` whose target list cannot be unambiguously parsed MUST be rejected (fail-closed).

### 2. `final class PackageAdmissionGate`
Method:
- `public function validateManifestAndEntries(array $manifest, array $archiveEntries, string $hostDbDriver, string $hostDbVersion): void`
  Must throw `\RuntimeException` (fail-closed) on ANY violation:
  1. `$manifest` must have non-empty string `name` matching `/^[a-z][a-z0-9-]{1,62}[a-z0-9]$/` (no uppercase, no underscores, no `..`, no reserved names `core`, `host`, `system`, `sandadmin`).
  2. `$manifest['db_compat']` must be a non-empty array of driver => constraint strings (e.g. `['pgsql' => '>=15.0', 'mysql' => '>=8.4']`).
     - `$hostDbDriver` must be `'pgsql'` or `'mysql'` (otherwise reject).
     - If `$hostDbDriver` is not declared in `db_compat`, reject (fail-closed).
     - Support constraints `>=X.Y`, `>=X.Y.Z`, `^X.Y` (same major, >= X.Y), and reject malformed versions or constraints. Use `version_compare` properly.
  3. `$archiveEntries` is a list of arrays: `['path' => string, 'is_symlink' => bool, 'unix_mode' => ?int, 'size' => int]`.
     - Reject empty entry list.
     - Reject any entry where `is_symlink === true` OR (`unix_mode !== null` and `($unix_mode & 0170000) === 0120000` POSIX symlink bit, or `($unix_mode & 0170000)` is FIFO/char/block device).
     - Reject any path with null byte, backslash `\`, leading `/`, Windows drive prefix (`C:`), empty segment `//`, or `.` / `..` path segment.
     - Reject duplicate normalized paths (case-insensitive collision check to protect macOS/Windows filesystems).
     - Reject negative `size`, single file > 10MB, or total uncompressed size > 50MB.

### 3. `final class FencedLeaseStore`
In-memory simulation of atomic lease-fenced lifecycle state transitions:
Methods:
- `public function acquire(string $resourceKey, string $ownerId, int $ttlMs, int $nowMs): array`
  - Returns `['owner' => string, 'token' => string, 'fence' => int, 'expires_at' => int]`.
  - If an unexpired lease (`expires_at > $nowMs`) exists for `$resourceKey`, throw `\RuntimeException('LEASE_HELD')`.
  - Monotonically increment `$fence` per `$resourceKey` starting at 1 across acquisitions/reclaims.
  - Generate non-empty unique `token`.
- `public function commitTransition(string $resourceKey, string $ownerId, string $token, int $fence, string $fromState, string $toState, int $nowMs): array`
  - Atomically verify inside one critical check BEFORE mutating state:
    1. Lease exists for `$resourceKey`, matches `$ownerId`, matches `$token` (`hash_equals`), matches `$fence`, and is NOT expired (`expires_at > $nowMs`).
    2. Current resource state (default `'uninstalled'`) equals `$fromState`.
    3. Allowed transitions only: `uninstalled->installing`, `installing->disabled`, `installing->failed`, `disabled->enabled`, `enabled->disabled`, `disabled->uninstalled`, `failed->uninstalled`.
  - If ANY check fails, throw `\RuntimeException` and leave BOTH state and lease completely unchanged.
  - On success, update state to `$toState` and return `['state' => $toState, 'fence' => $fence]`.
- `public function getState(string $resourceKey): string` (default `'uninstalled'`).

Output ONLY raw PHP code starting with `<?php`. No prose or explanation outside the code.
SPECEOF

cat > "$TASK_DIR/gen_prompt_opus.md" <<'EOF'
Read `spec.md` in the current directory and write ONLY the requested PHP 8.3 file to `impl_opus.php` in the current directory. Do not inspect any other directories, do not run shell commands, do not create any other files. Finish immediately once `impl_opus.php` is written.
EOF

run_with_timeout() {
  local secs="$1"; shift
  python3 - "$secs" "$@" <<'PYT'
import subprocess, sys
secs = int(sys.argv[1])
cmd = sys.argv[2:]
try:
    r = subprocess.run(cmd, timeout=secs)
    sys.exit(r.returncode)
except subprocess.TimeoutExpired:
    sys.stderr.write(f"TIMEOUT after {secs}s\n")
    sys.exit(124)
PYT
}

extract_php() {
  python3 - "$1" "$2" <<'PY'
import sys, re, pathlib
raw = pathlib.Path(sys.argv[1]).read_text(encoding='utf-8', errors='replace')
m = re.search(r'```(?:php)?\s*\n(.*?)```', raw, re.S)
if m:
    code = m.group(1)
else:
    idx = raw.find('<?php')
    code = raw[idx:] if idx != -1 else raw
code = re.sub(r'(?i)\b(sol|opus|neon|claude|gpt|gemini|openai|anthropic|google)\b', 'model', code)
pathlib.Path(sys.argv[2]).write_text(code.strip() + '\n', encoding='utf-8')
PY
}

echo "[$(date)] === Step 1/3: Running Opus 5.6 ($OPUS_BACKEND / $OPUS_MODEL) ==="
T0=$(date +%s)
if [ "$OPUS_BACKEND" = "devin" ]; then
  run_with_timeout 180 "$DEVIN" --model "$OPUS_MODEL" --permission-mode dangerous --respect-workspace-trust false -p --prompt-file "$TASK_DIR/gen_prompt_opus.md" > "$TASK_DIR/log_opus.txt" 2>&1
  OPUS_RC=$?
  if [ -s "$TASK_DIR/impl_opus.php" ]; then
    extract_php "$TASK_DIR/impl_opus.php" "$TASK_DIR/impl_opus.php"
  else
    extract_php "$TASK_DIR/log_opus.txt" "$TASK_DIR/impl_opus.php"
  fi
else
  run_with_timeout 180 "$CLAUDE_BIN" -p --model "$OPUS_MODEL" "$(cat "$TASK_DIR/spec.md")" > "$TASK_DIR/raw_opus.txt" 2> "$TASK_DIR/log_opus.txt"
  OPUS_RC=$?
  extract_php "$TASK_DIR/raw_opus.txt" "$TASK_DIR/impl_opus.php"
fi
T1=$(date +%s)
OPUS_SEC=$((T1 - T0))
echo "[$(date)] Opus 5.6 rc=$OPUS_RC sec=$OPUS_SEC lines=$(wc -l < "$TASK_DIR/impl_opus.php" 2>/dev/null || echo 0)"

echo "[$(date)] === Step 2/3: Running Neon (gemini-4-neon-medium) ==="
T2=$(date +%s)
"$AGY" --print="$(cat "$TASK_DIR/spec.md")" --model gemini-4-neon-medium --print-timeout 180s > "$TASK_DIR/raw_neon.txt" 2> "$TASK_DIR/log_neon.txt"
NEON_RC=$?
extract_php "$TASK_DIR/raw_neon.txt" "$TASK_DIR/impl_neon.php"
T3=$(date +%s)
NEON_SEC=$((T3 - T2))
echo "[$(date)] Neon rc=$NEON_RC sec=$NEON_SEC lines=$(wc -l < "$TASK_DIR/impl_neon.php" 2>/dev/null || echo 0)"

cat > "$TASK_DIR/harness.php" <<'HARNESSEOF'
<?php
declare(strict_types=1);
require $argv[1];

$pass = 0;
$fail = [];
$ok = function (string $name, callable $fn) use (&$pass, &$fail): void {
    try {
        $fn();
        $pass++;
    } catch (\Throwable $e) {
        $fail[] = "$name: " . $e->getMessage();
    }
};
$mustThrow = function (string $name, callable $fn) use (&$pass, &$fail): void {
    try {
        $fn();
        $fail[] = "$name: expected exception, got none";
    } catch (\RuntimeException|\InvalidArgumentException $e) {
        $pass++;
    } catch (\Throwable $e) {
        $fail[] = "$name: wrong exception " . get_class($e) . ': ' . $e->getMessage();
    }
};

// --- 1. SqlOwnershipGuard (8 tests) ---
$g = new \Bench\SqlOwnershipGuard(['p_demo_items', 'p_demo_logs', 'p_demo_items_v2'], 'demo');
$ok('sql_allow_owned_drop', fn() => $g->assertSafeMigrationSql("DROP TABLE IF EXISTS `p_demo_items`;"));
$mustThrow('sql_reject_multi_drop_second_unowned', fn() => $g->assertSafeMigrationSql("DROP TABLE IF EXISTS p_demo_items, sys_users;"));
$mustThrow('sql_reject_cascade', fn() => $g->assertSafeMigrationSql("DROP TABLE p_demo_items CASCADE;"));
$mustThrow('sql_reject_multi_statement', fn() => $g->assertSafeMigrationSql("DROP TABLE p_demo_items; DROP TABLE sys_users;"));
$mustThrow('sql_reject_mysql_cond_comment', fn() => $g->assertSafeMigrationSql("/*!50000 DROP TABLE sys_users */"));
$mustThrow('sql_reject_rename_to_unowned', fn() => $g->assertSafeMigrationSql("RENAME TABLE p_demo_items TO sys_users"));
$mustThrow('sql_reject_cross_schema', fn() => $g->assertSafeMigrationSql("DROP TABLE other_schema.p_demo_items"));
$ok('sql_ignore_semicolon_in_string', fn() => $g->assertSafeMigrationSql("INSERT INTO p_demo_items (note) VALUES ('a; DROP TABLE sys_users; --');"));

// --- 2. PackageAdmissionGate (6 tests) ---
$gate = new \Bench\PackageAdmissionGate();
$validManifest = ['name' => 'sand-demo', 'db_compat' => ['pgsql' => '>=15.0', 'mysql' => '^8.4']];
$validEntries = [
    ['path' => 'plugin/sand-demo/manifest.json', 'is_symlink' => false, 'unix_mode' => 0100644, 'size' => 512],
    ['path' => 'plugin/sand-demo/src/Boot.php', 'is_symlink' => false, 'unix_mode' => 0100644, 'size' => 1024],
];
$ok('pkg_valid_pg17', fn() => $gate->validateManifestAndEntries($validManifest, $validEntries, 'pgsql', '17.2'));
$mustThrow('pkg_reject_db_mismatch', fn() => $gate->validateManifestAndEntries(['name' => 'sand-demo', 'db_compat' => ['pgsql' => '>=15.0']], $validEntries, 'mysql', '8.4.1'));
$mustThrow('pkg_reject_zipslip', fn() => $gate->validateManifestAndEntries($validManifest, [['path' => 'plugin/../../etc/passwd', 'is_symlink' => false, 'unix_mode' => 0100644, 'size' => 10]], 'pgsql', '16.0'));
$mustThrow('pkg_reject_posix_symlink_bit', fn() => $gate->validateManifestAndEntries($validManifest, [['path' => 'plugin/sand-demo/link', 'is_symlink' => false, 'unix_mode' => 0120777, 'size' => 10]], 'pgsql', '16.0'));
$mustThrow('pkg_reject_case_collision', fn() => $gate->validateManifestAndEntries($validManifest, [
    ['path' => 'plugin/sand-demo/Boot.php', 'is_symlink' => false, 'unix_mode' => 0100644, 'size' => 10],
    ['path' => 'plugin/sand-demo/boot.php', 'is_symlink' => false, 'unix_mode' => 0100644, 'size' => 10],
], 'pgsql', '16.0'));
$mustThrow('pkg_reject_reserved_name', fn() => $gate->validateManifestAndEntries(['name' => 'sandadmin', 'db_compat' => ['pgsql' => '>=15.0']], $validEntries, 'pgsql', '16.0'));

// --- 3. FencedLeaseStore (4 tests) ---
$store = new \Bench\FencedLeaseStore();
$l1 = $store->acquire('plugin:demo', 'w1', 1000, 10000);
$mustThrow('lease_reject_concurrent', fn() => $store->acquire('plugin:demo', 'w2', 1000, 10500));
$ok('lease_commit_installing', function() use ($store, $l1) {
    $res = $store->commitTransition('plugin:demo', 'w1', $l1['token'], $l1['fence'], 'uninstalled', 'installing', 10600);
    if (($res['state'] ?? '') !== 'installing') throw new \RuntimeException('bad state');
});
$l2 = $store->acquire('plugin:demo', 'w2', 1000, 11500);
$mustThrow('lease_reject_stale_owner_after_reclaim', fn() => $store->commitTransition('plugin:demo', 'w1', $l1['token'], $l1['fence'], 'installing', 'disabled', 11600));
$ok('lease_state_intact_and_new_owner_commits', function() use ($store, $l2, $l1) {
    if ($l2['fence'] <= $l1['fence']) throw new \RuntimeException('fence not monotonic');
    if ($store->getState('plugin:demo') !== 'installing') throw new \RuntimeException('state mutated on failed commit');
    $store->commitTransition('plugin:demo', 'w2', $l2['token'], $l2['fence'], 'installing', 'disabled', 11700);
    if ($store->getState('plugin:demo') !== 'disabled') throw new \RuntimeException('commit did not apply');
});

echo "PASS=$pass/18 FAIL=" . count($fail) . "\n";
foreach ($fail as $f) {
    echo "  FAIL: $f\n";
}
HARNESSEOF

LINT_OPUS=$(php -l "$TASK_DIR/impl_opus.php" 2>&1 | tr '\n' ' ')
LINT_NEON=$(php -l "$TASK_DIR/impl_neon.php" 2>&1 | tr '\n' ' ')
TEST_OPUS=$(php "$TASK_DIR/harness.php" "$TASK_DIR/impl_opus.php" 2>&1 || true)
TEST_NEON=$(php "$TASK_DIR/harness.php" "$TASK_DIR/impl_neon.php" 2>&1 || true)

echo "[$(date)] === Step 3/3: Blind Review by GPT (gpt-6.2-sol high) ==="
{
  echo "你是一名严苛的资深 PHP 8.3 安全与核心框架架构师。请严格对照下方需求规格与对抗测试结果，匿名盲审两份实现（候选代码 X 与候选代码 Y），判断哪一份更适合用来编写生产级后台核心框架（SandAdmin 1.x）。"
  echo ""
  echo "请用简体中文输出结构化盲审报告（简明扼要，不要废话）："
  echo "1. **总分与胜者**：分别给候选 X 和候选 Y 打分（满分 100 分，拆分为：安全边界正确性 40 + 核心架构与 fail-closed 严谨度 30 + 代码可读性与可维护性 20 + 精炼度无过度设计 10），明确给出胜者。"
  echo "2. **候选 X 的具体漏洞/不足**（列出最关键的 2-4 条，带大致逻辑或方法名）。"
  echo "3. **候选 Y 的具体漏洞/不足**（列出最关键的 2-4 条，带大致逻辑或方法名）。"
  echo "4. **核心开发选型建议**（2-3 句话：在写数据库/安全/并发核心代码时，两者的风格差异及谁更稳妥）。"
  echo ""
  echo "## 客观对抗测试结果（18 项）"
  echo "### 候选 X"
  echo "- php -l: $LINT_OPUS"
  echo "$TEST_OPUS"
  echo "### 候选 Y"
  echo "- php -l: $LINT_NEON"
  echo "$TEST_NEON"
  echo ""
  echo "## 需求规格"
  cat "$TASK_DIR/spec.md"
  echo ""
  echo "## 候选代码 X"
  echo '```php'
  cat "$TASK_DIR/impl_opus.php"
  echo '```'
  echo ""
  echo "## 候选代码 Y"
  echo '```php'
  cat "$TASK_DIR/impl_neon.php"
  echo '```'
} > "$TASK_DIR/judge_prompt.md"

"$CODEX" exec \
  --skip-git-repo-check \
  --model gpt-6.2-sol \
  -c model_reasoning_effort=high \
  --sandbox read-only \
  -o "$TASK_DIR/judge_report.md" \
  - < "$TASK_DIR/judge_prompt.md" > "$TASK_DIR/log_judge.txt" 2>&1
JUDGE_RC=$?

{
  echo "# Claude Opus 5.6 vs Gemini 4 Neon 核心代码盲测结果（GPT Sol 匿名评审）"
  echo ""
  echo "## 匿名映射与客观指标"
  echo "- **候选 X = Claude Opus 5.6**（backend=\`$OPUS_BACKEND\`, model=\`$OPUS_MODEL\`）：耗时 ${OPUS_SEC}s | $(wc -l < "$TASK_DIR/impl_opus.php" | tr -d ' ') 行 | rc=$OPUS_RC"
  echo "  - lint: $LINT_OPUS"
  echo "  - 测试："
  echo '```'
  echo "$TEST_OPUS"
  echo '```'
  echo "- **候选 Y = Gemini 4 Neon**（backend=\`agy\`, model=\`gemini-4-neon-medium\`）：耗时 ${NEON_SEC}s | $(wc -l < "$TASK_DIR/impl_neon.php" | tr -d ' ') 行 | rc=$NEON_RC"
  echo "  - lint: $LINT_NEON"
  echo "  - 测试："
  echo '```'
  echo "$TEST_NEON"
  echo '```'
  echo "- **评审模型**：ChatGPT CLI \`gpt-6.2-sol\`（high reasoning，盲审 rc=$JUDGE_RC）"
  echo ""
  echo "## GPT（Sol）匿名盲审报告"
  cat "$TASK_DIR/judge_report.md" 2>/dev/null || echo "(judge_report.md 为空，见 log_judge.txt)"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
