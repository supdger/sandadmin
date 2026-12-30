#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
LA_DIR="$HOME/Library/LaunchAgents"
RETIRED="$BASE/retired-plists"
MASTER="$BASE/master-tick.sh"
QUEUE_PLIST="$LA_DIR/com.assistant.queue.plist"
UID_NUM="$(id -u)"

mkdir -p "$BASE" "$RETIRED"

# 1. Create single unified master dispatcher
cat > "$MASTER" <<'MEOF'
#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
WRAP="$BASE/backoff-wrap.sh"
STAMP_DIR="$BASE/master-stamps"
mkdir -p "$STAMP_DIR"

NOW=$(date +%s)

should_fire() {
  local KEY="$1"
  local INTERVAL="$2"
  local SF="$STAMP_DIR/${KEY}.ts"
  local LAST=0
  if [ -f "$SF" ]; then
    LAST=$(cat "$SF" 2>/dev/null || echo 0)
  fi
  if [ $((NOW - LAST)) -ge $((INTERVAL - 10)) ]; then
    echo "$NOW" > "$SF"
    return 0
  fi
  return 1
}

# Every 60s: live-monitor dashboard (fast, non-blocking)
if [ -x "$BASE/live-monitor.sh" ] && should_fire "livemonitor" 60; then
  nohup /bin/bash "$BASE/live-monitor.sh" </dev/null >/dev/null 2>&1 &
fi

# Every 5m: queue watcher + 1.x patrols (with adaptive backoff)
if should_fire "tick5m" 300; then
  if [ -x "$BASE/qwatch.sh" ]; then
    nohup /bin/bash "$BASE/qwatch.sh" </dev/null >> "$BASE/qwatch-launchd.log" 2>&1 &
  fi
  if [ -x "$WRAP" ]; then
    [ -x "$BASE/agy-fix.sh" ] && nohup /bin/bash "$WRAP" agyfix "$BASE/agy-fix.sh" "$BASE/agy-fix.log" </dev/null >/dev/null 2>&1 &
    [ -x "$BASE/auto-fix.sh" ] && nohup /bin/bash "$WRAP" autofix "$BASE/auto-fix.sh" "$BASE/auto-fix.log" </dev/null >/dev/null 2>&1 &
    [ -x "$BASE/auto-audit.sh" ] && nohup /bin/bash "$WRAP" autoaudit "$BASE/auto-audit.sh" "$BASE/auto-audit.log" </dev/null >/dev/null 2>&1 &
  fi
fi

# Every 20m: OA dedicated 1-way free SWE channel
if [ -x "$BASE/oa-free-runner.sh" ] && should_fire "oafree" 1200; then
  nohup /bin/bash "$BASE/oa-free-runner.sh" </dev/null >> "$BASE/oa-free-launchd.log" 2>&1 &
fi
MEOF

chmod +x "$MASTER"
bash -n "$MASTER"
echo "master-tick.sh syntax OK"

# 2. Bootout and retire EVERY assistant plist EXCEPT com.assistant.queue.plist
RETIRED_COUNT=0
for plist in "$LA_DIR"/com.assistant.*.plist "$LA_DIR"/com.supdger.assistant.*.plist; do
  [ -f "$plist" ] || continue
  bn=$(basename "$plist")
  if [ "$bn" = "com.assistant.queue.plist" ]; then
    continue
  fi
  launchctl bootout "gui/${UID_NUM}" "$plist" 2>/dev/null || true
  mv -f "$plist" "$RETIRED/$bn"
  echo "Retired plist: $bn"
  RETIRED_COUNT=$((RETIRED_COUNT + 1))
done
echo "Retired $RETIRED_COUNT separate LaunchAgent plist(s)"

# 3. Point com.assistant.queue.plist to master-tick.sh (60s tick)
python3 - "$QUEUE_PLIST" "$MASTER" <<'PYEOF'
import plistlib, sys
p, master = sys.argv[1], sys.argv[2]
with open(p, "rb") as f:
    d = plistlib.load(f)
d["ProgramArguments"] = ["/bin/bash", master]
d["StartInterval"] = 60
with open(p, "wb") as f:
    plistlib.dump(d, f)
print("Updated com.assistant.queue.plist to master-tick.sh (60s)")
PYEOF

echo "=== Remaining com.assistant.* plists in LaunchAgents ==="
ls -1 "$LA_DIR"/com.assistant.*.plist 2>/dev/null || echo "(none)"

# 4. Reload com.assistant.queue after 12s delay so runjob.sh finishes pushing this result cleanly
nohup /bin/sh -c "sleep 12; launchctl bootout gui/${UID_NUM} '${QUEUE_PLIST}' 2>/dev/null || true; launchctl bootstrap gui/${UID_NUM} '${QUEUE_PLIST}'" </dev/null >/dev/null 2>&1 &
echo "Scheduled clean reload of single com.assistant.queue LaunchAgent"
