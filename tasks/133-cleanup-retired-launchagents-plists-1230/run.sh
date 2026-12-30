#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
RETIRED="$BASE/retired-plists"
WRAP="$BASE/backoff-wrap.sh"
LA_DIR="$HOME/Library/LaunchAgents"
UID_NUM="$(id -u)"

mkdir -p "$RETIRED"

# Current active set only
is_keep() {
  case "$1" in
    com.assistant.queue.plist|com.assistant.livemonitor.plist|com.assistant.agyfix.plist|com.assistant.autofix.plist|com.assistant.autoaudit.plist|com.assistant.oafree.plist)
      return 0 ;;
    *)
      return 1 ;;
  esac
}

REMOVED=0
for plist in "$LA_DIR"/com.assistant.*.plist "$LA_DIR"/com.supdger.assistant.*.plist; do
  [ -f "$plist" ] || continue
  bn=$(basename "$plist")
  if ! is_keep "$bn"; then
    launchctl bootout "gui/${UID_NUM}" "$plist" 2>/dev/null || true
    mv -f "$plist" "$RETIRED/$bn"
    echo "Retired obsolete LaunchAgent: $bn"
    REMOVED=$((REMOVED + 1))
  fi
done
echo "Total obsolete LaunchAgents retired: $REMOVED"

# Upgrade backoff-wrap.sh so auto-pause also moves the plist out of ~/Library/LaunchAgents/
if [ -f "$WRAP" ]; then
  python3 - "$WRAP" <<'PYEOF'
import sys
p = sys.argv[1]
with open(p, "r", encoding="utf-8") as f:
    s = f.read()

old_line = '                subprocess.run(["launchctl", "bootout", f"gui/{os.getuid()}", plist_path], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)'
new_lines = '''                subprocess.run(["launchctl", "bootout", f"gui/{os.getuid()}", plist_path], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
                retired_dir = os.path.expanduser("~/agent-work/assistant/retired-plists")
                os.makedirs(retired_dir, exist_ok=True)
                try:
                    os.replace(plist_path, os.path.join(retired_dir, os.path.basename(plist_path)))
                except OSError:
                    pass'''

if "retired-plists" not in s and old_line in s:
    s = s.replace(old_line, new_lines, 1)
    with open(p, "w", encoding="utf-8") as f:
        f.write(s)
    print("Upgraded backoff-wrap.sh to remove plist from LaunchAgents on auto-pause")
else:
    print("backoff-wrap.sh already upgraded or hook not matched")
PYEOF
  bash -n "$WRAP"
fi

echo "=== Remaining com.assistant.* LaunchAgents ==="
ls -1 "$LA_DIR"/com.assistant.*.plist 2>/dev/null || echo "(none)"
