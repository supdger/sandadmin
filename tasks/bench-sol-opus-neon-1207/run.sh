#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
AGY="$HOME/.local/bin/agy"

# Serial guard: wait if neon-audit-pr166-legal-1207 is still running
if [ -d "$HOME/agent-work/assistant/neon-audit-pr166-legal-1207" ]; then
  waited=0
  while [ ! -e "$HOME/agent-work/assistant/neon-audit-pr166-legal-1207/.published" ] && [ $waited -lt 600 ]; do
    echo "[$(date)] Waiting for neon-audit-pr166-legal-1207 to finish (serial paid rule)..."
    sleep 15
    waited=$((waited+15))
  done
fi

cat > spec.md <<'EOF'
Write ONE self-contained PHP 8.2+ file (`declare(strict_types=1);`, `namespace Bench;`) implementing a single class `LeaseIdAllocator` (plus minimal value/interface types in the same file, <= 160 lines total, NO external dependencies, NO database).

Requirements:
1. Constructor: `__construct(callable $nowMs, int $maxNodeId = 1023, int $epochMs = 1700000000000, int $maxRollbackMs = 5)`
   - `$nowMs` returns current Unix timestamp in milliseconds (`int`).
   - Validate arguments (throw `\InvalidArgumentException` on invalid ranges).
2. Lease management (in-memory state, designed for long-running PHP worker processes):
   - `acquire(string $ownerId, int $ttlMs): array` -> returns `['nodeId' => int, 'fencingToken' => int, 'expiresAtMs' => int]`.
     - Must reject empty `$ownerId` or `$ttlMs <= 0`.
     - Allocates a free or expired node ID in `0..$maxNodeId`. If none available, throw `\RuntimeException`.
     - `fencingToken` MUST be strictly monotonically increasing across all acquisitions (never reused even after release/expiry).
     - An active (unexpired) lease cannot be stolen; a lease at `$now >= $expiresAtMs` is expired and reclaimable.
   - `renew(string $ownerId, int $nodeId, int $fencingToken, int $ttlMs): int` -> returns new `expiresAtMs`.
     - Fails (`\RuntimeException`) if lease does not exist, is expired, owner mismatches, or fencingToken mismatches.
   - `release(string $ownerId, int $nodeId, int $fencingToken): void`
     - Fails (`\RuntimeException`) on mismatch; releasing frees the node for future `acquire` with a HIGHER `fencingToken`, never resets monotonicity.
3. Monotonic Snowflake-like ID generation:
   - `nextId(string $ownerId, int $nodeId, int $fencingToken): int`
     - Must verify active lease ownership + exact `fencingToken` (stale token or expired lease MUST throw `\RuntimeException`).
     - Format (63-bit positive signed int): `((ts - epochMs) << 22) | (nodeId << 12) | seq` (10-bit nodeId, 12-bit sequence `0..4095`).
     - Track per-node last timestamp/sequence so a reclaimed node NEVER emits an ID `<=` any previously emitted ID on that node, even across lease handoffs.
     - Clock rollback handling: if `$now < $lastTs`, if `$lastTs - $now <= $maxRollbackMs`, advance logically or wait safely; if rollback exceeds `$maxRollbackMs`, throw `\RuntimeException`. Never emit duplicate or non-monotonic IDs.
     - Sequence overflow (`seq > 4095` in same ms): advance safely without producing duplicates or invalid bit overlap.
     - Reject timestamp before `$epochMs` or 41-bit overflow.

Output ONLY the raw PHP code starting with `<?php` (no explanation, no markdown commentary outside the code block).
EOF

cat > gen_prompt_opus.md <<'EOF'
Read `spec.md` in the current directory and write ONLY the requested PHP file to `impl_opus.php` in the current directory. Do not inspect any other directories, do not run tests, do not create any other files. Immediately finish once `impl_opus.php` is written.
EOF

extract_php() {
  python3 - "$1" "$2" <<'PY'
import sys, re, pathlib
raw = pathlib.Path(sys.argv[1]).read_text(encoding='utf-8', errors='ignore')
m = re.search(r'```(?:php)?\s*(<\?php.*?)```', raw, re.S)
if m:
    code = m.group(1)
else:
    idx = raw.find('<?php')
    code = raw[idx:] if idx != -1 else raw
code = re.sub(r'(?i)\b(sol|opus|neon|claude|gpt|gemini|openai|anthropic|google)\b', 'model', code)
pathlib.Path(sys.argv[2]).write_text(code.strip() + '\n', encoding='utf-8')
PY
}

