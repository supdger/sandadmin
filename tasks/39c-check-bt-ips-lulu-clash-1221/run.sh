#!/usr/bin/env bash
set -euo pipefail
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
OUT="$TASK_DIR/RESULT.md"

{
  echo "# 宝塔面板地址与 LuLu / Clash 拦截链路实查"
  echo ""
  echo "## 1. 本机直连 vs 代理实测"
  echo '```'
  echo "--- direct curl 112.6.94.40:21303 ---"
  curl -sS -I --noproxy '*' --max-time 6 "http://112.6.94.40:21303/c1adbc56" 2>&1 | head -n 15 || true
  echo "--- direct curl 27.223.31.83:19160 ---"
  curl -sS -k -I --noproxy '*' --max-time 6 "https://27.223.31.83:19160/2faff666" 2>&1 | head -n 15 || true
  echo "--- default curl (with env/system) 112.6.94.40:21303 ---"
  curl -sS -I --max-time 6 "http://112.6.94.40:21303/c1adbc56" 2>&1 | head -n 15 || true
  echo "--- default curl (with env/system) 27.223.31.83:19160 ---"
  curl -sS -k -I --max-time 6 "https://27.223.31.83:19160/2faff666" 2>&1 | head -n 15 || true
  echo "--- scutil --proxy ---"
  scutil --proxy 2>&1 || true
  echo "--- listening proxy ports ---"
  lsof -nP -iTCP -sTCP:LISTEN 2>/dev/null | grep -iE 'clash|mihomo|789|1080|proxy' | head -n 15 || true
  echo '```'
  echo ""
  echo "## 2. LuLu preferences.plist（完整内容）"
  echo '```'
  plutil -p /Library/Objective-See/LuLu/preferences.plist 2>&1 || true
  echo '```'
  echo ""
  echo "## 3. LuLu rules.plist 关键拦截规则排查"
  echo '```'
  python3 - <<'PY' || true
import plistlib, re
with open('/Library/Objective-See/LuLu/rules.plist', 'rb') as f:
    raw = f.read()
try:
    p = plistlib.loads(raw)
    print("plist type:", type(p), "keys:", len(p) if isinstance(p, dict) else len(p))
    if isinstance(p, dict):
        for k in list(p.keys()):
            if any(w in str(k).lower() for w in ['chrome', 'safari', 'edge', 'arc', 'brave', 'firefox', 'clash', 'mihomo', 'verge', 'curl', 'baidu', '112.6', '27.223', 'global', 'block']):
                print("KEY:", k)
except Exception as e:
    print("plistlib err:", e)
txt = raw.decode('latin1', errors='ignore')
for pat in ['112.6.94.40', '27.223.31.83', '21303', '19160', 'baidu', 'bt.cn', 'blockList', 'Chrome', 'Safari', 'mihomo', 'clash']:
    ms = [m.start() for m in re.finditer(re.escape(pat), txt, re.I)]
    if ms:
        print(f"MATCH {pat}: {len(ms)} times")
PY
  echo '```'
  echo ""
  echo "## 4. Clash Verge 活跃配置与规则"
  echo '```'
  CV="$HOME/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev"
  if [ -d "$CV" ]; then
    ls -la "$CV" 2>&1 | head -n 30 || true
    echo "--- verge.yaml ---"
    cat "$CV/verge.yaml" 2>/dev/null | head -n 80 || true
    echo "--- clash-verge.yaml rules/tun/dns ---"
    grep -n -iE "tun:|enable:|mode:|mixed-port:|REJECT|BLOCK|brightdata|baidu|112\.6|27\.223|GEOIP,CN|MATCH" "$CV/clash-verge.yaml" 2>/dev/null | head -n 60 || true
  fi
  echo '```'
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$OUT"
