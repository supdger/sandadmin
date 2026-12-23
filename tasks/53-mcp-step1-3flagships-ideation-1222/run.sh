#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
AGY="$HOME/.local/bin/agy"
TASK_DIR="$(pwd)"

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

cat > "$TASK_DIR/prompt_fable.md" <<'EOF'
Read `task.md` in the current directory and write your complete response in Simplified Chinese to `idea_fable.md` in the current directory. Do not inspect any other directories, do not run shell commands, do not create any other files. Finish immediately once `idea_fable.md` is written.
EOF

cat > "$TASK_DIR/prompt_opus.md" <<'EOF'
Read `task.md` in the current directory and write your complete response in Simplified Chinese to `idea_opus.md` in the current directory. Do not inspect any other directories, do not run shell commands, do not create any other files. Finish immediately once `idea_opus.md` is written.
EOF

echo "[$(date)] === 1/4: Anthropic Claude Fable 5.2 (claude-fable-5-2-medium) ==="
run_with_timeout 300 "$DEVIN" --model claude-fable-5-2-medium --permission-mode dangerous --respect-workspace-trust false -p --prompt-file "$TASK_DIR/prompt_fable.md" > "$TASK_DIR/log_fable.txt" 2>&1
FABLE_RC=$?
echo "[$(date)] Fable rc=$FABLE_RC bytes=$(wc -c < "$TASK_DIR/idea_fable.md" 2>/dev/null || echo 0)"

echo "[$(date)] === 2/4: Anthropic Claude Opus 5.6 (claude-opus-5-6-medium) ==="
run_with_timeout 300 "$DEVIN" --model claude-opus-5-6-medium --permission-mode dangerous --respect-workspace-trust false -p --prompt-file "$TASK_DIR/prompt_opus.md" > "$TASK_DIR/log_opus.txt" 2>&1
OPUS_RC=$?
echo "[$(date)] Opus rc=$OPUS_RC bytes=$(wc -c < "$TASK_DIR/idea_opus.md" 2>/dev/null || echo 0)"

echo "[$(date)] === 3/4: Google Gemini 4 Carbon (gemini-4-carbon-medium) ==="
"$AGY" --model gemini-4-carbon-medium --mode auto --dangerously-skip-permissions --print "$(cat "$TASK_DIR/task.md")" --print-timeout 300s > "$TASK_DIR/idea_carbon.md" 2> "$TASK_DIR/log_carbon.txt"
CARBON_RC=$?
echo "[$(date)] Carbon rc=$CARBON_RC bytes=$(wc -c < "$TASK_DIR/idea_carbon.md" 2>/dev/null || echo 0)"

echo "[$(date)] === 4/4: OpenAI GPT 6.3 Astra (gpt-6.3-astra high) ==="
run_with_timeout 300 "$CODEX" exec \
  --skip-git-repo-check \
  --model gpt-6.3-astra \
  -c model_reasoning_effort=high \
  --sandbox read-only \
  -o "$TASK_DIR/idea_astra.md" \
  - < "$TASK_DIR/task.md" > "$TASK_DIR/log_astra.txt" 2>&1
ASTRA_RC=$?
echo "[$(date)] Astra rc=$ASTRA_RC bytes=$(wc -c < "$TASK_DIR/idea_astra.md" 2>/dev/null || echo 0)"

{
  echo "# 第 1 步：三家旗舰（4 份）对 SandAdmin 1.x 内外 MCP 服务的独立发散设想"
  echo ""
  echo "- Claude Fable 5.2 (claude-fable-5-2-medium) rc=${FABLE_RC}"
  echo "- Claude Opus 5.6 (claude-opus-5-6-medium) rc=${OPUS_RC}"
  echo "- Gemini 4 Carbon (gemini-4-carbon-medium) rc=${CARBON_RC}"
  echo "- GPT 6.3 Astra (gpt-6.3-astra high) rc=${ASTRA_RC}"
  echo ""
  echo "---"
  echo ""
  echo "## 一、Anthropic Claude Fable 5.2 设想"
  echo ""
  if [ -s "$TASK_DIR/idea_fable.md" ]; then
    cat "$TASK_DIR/idea_fable.md"
  else
    echo "(无正文，日志末尾如下)"
    tail -n 40 "$TASK_DIR/log_fable.txt"
  fi
  echo ""
  echo "---"
  echo ""
  echo "## 二、Anthropic Claude Opus 5.6 设想"
  echo ""
  if [ -s "$TASK_DIR/idea_opus.md" ]; then
    cat "$TASK_DIR/idea_opus.md"
  else
    echo "(无正文，日志末尾如下)"
    tail -n 40 "$TASK_DIR/log_opus.txt"
  fi
  echo ""
  echo "---"
  echo ""
  echo "## 三、Google Gemini 4 Carbon 设想"
  echo ""
  if [ -s "$TASK_DIR/idea_carbon.md" ]; then
    cat "$TASK_DIR/idea_carbon.md"
  else
    echo "(无正文，日志末尾如下)"
    tail -n 40 "$TASK_DIR/log_carbon.txt"
  fi
  echo ""
  echo "---"
  echo ""
  echo "## 四、OpenAI GPT 6.3 Astra 设想"
  echo ""
  if [ -s "$TASK_DIR/idea_astra.md" ]; then
    cat "$TASK_DIR/idea_astra.md"
  else
    echo "(无正文，日志末尾如下)"
    tail -n 40 "$TASK_DIR/log_astra.txt"
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
