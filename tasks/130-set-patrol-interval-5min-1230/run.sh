#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

UID_NUM="$(id -u)"
for name in com.assistant.agyfix com.assistant.autofix com.assistant.autoaudit; do
  PLIST="$HOME/Library/LaunchAgents/${name}.plist"
  if [ ! -f "$PLIST" ]; then
    echo "SKIP missing $PLIST"
    continue
  fi
  python3 - "$PLIST" <<'PYEOF'
import plistlib, sys
p = sys.argv[1]
with open(p, "rb") as f:
    d = plistlib.load(f)
d["StartInterval"] = 300
with open(p, "wb") as f:
    plistlib.dump(d, f)
print("Set StartInterval=300 in", p)
PYEOF
  launchctl bootout "gui/${UID_NUM}" "$PLIST" 2>/dev/null || true
  launchctl bootstrap "gui/${UID_NUM}" "$PLIST"
  echo "Reloaded $name"
done
