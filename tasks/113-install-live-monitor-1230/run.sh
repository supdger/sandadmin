#!/usr/bin/env bash
set -euo pipefail

BASE="$HOME/agent-work/assistant"
mkdir -p "$BASE"
SCRIPT="$BASE/live-monitor.sh"
PLIST="$HOME/Library/LaunchAgents/com.assistant.livemonitor.plist"

cat <<'MON_EOF' > "$SCRIPT"
#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
STATE="$BASE/live-monitor-state.json"
HTML="$HOME/Desktop/sandadmin-live.html"
REPO="supdger/sandadmin"

python3 - "$BASE" "$STATE" "$HTML" "$REPO" <<'PYEOF'
import datetime
import html
import json
import os
import subprocess
import sys
import time

base, state_path, html_path, repo = sys.argv[1:5]

def run_cmd(cmd, timeout=30):
    try:
        p = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout)
        return p.returncode, p.stdout.strip(), p.stderr.strip()
    except Exception as e:
        return 1, "", str(e)

def notify(title, msg):
    t = title.replace('"', '\\"')
    m = msg.replace('"', '\\"')
    run_cmd(["osascript", "-e", 'display notification "%s" with title "%s"' % (m, t)], timeout=10)

# Load previous state
state = {"merged": [], "last_stall_alert": 0}
if os.path.exists(state_path):
    try:
        with open(state_path, "r", encoding="utf-8") as f:
            state = json.load(f)
    except Exception:
        pass

# Fetch PRs via gh (0 model quota, 0 Devin quota)
rc_open, out_open, err_open = run_cmd([
    "gh", "pr", "list", "-R", repo, "--state", "open", "--limit", "50",
    "--json", "number,title,headRefName,mergeable,statusCheckRollup,updatedAt,url"
])
rc_merged, out_merged, _ = run_cmd([
    "gh", "pr", "list", "-R", repo, "--state", "merged", "--limit", "40",
    "--json", "number,title,mergedAt,url"
])

open_prs = json.loads(out_open) if rc_open == 0 and out_open else []
merged_prs = json.loads(out_merged) if rc_merged == 0 and out_merged else []

# Focus on 1.x closing series (#249..#299 excluding #262)
def in_series(num):
    return num >= 249 and num != 262

series_open = sorted([p for p in open_prs if in_series(p["number"])], key=lambda x: x["number"])
series_merged = sorted([p for p in merged_prs if in_series(p["number"])], key=lambda x: x["number"])

merged_nums = sorted([p["number"] for p in series_merged])
prev_merged = set(state.get("merged", []))
newly_merged = [n for n in merged_nums if n not in prev_merged]

if prev_merged and newly_merged:
    nums_str = ", ".join(["#%d" % n for n in newly_merged])
    notify("SandAdmin PR 已合入", "%s 已合入 main，剩余 %d 张待合" % (nums_str, len(series_open)))
    if len(series_open) == 0:
        notify("SandAdmin 1.x 存量清零", "所有存量收尾 PR 已全部合入 main！")

state["merged"] = merged_nums

# Inspect local daemons and logs
def inspect_log(path):
    if not os.path.exists(path):
        return {"exists": False, "age_min": None, "tail": []}
    mtime = os.path.getmtime(path)
    age_min = int((time.time() - mtime) / 60)
    try:
        with open(path, "r", encoding="utf-8", errors="replace") as f:
            lines = [ln.rstrip("\n") for ln in f.readlines()[-12:]]
    except Exception:
        lines = []
    return {"exists": True, "age_min": age_min, "tail": lines}

audit_log = inspect_log(os.path.join(base, "auto-audit.log"))
fix_log = inspect_log(os.path.join(base, "auto-fix.log"))
_, ps_out, _ = run_cmd(["pgrep", "-af", "codex|agy|auto-audit|auto-fix"])
active_procs = [ln for ln in ps_out.splitlines() if ln and "live-monitor" not in ln and "pgrep" not in ln]

