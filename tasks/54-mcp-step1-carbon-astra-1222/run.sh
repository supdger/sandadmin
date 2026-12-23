#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
AGY="$HOME/.local/bin/agy"
TASK_DIR="$(pwd)"

echo "[$(date)] === 1/2: Google Gemini 4 Carbon ==="
CARBON_USED="gemini-4-carbon-medium (agy)"
"$AGY" --model gemini-4-carbon-medium --mode auto --dangerously-skip-permissions --print "$(cat "$TASK_DIR/task.md")" --print-timeout 300s > "$TASK_DIR/idea_carbon.md" 2> "$TASK_DIR/log_carbon.txt"
CARBON_RC=$?

if [ "$CARBON_RC" -ne 0 ] || [ ! -s "$TASK_DIR/idea_carbon.md" ]; then
  DEVIN_CARBON=$("$DEVIN" models 2>&1 | grep -oE '[a-zA-Z0-9._-]*carbon[a-zA-Z0-9._-]*' | grep -v 'fast' | head -n 1 || true)
  if [ -n "$DEVIN_CARBON" ]; then
    echo "[$(date)] agy carbon failed (rc=$CARBON_RC), trying devin CLI model=$DEVIN_CARBON"
    CARBON_USED="$DEVIN_CARBON (devin)"
    cat > "$TASK_DIR/prompt_carbon.md" <<'EOF'
Read `task.md` in the current directory and write your complete response in Simplified Chinese to `idea_carbon.md` in the current directory. Do not inspect any other directories, do not run shell commands, do not create any other files. Finish immediately once `idea_carbon.md` is written.
EOF
    "$DEVIN" --model "$DEVIN_CARBON" --permission-mode dangerous --respect-workspace-trust false -p --prompt-file "$TASK_DIR/prompt_carbon.md" > "$TASK_DIR/log_carbon_devin.txt" 2>&1
    CARBON_RC=$?
  else
    AGY_CARBON=$("$AGY" models 2>&1 | grep -oE '[a-zA-Z0-9._-]*carbon[a-zA-Z0-9._-]*' | head -n 1 || true)
    if [ -n "$AGY_CARBON" ] && [ "$AGY_CARBON" != "gemini-4-carbon-medium" ]; then
      echo "[$(date)] trying agy detected model=$AGY_CARBON"
      CARBON_USED="$AGY_CARBON (agy)"
      "$AGY" --model "$AGY_CARBON" --mode auto --dangerously-skip-permissions --print "$(cat "$TASK_DIR/task.md")" --print-timeout 300s > "$TASK_DIR/idea_carbon.md" 2> "$TASK_DIR/log_carbon.txt"
      CARBON_RC=$?
    fi
  fi
fi
echo "[$(date)] Carbon ($CARBON_USED) rc=$CARBON_RC bytes=$(wc -c < "$TASK_DIR/idea_carbon.md" 2>/dev/null || echo 0)"

echo "[$(date)] === 2/2: OpenAI GPT 6.3 Astra (gpt-6.3-astra high) ==="
"$CODEX" exec \
  --skip-git-repo-check \
  --model gpt-6.3-astra \
  --effort high \
  --sandbox read-only \
  -o "$TASK_DIR/idea_astra.md" \
  - < "$TASK_DIR/task.md" > "$TASK_DIR/log_astra.txt" 2>&1
ASTRA_RC=$?
echo "[$(date)] Astra rc=$ASTRA_RC bytes=$(wc -c < "$TASK_DIR/idea_astra.md" 2>/dev/null || echo 0)"

{
  echo "# 第 1 步补跑：Carbon 与 GPT 6.3 Astra 对 SandAdmin 1.x 内外 MCP 服务的独立发散设想"
  echo ""
  echo "- Gemini Carbon (${CARBON_USED}) rc=${CARBON_RC}"
  echo "- GPT 6.3 Astra (gpt-6.3-astra high) rc=${ASTRA_RC}"
  echo ""
  echo "---"
  echo ""
  echo "## 三、Google Gemini Carbon 设想"
  echo ""
  if [ -s "$TASK_DIR/idea_carbon.md" ]; then
    cat "$TASK_DIR/idea_carbon.md"
  else
    echo "(无正文，日志如下)"
    tail -n 40 "$TASK_DIR/log_carbon.txt" 2>/dev/null || true
    tail -n 40 "$TASK_DIR/log_carbon_devin.txt" 2>/dev/null || true
    echo "--- agy models ---"
    "$AGY" models 2>&1 | head -n 40 || true
  fi
  echo ""
  echo "---"
  echo ""
  echo "## 四、OpenAI GPT 6.3 Astra 设想"
  echo ""
  if [ -s "$TASK_DIR/idea_astra.md" ]; then
    cat "$TASK_DIR/idea_astra.md"
  else
    echo "(无正文，日志如下)"
    tail -n 40 "$TASK_DIR/log_astra.txt" 2>/dev/null || true
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
