#!/usr/bin/env bash
set -euo pipefail

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/live-monitor.sh"

if [ ! -f "$SCRIPT" ]; then
  echo "live-monitor.sh not found"
  exit 1
fi

python3 - "$SCRIPT" <<'PYEOF'
import sys

path = sys.argv[1]
with open(path, "r", encoding="utf-8") as f:
    src = f.read()

# 1. Add executor inspection helper right after active_procs calculation
old_procs = '''_, ps_out, _ = run_cmd(["pgrep", "-af", "codex|agy|devin.*--model|auto-audit|auto-fix"])
active_procs = [ln for ln in ps_out.splitlines() if ln and "live-monitor" not in ln and "pgrep" not in ln]'''

new_procs = '''_, ps_out, _ = run_cmd(["pgrep", "-af", "codex|agy|devin.*--model|devin.*-p|auto-audit|auto-fix"])
active_procs = [ln for ln in ps_out.splitlines() if ln and "live-monitor" not in ln and "pgrep" not in ln]

def scan_recent_logs(glob_dir, prefix, limit=5):
    items = []
    if not os.path.isdir(glob_dir):
        return items
    try:
        files = [os.path.join(glob_dir, fn) for fn in os.listdir(glob_dir) if fn.startswith(prefix) and fn.endswith(".log")]
        files.sort(key=lambda p: os.path.getmtime(p), reverse=True)
        for fp in files[:limit]:
            age = int((time.time() - os.path.getmtime(fp)) / 60)
            last_ln = ""
            try:
                with open(fp, "r", encoding="utf-8", errors="replace") as lf:
                    lns = [x.strip() for x in lf.readlines() if x.strip()]
                    last_ln = lns[-1][:140] if lns else "(空日志)"
            except Exception:
                pass
            items.append((os.path.basename(fp), age, last_ln))
    except Exception:
        pass
    return items

work_root = os.path.join(base, "auto-fix-work")
cloud_dir = os.path.expanduser("~/Desktop/cloud-tasks")
cloud_posted_dir = os.path.join(cloud_dir, "已贴出")

def list_md(d):
    if not os.path.isdir(d):
        return []
    return sorted([fn for fn in os.listdir(d) if fn.endswith(".md")])

local_procs = [p for p in active_procs if "devin/bin/devin" in p or "devin --model" in p]
gpt_procs = [p for p in active_procs if "codex" in p.lower()]
agy_procs = [p for p in active_procs if "/agy" in p or " agy " in p]

def fmt_exec_card(title, subtitle, procs, recent_logs, extra_html=""):
    st_badge = ('<span class="badge" style="background:#16a34a">运行中 (%d)</span>' % len(procs)) if procs else '<span class="badge" style="background:#475569">空闲待命</span>'
    proc_txt = "\n".join(procs[:6]) if procs else "(当前无活跃进程)"
    log_lis = []
    for fn, age, last_ln in recent_logs:
        log_lis.append('<li><strong>%s</strong>（%d 分钟前）：<span class="tiny">%s</span></li>' % (html.escape(fn), age, html.escape(last_ln)))
    logs_html = ('<ul style="margin:8px 0 0 18px;padding:0;font-size:12px;">' + "".join(log_lis) + '</ul>') if log_lis else '<div class="tiny" style="margin-top:6px;">暂无近期任务日志</div>'
    return (
        '<div class="card" style="margin-bottom:12px;">'
        '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">'
        '<div><strong style="font-size:15px;">%s</strong> <span class="tiny">%s</span></div>'
        '%s</div>'
        '<pre style="max-height:110px;margin:6px 0;">%s</pre>'
        '%s%s</div>'
    ) % (html.escape(title), html.escape(subtitle), st_badge, html.escape(proc_txt), logs_html, extra_html)

audit_sol_lines = [( "auto-audit.log", audit_log["age_min"] or 0, ln ) for ln in audit_log["tail"] if "Sol" in ln or "MERGED" in ln or "REJECTED" in ln][-4:]
audit_neon_lines = [( "auto-audit.log", audit_log["age_min"] or 0, ln ) for ln in audit_log["tail"] if "Neon" in ln][-3:]

local_logs = scan_recent_logs(work_root, "sonnet56-", 5)
agy_logs = scan_recent_logs(work_root, "neon-", 4) + scan_recent_logs(work_root, "claude-", 4) + audit_neon_lines

cloud_pending = list_md(cloud_dir)
cloud_posted = list_md(cloud_posted_dir)
cloud_extra = (
    '<div style="font-size:13px;margin-top:6px;">'
    '<div>待贴出云端稿（<code>Desktop/cloud-tasks/</code>，%d 份）：%s</div>'
    '<div style="margin-top:4px;">已贴出归档（<code>已贴出/</code>，%d 份）：%s</div>'
    '<div class="tiny" style="margin-top:8px;">说明：为保持零 Devin 额度，本机看板不轮询云端 API；查看云端实时运行会话请直接点 <a href="https://app.devin.ai/sessions" target="_blank">打开 Devin 云端会话列表</a>。</div>'
    '</div>'
) % (
    len(cloud_pending), html.escape(", ".join(cloud_pending[:12]) or "无"),
    len(cloud_posted), html.escape(", ".join(cloud_posted[-10:]) or "无")
)

executors_html = (
    fmt_exec_card("1. Devin Local（本机 Devin CLI）", "用途：免费 SWE 跑 OA，Claude Sonnet 5.6 专啃 Sol 打回硬骨头", local_procs, local_logs) +
    fmt_exec_card("2. GPT CLI（Codex / Sol）", "用途：全线核心 PR 独立终审与安全/双库把关", gpt_procs, audit_sol_lines) +
    fmt_exec_card("3. Antigravity CLI（Gemini 4 Neon + Claude 5.5 顶班）", "用途：自动解冲突、常规红测返修与外围 PR 终审", agy_procs, agy_logs) +
    '<div class="card" style="margin-bottom:12px;">'
    '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">'
    '<div><strong style="font-size:15px;">4. Devin 云端（Cloud 免费位）</strong> <span class="tiny">用途：手动贴出并行返修（0 额度本地追踪）</span></div>'
    '<a class="badge" style="background:#2563eb" href="https://app.devin.ai/sessions" target="_blank">打开云端列表</a></div>'
    + cloud_extra + '</div>'
)'''