# Stall detection (>30 min no update on both logs while open PRs exist and no active codex/agy)
now_ts = time.time()
stalled = False
if len(series_open) > 0 and not active_procs:
    a_age = audit_log["age_min"] if audit_log["age_min"] is not None else 999
    f_age = fix_log["age_min"] if fix_log["age_min"] is not None else 999
    if min(a_age, f_age) >= 30:
        stalled = True
        if now_ts - state.get("last_stall_alert", 0) >= 3600:
            notify("SandAdmin 自动守护停摆告警", "已超过 30 分钟无日志更新，且还有 %d 张 PR 待合" % len(series_open))
            state["last_stall_alert"] = now_ts

with open(state_path, "w", encoding="utf-8") as f:
    json.dump(state, f, ensure_ascii=False, indent=2)

# Build PR status badge
def pr_status(p):
    mergeable = p.get("mergeable") or "UNKNOWN"
    checks = p.get("statusCheckRollup") or []
    passed = 0
    failed = 0
    pending = 0
    for c in checks:
        concl = (c.get("conclusion") or "").upper()
        st = (c.get("status") or "").upper()
        if concl in ("SUCCESS", "SKIPPED", "NEUTRAL"):
            passed += 1
        elif concl in ("FAILURE", "TIMED_OUT", "CANCELLED", "ACTION_REQUIRED"):
            failed += 1
        elif st in ("IN_PROGRESS", "QUEUED", "PENDING", "WAITING") or not concl:
            pending += 1
    total = len(checks)
    if mergeable == "CONFLICTING":
        return ("冲突待解", "#dc2626", "%d/%d 通过" % (passed, total))
    if failed > 0:
        return ("CI 失败(%d)" % failed, "#ea580c", "%d/%d 通过" % (passed, total))
    if pending > 0:
        return ("CI 运行中", "#2563eb", "%d/%d 通过" % (passed, total))
    if total > 0 and passed == total and mergeable == "MERGEABLE":
        return ("全绿待终审", "#16a34a", "%d/%d 全绿" % (passed, total))
    return ("检查中", "#6b7280", "%d/%d" % (passed, total))

now_str = datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S")
total_series = len(series_merged) + len(series_open)
pct = int((len(series_merged) * 100) / total_series) if total_series > 0 else 100

rows_html = []
for p in series_open:
    label, color, ci_txt = pr_status(p)
    rows_html.append(
        '<tr>'
        '<td><a href="%s" target="_blank">#%d</a></td>'
        '<td>%s</td>'
        '<td><span class="badge" style="background:%s">%s</span></td>'
        '<td>%s</td>'
        '<td>%s</td>'
        '</tr>' % (
            html.escape(p.get("url", "")),
            p["number"],
            html.escape(p.get("title", "")),
            color,
            html.escape(label),
            html.escape(ci_txt),
            html.escape((p.get("updatedAt") or "")[:19].replace("T", " "))
        )
    )

if not rows_html:
    rows_html.append('<tr><td colspan="5" style="text-align:center;color:#16a34a;font-weight:bold;">全部存量 PR 已清零合入 main！</td></tr>')

def fmt_age(info):
    if not info["exists"]:
        return "未生成日志"
    return "%d 分钟前更新" % info["age_min"]

banner_color = "#dc2626" if stalled else ("#16a34a" if active_procs else "#2563eb")
banner_text = (
    "告警：守护已超过 30 分钟无活动，请检查日志"
    if stalled else
    ("运行中：检测到 %d 个本机代理/守护进程正在工作" % len(active_procs) if active_procs else "待命中：本机定时守护正常（每 10-15 分钟自动巡检）")
)

