#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-fix.sh"
SEEN="$BASE/auto-fix-seen.txt"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
SONNET_FILE="$BASE/local-sonnet56-model.txt"

MODELS_OUT="$("$DEVIN" models 2>&1 || true)"
SONNET_MODEL="$(printf '%s\n' "$MODELS_OUT" | grep -oE '[a-zA-Z0-9._-]*sonnet[-_.]?5[-_.]?6[a-zA-Z0-9._-]*' | grep -vi 'fast' | grep -i 'medium' | head -n 1 || true)"
if [ -z "$SONNET_MODEL" ]; then
  SONNET_MODEL="$(printf '%s\n' "$MODELS_OUT" | grep -oE '[a-zA-Z0-9._-]*sonnet[-_.]?5[-_.]?6[a-zA-Z0-9._-]*' | grep -vi 'fast' | head -n 1 || true)"
fi

if [ -z "$SONNET_MODEL" ]; then
  echo "ERROR: Could not detect Sonnet 5.6 in Devin Local CLI"
  exit 1
fi

echo "$SONNET_MODEL" > "$SONNET_FILE"
echo "Detected Devin Local Sonnet 5.6 model: $SONNET_MODEL"

python3 - "$SCRIPT" "$DEVIN" "$SONNET_FILE" <<'PYEOF'
import sys

path, devin_bin, sonnet_file = sys.argv[1:4]
with open(path, "r", encoding="utf-8") as f:
    src = f.read()

marker = '  (cd "$WORK" && "$AGY" \\\n    --print="$(cat "$PROMPT")" \\\n    --model gemini-4-neon-medium \\\n    --print-timeout 1800s) > "$WORK_ROOT/neon-${NUM}.log" 2>&1\n  local EC=$?'
if marker not in src:
    print("ERROR: agy block not found in auto-fix.sh")
    sys.exit(1)

escalation_prefix = '''  local EC=1
  if echo "$REASONS" | grep -qi "sol_rejected\\|rejected"; then
    local SONNET_MODEL
    SONNET_MODEL=$(cat "$BASE/local-sonnet56-model.txt" 2>/dev/null || echo "")
    if [ -n "$SONNET_MODEL" ]; then
      log "Escalating Sol-rejected #${NUM} to Devin Local ${SONNET_MODEL}"
      (cd "$WORK" && "/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin" \\
        --model "$SONNET_MODEL" \\
        --permission-mode dangerous \\
        --respect-workspace-trust false \\
        -p --prompt-file "$PROMPT") > "$WORK_ROOT/sonnet56-${NUM}.log" 2>&1
      EC=$?
    fi
  fi
  if ! echo "$REASONS" | grep -qi "sol_rejected\\|rejected"; then
  (cd "$WORK" && "$AGY" \\
    --print="$(cat "$PROMPT")" \\
    --model gemini-4-neon-medium \\
    --print-timeout 1800s) > "$WORK_ROOT/neon-${NUM}.log" 2>&1
  EC=$?'''

# Also close the if ! sol_rejected block right before `echo "$DEDUP_KEY" >> "$SEEN"`
dedup_anchor = '  echo "$DEDUP_KEY" >> "$SEEN"'
if dedup_anchor not in src:
    print("ERROR: dedup anchor not found")
    sys.exit(1)

src = src.replace(marker, escalation_prefix, 1)
src = src.replace(dedup_anchor, '  fi\n' + dedup_anchor, 1)

with open(path, "w", encoding="utf-8") as f:
    f.write(src)

print("Successfully patched auto-fix.sh with Devin Local Sonnet 5.6 escalation")
PYEOF

chmod +x "$SCRIPT"
: > "$SEEN"
echo "Cleared $SEEN so Sol-rejected PRs escalate immediately on next cycle"