if old_procs not in src:
    print("ERROR: old_procs not found")
    sys.exit(1)
src = src.replace(old_procs, new_procs, 1)

# 2. Add 4th tab button
old_btn = '''    <button class="tab-btn" data-tab="oa" onclick="switchTab('oa')">OA 与空间功能模块（代码约 %d%%）</button>
  </div>'''
new_btn = '''    <button class="tab-btn" data-tab="oa" onclick="switchTab('oa')">OA 与空间功能模块（代码约 %d%%）</button>
    <button class="tab-btn" data-tab="executors" onclick="switchTab('executors')">执行器状态（Local / GPT / AGY / 云端）</button>
  </div>'''
if old_btn not in src:
    print("ERROR: old_btn not found")
    sys.exit(1)
src = src.replace(old_btn, new_btn, 1)

# 3. Add 4th tab pane right before </div>\n<script>
old_end = '''    <table>
      <thead><tr><th>仓库</th><th>PR</th><th>标题</th><th>状态</th></tr></thead>
      <tbody>%s</tbody>
    </table>
  </div>
</div>
<script>'''
new_end = '''    <table>
      <thead><tr><th>仓库</th><th>PR</th><th>标题</th><th>状态</th></tr></thead>
      <tbody>%s</tbody>
    </table>
  </div>

  <div id="pane-executors" class="tab-pane">
    <h2>四大执行器实时状态（Local / GPT CLI / Antigravity CLI / 云端）</h2>
    %s
  </div>
</div>
<script>'''
if old_end not in src:
    print("ERROR: old_end not found")
    sys.exit(1)
src = src.replace(old_end, new_end, 1)

# 4. Allow 'executors' in JS saved tab list
src = src.replace("['prs', 'sandadmin', 'oa']", "['prs', 'sandadmin', 'oa', 'executors']", 1)

# 5. Append executors_html to format tuple
old_tuple_end = '''    "\\n".join(oa_mod_rows),
    "\\n".join(oa_pr_rows),
)'''
new_tuple_end = '''    "\\n".join(oa_mod_rows),
    "\\n".join(oa_pr_rows),
    executors_html,
)'''
if old_tuple_end not in src:
    print("ERROR: old_tuple_end not found")
    sys.exit(1)
src = src.replace(old_tuple_end, new_tuple_end, 1)

with open(path, "w", encoding="utf-8") as f:
    f.write(src)

print("Successfully upgraded live-monitor.sh with 4th tab (executors)")
PYEOF

chmod +x "$SCRIPT"
"$SCRIPT" || true
ls -la "$HOME/Desktop/sandadmin-live.html" || true