page = """<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta http-equiv="refresh" content="30">
<title>SandAdmin 1.x 实时进度看板（零额度）</title>
<style>
body { font-family: -apple-system, BlinkMacSystemFont, "PingFang SC", sans-serif; background: #0f172a; color: #e2e8f0; margin: 0; padding: 24px; }
.wrap { max-width: 1100px; margin: 0 auto; }
h1 { margin: 0 0 8px 0; font-size: 22px; }
.sub { color: #94a3b8; font-size: 13px; margin-bottom: 16px; }
.banner { padding: 12px 16px; border-radius: 10px; font-weight: 600; margin-bottom: 16px; color: #fff; }
.cards { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 16px; }
.card { background: #1e293b; padding: 14px 16px; border-radius: 10px; }
.card .k { color: #94a3b8; font-size: 12px; }
.card .v { font-size: 24px; font-weight: 700; margin-top: 4px; }
.bar-bg { background: #334155; border-radius: 999px; height: 14px; overflow: hidden; margin-bottom: 20px; }
.bar-fg { background: #22c55e; height: 100%%; transition: width .3s; }
table { width: 100%%; border-collapse: collapse; background: #1e293b; border-radius: 10px; overflow: hidden; margin-bottom: 20px; }
th, td { padding: 10px 12px; border-bottom: 1px solid #334155; text-align: left; font-size: 13px; }
th { background: #0b1220; color: #94a3b8; }
a { color: #60a5fa; text-decoration: none; font-weight: 600; }
.badge { display: inline-block; padding: 2px 8px; border-radius: 999px; color: #fff; font-size: 12px; font-weight: 600; }
.logs { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
pre { background: #0b1220; padding: 12px; border-radius: 8px; font-size: 12px; overflow-x: auto; color: #cbd5e1; max-height: 260px; overflow-y: auto; }
</style>
</head>
<body>
<div class="wrap">
  <h1>SandAdmin 1.x 存量收尾实时看板（0 Devin 额度 / 0 模型额度）</h1>
  <div class="sub">最后刷新：%s（页面每 30 秒自动刷新，本机每 60 秒自动拉取 GitHub 状态并弹系统通知）</div>
  <div class="banner" style="background:%s">%s</div>
  <div class="cards">
    <div class="card"><div class="k">已合入 main</div><div class="v" style="color:#22c55e">%d 张</div></div>
    <div class="card"><div class="k">剩余待合</div><div class="v" style="color:#f59e0b">%d 张</div></div>
    <div class="card"><div class="k">验收员 (auto-audit)</div><div class="v" style="font-size:15px">%s</div></div>
    <div class="card"><div class="k">修车工 (auto-fix)</div><div class="v" style="font-size:15px">%s</div></div>
  </div>
  <div class="bar-bg"><div class="bar-fg" style="width:%d%%"></div></div>
  <table>
    <thead><tr><th>PR</th><th>标题</th><th>当前状态</th><th>CI 检查</th><th>最后更新 (UTC)</th></tr></thead>
    <tbody>%s</tbody>
  </table>
  <div class="logs">
    <div class="card"><div class="k">验收员最新日志 (auto-audit.log)</div><pre>%s</pre></div>
    <div class="card"><div class="k">修车工最新日志 (auto-fix.log)</div><pre>%s</pre></div>
  </div>
</div>
</body>
</html>
""" % (
    now_str,
    banner_color,
    html.escape(banner_text),
    len(series_merged),
    len(series_open),
    html.escape(fmt_age(audit_log)),
    html.escape(fmt_age(fix_log)),
    pct,
    "\n".join(rows_html),
    html.escape("\n".join(audit_log["tail"]) or "(暂无日志)"),
    html.escape("\n".join(fix_log["tail"]) or "(暂无日志)"),
)

tmp = html_path + ".tmp"
with open(tmp, "w", encoding="utf-8") as f:
    f.write(page)
os.replace(tmp, html_path)
PYEOF
MON_EOF

chmod +x "$SCRIPT"

cat <<PLIST_EOF > "$PLIST"
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key>
  <string>com.assistant.livemonitor</string>
  <key>ProgramArguments</key>
  <array>
    <string>/bin/bash</string>
    <string>${SCRIPT}</string>
  </array>
  <key>StartInterval</key>
  <integer>60</integer>
  <key>RunAtLoad</key>
  <true/>
  <key>StandardOutPath</key>
  <string>${BASE}/live-monitor.out.log</string>
  <key>StandardErrorPath</key>
  <string>${BASE}/live-monitor.err.log</string>
</dict>
</plist>
PLIST_EOF

launchctl unload "$PLIST" >/dev/null 2>&1 || true
launchctl load "$PLIST"
"$SCRIPT" || true

echo "=== launchctl status ==="
launchctl list | grep -E "com\.assistant\.(autoaudit|autofix|livemonitor|queue)" || true
ls -la "$HOME/Desktop/sandadmin-live.html" || true
