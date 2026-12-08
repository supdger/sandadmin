#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
AGY="$HOME/.local/bin/agy"
R1="$HOME/agent-work/assistant/bench-sol-opus-neon-1207"

cp "$R1/spec.md" "$R1/impl_sol.php" "$R1/impl_opus.php" "$R1/impl_neon.php" .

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
    echo "你是一名极其挑剔的资深 PHP 8 架构师。请严格对照下方需求规格，匿名盲审两份实现（${l1} 与 ${l2}），用简体中文输出极简评审报告（不超过 20 行）："
    echo "1. 先给每份实现打分（1-10分，精确到 0.5）并明确选出哪份代码质量更高、更适合写生产核心代码。"
    echo "2. 分别列出两份实现各自最致命的 2-3 个具体 bug、边界漏洞或设计缺陷（指明具体方法/逻辑）。"
    echo "3. 一句话总结两者的工程风格差异。"
    echo ""
    echo "## 需求规格"
    cat spec.md
    echo ""
    echo "## ${l1}"
    echo '```php'
    cat "$f1"
    echo '```'
    echo ""
    echo "## ${l2}"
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
  echo "- 代码 A（Sol）：$(wc -l < impl_sol.php | tr -d ' ') 行 | lint: $LINT_SOL | smoke: $SMOKE_SOL | rev_rc=$SOL_REV_RC"
  echo "- 代码 B（Opus 5.5）：$(wc -l < impl_opus.php | tr -d ' ') 行 | lint: $LINT_OPUS | smoke: $SMOKE_OPUS | rev_rc=$OPUS_REV_RC"
  echo "- 代码 C（Neon）：$(wc -l < impl_neon.php | tr -d ' ') 行 | lint: $LINT_NEON | smoke: $SMOKE_NEON | rev_rc=$NEON_REV_RC"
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

echo "[$(date)] Benchmark R2 finished."
echo "=== RUN COMPLETE ==="