echo "[$(date)] === ROUND 1 (1/3): Sol generating code ==="
"$CODEX" exec --skip-git-repo-check --model gpt-6.2-sol -c model_reasoning_effort=high --sandbox read-only -o raw_sol.txt - < spec.md > log_sol_gen.txt 2>&1
SOL_GEN_RC=$?
extract_php raw_sol.txt impl_sol.php
echo "[$(date)] Sol gen rc=$SOL_GEN_RC lines=$(wc -l < impl_sol.php)"

echo "[$(date)] === ROUND 1 (2/3): Opus 5.5 generating code ==="
"$DEVIN" --model claude-opus-5-5-medium --permission-mode dangerous --respect-workspace-trust false -p --prompt-file gen_prompt_opus.md > log_opus_gen.txt 2>&1
OPUS_GEN_RC=$?
if [ ! -s impl_opus.php ]; then
  extract_php log_opus_gen.txt impl_opus.php
else
  extract_php impl_opus.php impl_opus.php
fi
echo "[$(date)] Opus gen rc=$OPUS_GEN_RC lines=$(wc -l < impl_opus.php)"

echo "[$(date)] === ROUND 1 (3/3): Neon generating code ==="
"$AGY" --print="$(cat spec.md)" --model gemini-4-neon-medium --print-timeout 180s > raw_neon.txt 2> log_neon_gen.txt
NEON_GEN_RC=$?
extract_php raw_neon.txt impl_neon.php
echo "[$(date)] Neon gen rc=$NEON_GEN_RC lines=$(wc -l < impl_neon.php)"

cat > smoke.php <<'EOF'
<?php
declare(strict_types=1);
require $argv[1];
$t = 1700000001000;
$alloc = new \Bench\LeaseIdAllocator(function () use (&$t): int { return $t; }, 3, 1700000000000, 5);
$pass = 0; $fail = [];
$chk = function(string $name, bool $ok) use (&$pass, &$fail) {
    if ($ok) $pass++; else $fail[] = $name;
};
try {
    $l1 = $alloc->acquire('w1', 100);
    $id1 = $alloc->nextId('w1', $l1['nodeId'], $l1['fencingToken']);
    $id2 = $alloc->nextId('w1', $l1['nodeId'], $l1['fencingToken']);
    $chk('monotonic_same_ms', $id2 > $id1);
    $staleOk = false;
    try { $alloc->nextId('w1', $l1['nodeId'], $l1['fencingToken'] + 99); } catch (\Throwable $e) { $staleOk = true; }
    $chk('reject_stale_token', $staleOk);
    $exp2 = $alloc->renew('w1', $l1['nodeId'], $l1['fencingToken'], 200);
    $chk('renew_extends', $exp2 >= $t + 200);
    $alloc->release('w1', $l1['nodeId'], $l1['fencingToken']);
    $l2 = $alloc->acquire('w2', 100);
    $chk('fencing_monotonic', $l2['fencingToken'] > $l1['fencingToken']);
    $id3 = $alloc->nextId('w2', $l2['nodeId'], $l2['fencingToken']);
    $chk('monotonic_after_reclaim', $id3 > $id2 || $l2['nodeId'] !== $l1['nodeId']);
    $t -= 50;
    $rbOk = false;
    try { $alloc->nextId('w2', $l2['nodeId'], $l2['fencingToken']); } catch (\Throwable $e) { $rbOk = true; }
    $chk('reject_large_rollback', $rbOk);
} catch (\Throwable $e) {
    $fail[] = 'UNCAUGHT:' . $e->getMessage();
}
echo "PASS=$pass FAIL=" . count($fail) . (count($fail) ? " [" . implode(',', $fail) . "]" : "") . "\n";
EOF

LINT_SOL=$(php -l impl_sol.php 2>&1 | tr '\n' ' ')
LINT_OPUS=$(php -l impl_opus.php 2>&1 | tr '\n' ' ')
LINT_NEON=$(php -l impl_neon.php 2>&1 | tr '\n' ' ')
SMOKE_SOL=$(php smoke.php impl_sol.php 2>&1 | tr '\n' ' ')
SMOKE_OPUS=$(php smoke.php impl_opus.php 2>&1 | tr '\n' ' ')
SMOKE_NEON=$(php smoke.php impl_neon.php 2>&1 | tr '\n' ' ')

