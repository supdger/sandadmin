#!/usr/bin/env bash
set -euo pipefail
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
OUT="$TASK_DIR/RESULT.md"

{
  echo "# 本机 LuLu 与代理规则排查结果（百度 / 宝塔）"
  echo ""
  echo "## 1. 实测网络连通性（当前环境）"
  echo '```'
  echo "--- curl baidu.com ---"
  curl -sSI --max-time 8 https://www.baidu.com 2>&1 | head -n 10 || true
  echo "--- curl bt.cn ---"
  curl -sSI --max-time 8 https://www.bt.cn 2>&1 | head -n 10 || true
  echo "--- env proxy ---"
  env | grep -iE 'proxy|http' || true
  echo '```'
  echo ""
  echo "## 2. LuLu 偏好设置与黑名单配置"
  echo '```'
  defaults read com.objective-see.lulu.app 2>&1 || echo "(no defaults for com.objective-see.lulu.app)"
  ls -la /Library/Objective-See/LuLu/ 2>&1 || echo "(cannot list /Library/Objective-See/LuLu)"
  echo '```'
  echo ""
  echo "## 3. LuLu 规则文件排查（搜索 baidu / bt.cn / block / 浏览器）"
  echo '```'
  if [ -r /Library/Objective-See/LuLu/rules.plist ]; then
    plutil -convert json -o /tmp/lulu-rules-inspect.json /Library/Objective-See/LuLu/rules.plist 2>&1 || true
    python3 - <<'PY' || true
import json
with open('/tmp/lulu-rules-inspect.json') as f:
    data = json.load(f)
print(f"Top-level keys: {len(data)}")
hits = []
for k, v in (data.items() if isinstance(data, dict) else []):
    rules = v if isinstance(v, list) else [v]
    for r in rules:
        if not isinstance(r, dict):
            continue
        action = r.get('action')
        s = json.dumps(r, ensure_ascii=False)
        if action == 0 or any(w in s.lower() for w in ['baidu', 'bt.cn', 'baota', 'chrome', 'safari', 'edge', 'arc', 'clash', 'mihomo']):
            hits.append((k, action, r.get('endpointAddr'), r.get('endpointPort'), r.get('name'), r.get('path')))
for h in hits[:60]:
    print(h)
PY
    rm -f /tmp/lulu-rules-inspect.json
  else
    echo "(/Library/Objective-See/LuLu/rules.plist 不可读或不存在)"
  fi
  echo '```'
  echo ""
  echo "## 4. 代理规则（Clash/Mihomo/FlClash）排查是否误杀 baidu / bt.cn"
  echo '```'
  for d in "$HOME/.config/clash" "$HOME/.config/mihomo" "$HOME/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev" "$HOME/Library/Application Support/flclash"; do
    if [ -d "$d" ]; then
      echo "Found proxy dir: $d"
      grep -rn -iE "baidu|bt\.cn|baota" "$d" 2>/dev/null | head -n 30 || true
    fi
  done
  echo '```'
  echo ""
  echo "## 5. 队列中 37 / 39 当前状态"
  echo '```'
  for j in 37-swe-oa-03b051-03b053-project-preliminary-1221 39-fix-mac-lulu-baidu-bt-1221; do
    echo "=== $j ==="
    tail -n 5 "$HOME/agent-work/assistant/$j/status.log" 2>/dev/null || echo "(no status.log)"
    tail -n 8 "$HOME/agent-work/assistant/$j/run.log" 2>/dev/null || echo "(no run.log)"
  done
  echo '```'
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$OUT"
