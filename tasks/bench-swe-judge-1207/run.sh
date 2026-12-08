#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
R1="$HOME/agent-work/assistant/bench-sol-opus-neon-1207"

mkdir -p blind
cp "$R1/spec.md" blind/spec.md
cp "$R1/impl_sol.php" blind/code_a.php
cp "$R1/impl_opus.php" blind/code_b.php
cp "$R1/impl_neon.php" blind/code_c.php
cp task.md blind/task.md

(cd blind && "$DEVIN" --model swe-2-1-high --permission-mode dangerous --respect-workspace-trust false -p --prompt-file task.md)
RC=$?

if [ -s RESULT.md ]; then
  {
    echo ""
    echo "---"
    echo "盲测揭晓（脚本后置附加，裁判全程不可见）：代码 A = Sol (gpt-6.2-sol)，代码 B = Opus 5.5 (claude-opus-5-5-medium)，代码 C = Neon (gemini-4-neon-medium)"
    echo "=== RUN COMPLETE ==="
  } >> RESULT.md
else
  {
    echo "SWE 盲审未生成 RESULT.md，退出码 rc=$RC"
    echo "=== RUN COMPLETE ==="
  } > RESULT.md
fi
exit $RC