make_rev_prompt() {
  local out="$1" l1="$2" f1="$3" l2="$4" f2="$5"
  {
    echo "你是一名极其挑剔的资深 PHP 8 架构师。请严格对照下方需求规格，匿名盲审两份实现（$l1 与 $l2），用简体中文输出极简评审报告（不超过 20 行）："
    echo "1. 先给每份实现打分（1-10分，精确到 0.5）并明确选出哪份代码质量更高、更适合写生产核心代码。"
    echo "2. 分别列出两份实现各自最致命的 2-3 个具体 bug、边界漏洞或设计缺陷（指明具体方法/逻辑）。"
    echo "3. 一句话总结两者的工程风格差异。"
    echo ""
    echo "## 需求规格"
    cat spec.md
    echo ""
    echo "## $l1"
    echo '```php'
    cat "$f1"
    echo '```'
    echo ""
    echo "## $l2"
    echo '```php'
    cat "$f2"
    echo '```'
  } > "$out"
}

make_rev_prompt rev_prompt_sol.md  "代码 B" impl_opus.php "代码 C" impl_neon.php
make_rev_prompt rev_prompt_opus.md "代码 A" impl_sol.php  "代码 C" impl_neon.php
make_rev_prompt rev_prompt_neon.md "代码 A" impl_sol.php  "代码 B" impl_opus.php

cat > rev_prompt_opus_driver.md <<'EOF'
Read `rev_prompt_opus.md` in the current directory and write your concise review directly to `review_by_opus.md` in the current directory. Do not inspect any other directories, do not run commands, and finish immediately once `review_by_opus.md` is written.
EOF

echo "[$(date)] === ROUND 2 (1/3): Sol blind-reviewing B(Opus) vs C(Neon) ==="
"$CODEX" exec --skip-git-repo-check --model gpt-6.2-sol -c model_reasoning_effort=high --sandbox read-only -o review_by_sol.md - < rev_prompt_sol.md > log_sol_rev.txt 2>&1
SOL_REV_RC=$?

echo "[$(date)] === ROUND 2 (2/3): Opus 5.5 blind-reviewing A(Sol) vs C(Neon) ==="
"$DEVIN" --model claude-opus-5-5-medium --permission-mode dangerous --respect-workspace-trust false -p --prompt-file rev_prompt_opus_driver.md > log_opus_rev.txt 2>&1
OPUS_REV_RC=$?
[ -s review_by_opus.md ] || cp log_opus_rev.txt review_by_opus.md

echo "[$(date)] === ROUND 2 (3/3): Neon blind-reviewing A(Sol) vs B(Opus) ==="
"$AGY" --print="$(cat rev_prompt_neon.md)" --model gemini-4-neon-medium --print-timeout 180s > review_by_neon.md 2> log_neon_rev.txt
NEON_REV_RC=$?

{
  echo "# Sol、Opus 5.5、Neon 百行 PHP 8 代码盲测互审结果"
  echo ""
  echo "映射：代码 A = Sol（gpt-6.2-sol）｜代码 B = Opus 5.5（claude-opus-5-5-medium）｜代码 C = Neon（gemini-4-neon-medium）"
  echo ""
  echo "## 客观运行结果"
  echo "- 代码 A（Sol）：$(wc -l < impl_sol.php | tr -d ' ') 行 | lint: $LINT_SOL | smoke: $SMOKE_SOL | gen_rc=$SOL_GEN_RC rev_rc=$SOL_REV_RC"
  echo "- 代码 B（Opus 5.5）：$(wc -l < impl_opus.php | tr -d ' ') 行 | lint: $LINT_OPUS | smoke: $SMOKE_OPUS | gen_rc=$OPUS_GEN_RC rev_rc=$OPUS_REV_RC"
  echo "- 代码 C（Neon）：$(wc -l < impl_neon.php | tr -d ' ') 行 | lint: $LINT_NEON | smoke: $SMOKE_NEON | gen_rc=$NEON_GEN_RC rev_rc=$NEON_REV_RC"
  echo ""
  echo "## 1. Sol 盲审 代码 B（Opus） vs 代码 C（Neon）"
  cat review_by_sol.md 2>/dev/null
  echo ""
  echo "## 2. Opus 5.5 盲审 代码 A（Sol） vs 代码 C（Neon）"
  cat review_by_opus.md 2>/dev/null
  echo ""
  echo "## 3. Neon 盲审 代码 A（Sol） vs 代码 B（Opus）"
  cat review_by_neon.md 2>/dev/null
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md

echo "[$(date)] Benchmark finished."
echo "=== RUN COMPLETE ==="
