#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
WRAP="$BASE/backoff-wrap.sh"
mkdir -p "$BASE"

cat > "$WRAP" <<'WEOF'
#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

NAME="$1"
TARGET="$2"
LOG_FILE="$3"
BASE="$HOME/agent-work/assistant"
STATE_FILE="$BASE/backoff-${NAME}.json"

# Decide whether this 5-min tick should execute
SHOULD_RUN=$(python3 - "$STATE_FILE" <<'PYEOF'
import json, os, sys, time

p = sys.argv[1]
st = {"stage": 0, "idle": 0, "last_run": 0, "paused": False}
if os.path.isfile(p):
    try:
        with open(p, "r", encoding="utf-8") as f:
            st.update(json.load(f))
    except Exception:
        pass

if st.get("paused"):
    print("PAUSED")
    sys.exit(0)

intervals = [300, 600, 1200, 1800]
stage = min(max(int(st.get("stage", 0)), 0), 3)
need = intervals[stage]
now = int(time.time())
if now - int(st.get("last_run", 0)) < need - 15:
    print("SKIP")
else:
    print("RUN")
PYEOF
)

if [ "$SHOULD_RUN" != "RUN" ]; then
  exit 0
fi

PRE_LINES=0
if [ -f "$LOG_FILE" ]; then
  PRE_LINES=$(wc -l < "$LOG_FILE" | tr -d ' ')
fi

/bin/bash "$TARGET" || true

POST_LINES=0
if [ -f "$LOG_FILE" ]; then
  POST_LINES=$(wc -l < "$LOG_FILE" | tr -d ' ')
fi

DELTA=""
if [ "$POST_LINES" -gt "$PRE_LINES" ]; then
  DELTA=$(tail -n "+$((PRE_LINES + 1))" "$LOG_FILE" 2>/dev/null || true)
fi

ACTIVE=0
if printf '%s\n' "$DELTA" | grep -qiE "fixing #|auditing|MERGED|already running|still active"; then
  ACTIVE=1
fi

python3 - "$STATE_FILE" "$ACTIVE" "$LOG_FILE" "$NAME" <<'PYEOF'
import datetime, json, os, sys, time

p, active, log_file, name = sys.argv[1], int(sys.argv[2]), sys.argv[3], sys.argv[4]
st = {"stage": 0, "idle": 0, "last_run": 0, "paused": False}
if os.path.isfile(p):
    try:
        with open(p, "r", encoding="utf-8") as f:
            st.update(json.load(f))
    except Exception:
        pass

st["last_run"] = int(time.time())
limits = [4, 3, 3, 3]  # 5m x4 -> 10m x3 -> 20m x3 -> 30m x3 -> pause
names = ["5m", "10m", "20m", "30m"]

if active == 1:
    st["stage"] = 0
    st["idle"] = 0
    st["paused"] = False
else:
    st["idle"] = int(st.get("idle", 0)) + 1
    stage = min(max(int(st.get("stage", 0)), 0), 3)
    if st["idle"] >= limits[stage]:
        if stage < 3:
            st["stage"] = stage + 1
            st["idle"] = 0
            msg = f"[{datetime.datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] backoff({name}): idle threshold hit, stepping up to {names[st['stage']]}\n"
        else:
            st["paused"] = True
            msg = f"[{datetime.datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] backoff({name}): idle at 30m x3, auto-paused\n"
        try:
            with open(log_file, "a", encoding="utf-8") as lf:
                lf.write(msg)
        except Exception:
            pass

with open(p, "w", encoding="utf-8") as f:
    json.dump(st, f)
PYEOF
WEOF

chmod +x "$WRAP"
bash -n "$WRAP"
echo "backoff-wrap.sh syntax OK"

UID_NUM="$(id -u)"
update_agent() {
  local LABEL="$1"
  local NAME="$2"
  local TARGET="$3"
  local LOG_FILE="$4"
  local PLIST="$HOME/Library/LaunchAgents/${LABEL}.plist"
  if [ ! -f "$PLIST" ]; then
    echo "SKIP missing $PLIST"
    return 0
  fi
  rm -f "$BASE/backoff-${NAME}.json"
  python3 - "$PLIST" "$WRAP" "$NAME" "$TARGET" "$LOG_FILE" <<'PYEOF'
import plistlib, sys
plist_path, wrap, name, target, log_file = sys.argv[1:6]
with open(plist_path, "rb") as f:
    d = plistlib.load(f)
d["ProgramArguments"] = ["/bin/bash", wrap, name, target, log_file]
d["StartInterval"] = 300
with open(plist_path, "wb") as f:
    plistlib.dump(d, f)
print("Wrapped", plist_path)
PYEOF
  launchctl bootout "gui/${UID_NUM}" "$PLIST" 2>/dev/null || true
  launchctl bootstrap "gui/${UID_NUM}" "$PLIST"
  echo "Reloaded $LABEL"
}

update_agent "com.assistant.agyfix" "agyfix" "$BASE/agy-fix.sh" "$BASE/agy-fix.log"
update_agent "com.assistant.autofix" "autofix" "$BASE/auto-fix.sh" "$BASE/auto-fix.log"
update_agent "com.assistant.autoaudit" "autoaudit" "$BASE/auto-audit.sh" "$BASE/auto-audit.log"
