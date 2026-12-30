#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-fix.sh"
SEEN="$BASE/auto-fix-seen.txt"
AGY="$HOME/.local/bin/agy"
FB_FILE="$BASE/agy-fallback-model.txt"

# Auto-detect exact Claude model id supported by installed agy CLI
DETECTED=""
for probe_cmd in "$AGY models" "$AGY --list-models" "$AGY --help"; do
  OUT=$($probe_cmd 2>&1 || true)
  CAND=$(echo "$OUT" | grep -Eoi 'claude[-_a-z0-9.]*sonnet[-_a-z0-9.]*' | head -n 1 || true)
  if [ -n "$CAND" ]; then
    DETECTED="$CAND"
    break
  fi
  CAND=$(echo "$OUT" | grep -Eoi 'claude[-_a-z0-9.]*opus[-_a-z0-9.]*' | head -n 1 || true)
  if [ -n "$CAND" ]; then
    DETECTED="$CAND"
    break
  fi
done

# Fallback live probe if help/models didn't list ids
if [ -z "$DETECTED" ]; then
  for m in claude-sonnet-5-5 claude-sonnet-5-5-thinking claude-sonnet-5-5-medium claude-opus-5-5 claude-opus-5-5-thinking; do
    if "$AGY" --print="reply OK" --model "$m" --print-timeout 30s >/dev/null 2>&1; then
      DETECTED="$m"
      break
    fi
  done
fi

if [ -z "$DETECTED" ]; then
  DETECTED="claude-sonnet-5-5"
fi

echo "$DETECTED" > "$FB_FILE"
echo "Detected Antigravity Claude fallback model: $DETECTED"

if [ ! -f "$SCRIPT" ]; then
  echo "auto-fix.sh not found at $SCRIPT"
  exit 1
fi

python3 - "$SCRIPT" "$FB_FILE" <<'PYEOF'
import sys

path, fb_file = sys.argv[1], sys.argv[2]
with open(path, "r", encoding="utf-8") as f:
    src = f.read()

# Replace the agy invocation + rate-limit check with Gemini -> Antigravity Claude fallback
old_block = '''  (cd "$WORK" && "$AGY" \\
    --print="$(cat "$PROMPT")" \\
    --model gemini-4-neon-medium \\
    --print-timeout 1800s) > "$WORK_ROOT/neon-${NUM}.log" 2>&1
  local EC=$?
  if grep -Eiq "429|rate.?limit|quota|exhausted|too many requests|limit reached|overloaded|try again in|5.?hour" "$WORK_ROOT/neon-${NUM}.log" 2>/dev/null; then
    log "RATE_LIMITED #${NUM} (${HEAD_SHORT}), skip dedup so it auto-resumes after quota reset"
    rm -rf "$WORK"
    return 0
  fi'''

old_block_v1 = '''  (cd "$WORK" && "$AGY" \\
    --print="$(cat "$PROMPT")" \\
    --model gemini-4-neon-medium \\
    --print-timeout 1800s) > "$WORK_ROOT/neon-${NUM}.log" 2>&1
  local EC=$?'''

new_block = '''  (cd "$WORK" && "$AGY" \\
    --print="$(cat "$PROMPT")" \\
    --model gemini-4-neon-medium \\
    --print-timeout 1800s) > "$WORK_ROOT/neon-${NUM}.log" 2>&1
  local EC=$?
  if [ "$EC" -ne 0 ] || grep -Eiq "429|rate.?limit|quota|exhausted|too many requests|limit reached|overloaded|try again in|5.?hour" "$WORK_ROOT/neon-${NUM}.log" 2>/dev/null; then
    if grep -Eiq "429|rate.?limit|quota|exhausted|too many requests|limit reached|overloaded|try again in|5.?hour" "$WORK_ROOT/neon-${NUM}.log" 2>/dev/null; then
      local FB_MODEL
      FB_MODEL=$(cat "$BASE/agy-fallback-model.txt" 2>/dev/null || echo "claude-sonnet-5-5")
      log "Gemini rate-limited on #${NUM}, falling back to Antigravity ${FB_MODEL}"
      (cd "$WORK" && "$AGY" \\
        --print="$(cat "$PROMPT")" \\
        --model "$FB_MODEL" \\
        --print-timeout 1800s) > "$WORK_ROOT/claude-${NUM}.log" 2>&1
      EC=$?
      if grep -Eiq "429|rate.?limit|quota|exhausted|too many requests|limit reached|overloaded|try again in|5.?hour" "$WORK_ROOT/claude-${NUM}.log" 2>/dev/null; then
        log "RATE_LIMITED_BOTH #${NUM} (${HEAD_SHORT}), skip dedup so it auto-resumes"
        rm -rf "$WORK"
        return 0
      fi
    fi
  fi'''

if old_block in src:
    src = src.replace(old_block, new_block, 1)
    print("patched from v114")
elif old_block_v1 in src:
    src = src.replace(old_block_v1, new_block, 1)
    print("patched from v112")
else:
    print("WARNING: expected block not found")
    sys.exit(1)

with open(path, "w", encoding="utf-8") as f:
    f.write(src)
PYEOF

chmod +x "$SCRIPT"
: > "$SEEN"
echo "Patched auto-fix.sh and cleared $SEEN"
