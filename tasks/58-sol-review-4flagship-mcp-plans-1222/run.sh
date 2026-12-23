#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
TASK_DIR="$(pwd)"

echo "[$(date)] === GPT Sol (gpt-6.2-sol high) reviewing 4 flagship MCP plans + Fable 5.2 vs Opus 5.6 comparison ==="
"$CODEX" exec \
  --skip-git-repo-check \
  --model gpt-6.2-sol \
  --effort high \
  --sandbox read-only \
  -o "$TASK_DIR/sol_out.md" \
  - < "$TASK_DIR/task.md" > "$TASK_DIR/log_sol.txt" 2>&1
SOL_RC=$?
echo "[$(date)] Sol rc=$SOL_RC bytes=$(wc -c < "$TASK_DIR/sol_out.md" 2>/dev/null || echo 0)"

{
  echo "# GPT Sol 独立终审：双层 MCP 四旗舰方案评审 + Fable 5.2 vs Opus 5.6 深度能力对比"
  echo ""
  echo "- 模型：\`gpt-6.2-sol / high\`"
  echo "- 退出码：${SOL_RC}"
  echo ""
  echo "---"
  echo ""
  if [ -s "$TASK_DIR/sol_out.md" ]; then
    cat "$TASK_DIR/sol_out.md"
  else
    echo "(Sol 未输出正文，尾部日志如下)"
    tail -n 50 "$TASK_DIR/log_sol.txt" 2>/dev/null || true
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
