#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
AGY="$HOME/.local/bin/agy"
TASK_DIR="$(pwd)"

cat > "$TASK_DIR/prompt_fable.md" <<'EOF'
Read `task.md` in the current directory and write your complete, rigorous formal design plan in Simplified Chinese to `plan_fable.md` in the current directory. Do not inspect any other directories, do not run shell commands, do not create any other files. Finish immediately once `plan_fable.md` is written.
EOF

cat > "$TASK_DIR/prompt_opus.md" <<'EOF'
Read `task.md` in the current directory and write your complete, rigorous formal design plan in Simplified Chinese to `plan_opus.md` in the current directory. Do not inspect any other directories, do not run shell commands, do not create any other files. Finish immediately once `plan_opus.md` is written.
EOF

echo "[$(date)] === 1/4: Claude Fable 5.2 (claude-fable-5-2-medium) ==="
"$DEVIN" --model claude-fable-5-2-medium --permission-mode dangerous --respect-workspace-trust false -p --prompt-file "$TASK_DIR/prompt_fable.md" > "$TASK_DIR/log_fable.txt" 2>&1
FABLE_RC=$?
echo "[$(date)] Fable rc=$FABLE_RC bytes=$(wc -c < "$TASK_DIR/plan_fable.md" 2>/dev/null || echo 0)"

echo "[$(date)] === 2/4: Claude Opus 5.6 (claude-opus-5-6-medium) ==="
"$DEVIN" --model claude-opus-5-6-medium --permission-mode dangerous --respect-workspace-trust false -p --prompt-file "$TASK_DIR/prompt_opus.md" > "$TASK_DIR/log_opus.txt" 2>&1
OPUS_RC=$?
echo "[$(date)] Opus rc=$OPUS_RC bytes=$(wc -c < "$TASK_DIR/plan_opus.md" 2>/dev/null || echo 0)"

echo "[$(date)] === 3/4: Gemini 4 Carbon (gemini-4-carbon-medium) ==="
"$AGY" --model gemini-4-carbon-medium --mode auto --dangerously-skip-permissions --print "$(cat "$TASK_DIR/task.md")" --print-timeout 600s > "$TASK_DIR/plan_carbon.md" 2> "$TASK_DIR/log_carbon.txt"
CARBON_RC=$?
echo "[$(date)] Carbon rc=$CARBON_RC bytes=$(wc -c < "$TASK_DIR/plan_carbon.md" 2>/dev/null || echo 0)"

echo "[$(date)] === 4/4: OpenAI GPT 6.3 Astra (gpt-6.3-astra high) ==="
"$CODEX" exec \
  --skip-git-repo-check \
  --model gpt-6.3-astra \
  --effort high \
  --sandbox read-only \
  -o "$TASK_DIR/plan_astra.md" \
  - < "$TASK_DIR/task.md" > "$TASK_DIR/log_astra.txt" 2>&1
ASTRA_RC=$?
echo "[$(date)] Astra rc=$ASTRA_RC bytes=$(wc -c < "$TASK_DIR/plan_astra.md" 2>/dev/null || echo 0)"

{
  echo "# 第 2 步：四旗舰基于综合设想的 SandAdmin 1.x 双层 MCP 正式方案汇总"
  echo ""
  echo "- Claude Fable 5.2 (claude-fable-5-2-medium) rc=${FABLE_RC}"
  echo "- Claude Opus 5.6 (claude-opus-5-6-medium) rc=${OPUS_RC}"
  echo "- Gemini 4 Carbon (gemini-4-carbon-medium) rc=${CARBON_RC}"
  echo "- GPT 6.3 Astra (gpt-6.3-astra high) rc=${ASTRA_RC}"
  echo ""
  echo "---"
  echo ""
  echo "## 一、Claude Fable 5.2 正式方案"
  echo ""
  if [ -s "$TASK_DIR/plan_fable.md" ]; then cat "$TASK_DIR/plan_fable.md"; else echo "(无正文)"; tail -n 30 "$TASK_DIR/log_fable.txt" 2>/dev/null || true; fi
  echo ""
  echo "---"
  echo ""
  echo "## 二、Claude Opus 5.6 正式方案"
  echo ""
  if [ -s "$TASK_DIR/plan_opus.md" ]; then cat "$TASK_DIR/plan_opus.md"; else echo "(无正文)"; tail -n 30 "$TASK_DIR/log_opus.txt" 2>/dev/null || true; fi
  echo ""
  echo "---"
  echo ""
  echo "## 三、Gemini 4 Carbon 正式方案"
  echo ""
  if [ -s "$TASK_DIR/plan_carbon.md" ]; then cat "$TASK_DIR/plan_carbon.md"; else echo "(无正文)"; tail -n 30 "$TASK_DIR/log_carbon.txt" 2>/dev/null || true; fi
  echo ""
  echo "---"
  echo ""
  echo "## 四、GPT 6.3 Astra 正式方案"
  echo ""
  if [ -s "$TASK_DIR/plan_astra.md" ]; then cat "$TASK_DIR/plan_astra.md"; else echo "(无正文)"; tail -n 30 "$TASK_DIR/log_astra.txt" 2>/dev/null || true; fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
