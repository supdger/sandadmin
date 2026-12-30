#!/usr/bin/env bash
set -euo pipefail
BASE="$HOME/agent-work/assistant"
mkdir -p "$BASE"
SCRIPT="$BASE/live-monitor.sh"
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
import re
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

def fetch_prs(target_repo, pr_state, limit=50):
    fields = "number,title,headRefName,mergeable,statusCheckRollup,updatedAt,url" if pr_state == "open" else "number,title,mergedAt,url"
    rc, out, _ = run_cmd([
        "gh", "pr", "list", "-R", target_repo, "--state", pr_state, "--limit", str(limit),
        "--json", fields
    ], timeout=25)
    if rc == 0 and out:
        try:
            return json.loads(out)
        except Exception:
            return []
    return []

state = {"merged": [], "last_stall_alert": 0}
if os.path.exists(state_path):
    try:
        with open(state_path, "r", encoding="utf-8") as f:
            state = json.load(f)
    except Exception:
        pass

open_prs = fetch_prs(repo, "open", 50)
merged_prs = fetch_prs(repo, "merged", 50)
oa_open = fetch_prs("supdger/sand-oa", "open", 30)
oa_merged = fetch_prs("supdger/sand-oa", "merged", 30)
sp_open = fetch_prs("supdger/sand-spatial", "open", 20)
sp_merged = fetch_prs("supdger/sand-spatial", "merged", 20)

def in_series(num):
    return num >= 249 and num != 262

series_open = sorted([p for p in open_prs if in_series(p["number"])], key=lambda x: x["number"])
series_merged = sorted([p for p in merged_prs if in_series(p["number"])], key=lambda x: x["number"])

merged_set = set(p["number"] for p in series_merged)
open_map = {p["number"]: p for p in series_open}

merged_nums = sorted(list(merged_set))
prev_merged = set(state.get("merged", []))
newly_merged = [n for n in merged_nums if n not in prev_merged]

if prev_merged and newly_merged:
    nums_str = ", ".join(["#%d" % n for n in newly_merged])
    notify("SandAdmin PR 已合入", "%s 已合入 main，剩余 %d 张待合" % (nums_str, len(series_open)))
    if len(series_open) == 0:
        notify("SandAdmin 1.x 存量清零", "所有存量收尾 PR 已全部合入 main！")

state["merged"] = merged_nums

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
_, ps_out, _ = run_cmd(["pgrep", "-af", "codex|agy|devin.*--model|devin.*-p|auto-audit|auto-fix"])
active_procs = [ln for ln in ps_out.splitlines() if ln and "live-monitor" not in ln and "pgrep" not in ln]

now_ts = time.time()
stalled = False
if len(series_open) > 0 and not active_procs:
    a_age = audit_log["age_min"] if audit_log["age_min"] is not None else 999
    f_age = fix_log["age_min"] if fix_log["age_min"] is not None else 999
    if min(a_age, f_age) >= 30:
        stalled = True
        if now_ts - state.get("last_stall_alert", 0) >= 3600:
            notify("自动守护停摆告警", "已超过 30 分钟无日志更新，且还有 %d 张 PR 待合" % len(series_open))
            state["last_stall_alert"] = now_ts

with open(state_path, "w", encoding="utf-8") as f:
    json.dump(state, f, ensure_ascii=False, indent=2)

def pr_status(p):
    mergeable = p.get("mergeable") or "UNKNOWN"
    checks = p.get("statusCheckRollup") or []
    passed = failed = pending = 0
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

# Tab 1: PR live rows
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
    rows_html.append('<tr><td colspan="5" style="text-align:center;color:#22c55e;font-weight:bold;">全部存量收尾 PR 已清零合入 main！</td></tr>')

# Tab 2: SandAdmin 1.x Feature Modules
def calc_mod_pct(base_pct, pr_weights):
    pct = base_pct
    for pr_num, gain in pr_weights:
        if pr_num in merged_set:
            pct += gain
    return min(100, pct)

def pr_badges(pr_nums):
    out = []
    for n in pr_nums:
        url = "https://github.com/%s/pull/%d" % (repo, n)
        if n in merged_set:
            out.append('<a class="chip chip-done" href="%s" target="_blank">#%d 已合</a>' % (url, n))
        elif n in open_map:
            lbl, col, _ = pr_status(open_map[n])
            out.append('<a class="chip" style="background:%s" href="%s" target="_blank">#%d %s</a>' % (col, url, n, html.escape(lbl)))
        else:
            out.append('<a class="chip chip-muted" href="%s" target="_blank">#%d</a>' % (url, n))
    return " ".join(out) if out else '<span style="color:#94a3b8">无待合 PR</span>'

sa_modules = [
    {"name": "Webman 常驻内存内核与双库数据层", "items": "6/34 核心项", "weight": 20, "pct": calc_mod_pct(85, [(261, 15)]), "prs": [261], "note": "双库底座、双模路径(#254)、压测(#270)与安全依赖(#281)已合 main；收尾项为生产稳定性(#261)。"},
    {"name": "后台认证、RBAC 权限与基础管理模块", "items": "8/34 核心项", "weight": 19, "pct": calc_mod_pct(88, [(278, 12)]), "prs": [278], "note": "安全矩阵(#250)、前端清退 AI(#268)、中文交互与种子(#273/#275)已合；收尾项为 6 大系统模块闭环(#278)。"},
    {"name": "内置开发 MCP 与生产受控 MCP", "items": "5/34 核心项", "weight": 18, "pct": calc_mod_pct(45, [(280, 10)]), "prs": [279, 280], "note": "共享契约(#279)与本地开发 stdio(#280)已就绪；剩余 3 块：确定性 CRUD 生成器、网页确认台、生产只读 MCP（优先借 tinywan/webman-mcp，精力放后台前端 MCP）。"},
    {"name": "插件运行时引擎与生命周期", "items": "5/34 核心项", "weight": 15, "pct": calc_mod_pct(55, [(251, 10), (252, 5), (253, 5), (255, 5), (258, 5), (259, 5), (260, 5), (264, 5)]), "prs": [251, 252, 253, 255, 258, 259, 260, 264], "note": "全局契约与前端注册/脚手架已合；后端 8 张生命周期核心单代码已齐，正在逐张审合（#251 解锁 #252/#253）。"},
    {"name": "开箱即用安装向导与生产部署体系", "items": "5/34 核心项", "weight": 13, "pct": 90, "prs": [272, 277], "note": "安装向导、一键部署交付包(#272)与开源发行基线(#277)已合 main；差最终干净真机安装终验。"},
    {"name": "工程规范、安全合规、TypePHP 与四道关验收", "items": "5/34 核心项", "weight": 15, "pct": calc_mod_pct(70, [(269, 10), (276, 10)]), "prs": [269, 276], "note": "黑盒与 E2E(#266/#267)已合；清完 #269/#276 后做真实 TypePHP 编译器试编与干净真机四道关总验。"},
]
sa_total_pct = int(round(sum(m["weight"] * m["pct"] for m in sa_modules) / 100.0))

sa_rows = []
for m in sa_modules:
    bar_col = "#22c55e" if m["pct"] >= 85 else ("#3b82f6" if m["pct"] >= 60 else "#f59e0b")
    sa_rows.append(
        '<tr>'
        '<td><strong>%s</strong><div class="tiny">%s</div></td>'
        '<td>%d%%</td>'
        '<td style="min-width:140px"><div class="mbar-bg"><div class="mbar-fg" style="width:%d%%;background:%s"></div></div><div class="tiny">%d%%</div></td>'
        '<td>%s</td>'
        '<td>%s</td>'
        '</tr>' % (html.escape(m["name"]), html.escape(m["items"]), m["weight"], m["pct"], bar_col, m["pct"], pr_badges(m["prs"]), html.escape(m["note"]))
    )

# Tab 3: OA Feature Modules + Live PRs
oa_modules = [
    ("不动产与空间租赁（含项目前期）", "4/63 业务", 11, 45, "sand-oa PR #4 已补齐租赁台账、四视图与到期提醒；项目前期资料与团队角色待补，sand-spatial 空间树与楼层 SVG 平面图协同联调。"),
    ("合同与成本管理", "3/63 业务", 8, 75, "PR #5/#6 已交齐合同模板、合约规划、成本合同与盖章自动归档，待合入 main 与 sh-demo 真机验收。"),
    ("资金付款与实付核算", "3/63 业务", 7, 75, "PR #7 已交齐合同/非合同付款申请、审批门禁、分次实付、冲正与余额校验，待合入 main 与真机验收。"),
    ("行政办公与资料督办", "26/63 业务", 21, 15, "党建与信息公告推进中；资料目录双权、督办、金宏、会务模块待按序铺开。"),
    ("人事与考勤管理", "19/63 业务", 18, 2, "已复用宿主用户组织底座；员工档案、人才库、培训、考勤请休假与月报待开发。"),
    ("招采、往来单位与合同启动", "8/63 业务", 8, 10, "往来单位名录已随 PR #5 落地；采购需求、招标结果、联合看板与合同审批启动待开发。"),
    ("基础平台与跨模块引擎基建（含 sand-spatial）", "跨模块基建", 20, 45, "空间层级与工作流引擎已有基础代码，待 1.x 核心合龙后在 sh-demo 统一安装联调。"),
    ("公共约束与交付验收", "27/27 公共约束", 7, 30, "认证、RBAC、日志已有底座；性能、可靠性与正式部署验收待收口。"),
]
oa_weighted_pct = int(round(sum(w * p for _, _, w, p, _ in oa_modules) / 100.0))

oa_mod_rows = []
for name, items, weight, mpct, note in oa_modules:
    bar_col = "#22c55e" if mpct >= 70 else ("#3b82f6" if mpct >= 35 else "#f59e0b")
    oa_mod_rows.append(
        '<tr>'
        '<td><strong>%s</strong><div class="tiny">%s</div></td>'
        '<td>%d%%</td>'
        '<td style="min-width:140px"><div class="mbar-bg"><div class="mbar-fg" style="width:%d%%;background:%s"></div></div><div class="tiny">约 %d%%</div></td>'
        '<td>%s</td>'
        '</tr>' % (html.escape(name), html.escape(items), weight, mpct, bar_col, mpct, html.escape(note))
    )

oa_pr_rows = []
for repo_tag, plist, st_lbl, col in [
    ("sand-oa", oa_open, "待合入", "#2563eb"),
    ("sand-spatial", sp_open, "待合入", "#2563eb"),
    ("sand-oa", oa_merged[:8], "已合 main", "#16a34a"),
    ("sand-spatial", sp_merged[:8], "已合 main", "#16a34a"),
]:
    for p in plist:
        oa_pr_rows.append(
            '<tr><td>%s</td><td><a href="%s" target="_blank">#%d</a></td><td>%s</td><td><span class="badge" style="background:%s">%s</span></td></tr>' % (
                html.escape(repo_tag), html.escape(p.get("url", "")), p["number"], html.escape(p.get("title", "")), col, html.escape(st_lbl)
            )
        )
if not oa_pr_rows:
    oa_pr_rows.append('<tr><td colspan="4" style="text-align:center;color:#94a3b8;">暂未拉取到 sand-oa / sand-spatial PR 记录</td></tr>')

# Tab 4: Executors + exact model badges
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

def extract_models(procs, default_model):
    found = []
    for p in procs:
        m = re.search(r"--model[= ]+([^ ]+)", p)
        if m:
            found.append(m.group(1))
    return ", ".join(sorted(set(found))) if found else default_model

def read_txt(p, fallback):
    try:
        with open(p, "r", encoding="utf-8") as rf:
            v = rf.read().strip()
            return v or fallback
    except Exception:
        return fallback

def list_md(d):
    if not os.path.isdir(d):
        return []
    return sorted([fn for fn in os.listdir(d) if fn.endswith(".md")])

work_root = os.path.join(base, "auto-fix-work")
cloud_dir = os.path.expanduser("~/Desktop/cloud-tasks")
cloud_posted_dir = os.path.join(cloud_dir, "已贴出")

local_procs = [p for p in active_procs if "devin/bin/devin" in p or "devin --model" in p]
gpt_procs = [p for p in active_procs if "codex" in p.lower()]
agy_procs = [p for p in active_procs if "/agy" in p or " agy " in p]

local_cfg_model = read_txt(os.path.join(base, "local-sonnet56-model.txt"), "claude-sonnet-5-6 (medium) / 免费 SWE-2.1")
agy_fb_model = read_txt(os.path.join(base, "agy-fallback-model.txt"), "claude-sonnet-5-5")

def fmt_exec_card(title, subtitle, procs, recent_logs, default_model):
    model_str = extract_models(procs, default_model)
    st_badge = ('<span class="badge" style="background:#7c3aed;margin-right:6px;">模型：%s</span>' % html.escape(model_str)) + (
        ('<span class="badge" style="background:#16a34a">运行中 (%d)</span>' % len(procs)) if procs else '<span class="badge" style="background:#475569">空闲待命</span>'
    )
    proc_txt = "\n".join(procs[:6]) if procs else "(当前无活跃进程)"
    log_lis = []
    for fn, age, last_ln in recent_logs:
        log_lis.append('<li><strong>%s</strong>（%d 分钟前）：<span class="tiny">%s</span></li>' % (html.escape(fn), age, html.escape(last_ln)))
    logs_html = ('<ul style="margin:8px 0 0 18px;padding:0;font-size:12px;">' + "".join(log_lis) + '</ul>') if log_lis else '<div class="tiny" style="margin-top:6px;">暂无近期任务日志</div>'
    return (
        '<div class="card" style="margin-bottom:12px;">'
        '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;flex-wrap:wrap;gap:6px;">'
        '<div><strong style="font-size:15px;">%s</strong> <span class="tiny">%s</span></div>'
        '<div>%s</div></div>'
        '<pre style="max-height:110px;margin:6px 0;">%s</pre>'
        '%s</div>'
    ) % (html.escape(title), html.escape(subtitle), st_badge, html.escape(proc_txt), logs_html)

audit_sol_lines = [("auto-audit.log", audit_log["age_min"] or 0, ln) for ln in audit_log["tail"] if "Sol" in ln or "MERGED" in ln or "REJECTED" in ln][-4:]
audit_neon_lines = [("auto-audit.log", audit_log["age_min"] or 0, ln) for ln in audit_log["tail"] if "Neon" in ln][-3:]
local_logs = scan_recent_logs(work_root, "sonnet56-", 5)
agy_logs = scan_recent_logs(work_root, "neon-", 4) + scan_recent_logs(work_root, "claude-", 4) + audit_neon_lines

cloud_pending = list_md(cloud_dir)
cloud_posted = list_md(cloud_posted_dir)
cloud_card = (
    '<div class="card" style="margin-bottom:12px;">'
    '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;flex-wrap:wrap;gap:6px;">'
    '<div><strong style="font-size:15px;">4. Devin 云端（Cloud 免费位）</strong> <span class="tiny">用途：手动贴出并行返修（本地零额度追踪）</span></div>'
    '<div><span class="badge" style="background:#7c3aed;margin-right:6px;">模型：free-for-teams (0 ACU)</span>'
    '<a class="badge" style="background:#2563eb" href="https://app.devin.ai/sessions" target="_blank">打开云端列表</a></div></div>'
    '<div style="font-size:13px;margin-top:6px;">'
    '<div>待贴出云端稿（<code>Desktop/cloud-tasks/</code>，%d 份）：%s</div>'
    '<div style="margin-top:4px;">已贴出归档（<code>已贴出/</code>，%d 份）：%s</div>'
    '</div></div>'
) % (len(cloud_pending), html.escape(", ".join(cloud_pending[:12]) or "无"), len(cloud_posted), html.escape(", ".join(cloud_posted[-10:]) or "无"))

executors_html = (
    fmt_exec_card("1. Devin Local（本机 Devin CLI）", "用途：免费 SWE 跑 OA，Claude Sonnet 5.6 专啃 Sol 打回硬骨头", local_procs, local_logs, local_cfg_model) +
    fmt_exec_card("2. GPT CLI（Codex / Sol）", "用途：全线核心 PR 独立终审与安全/双库把关", gpt_procs, audit_sol_lines, "gpt-6.2-sol (high)") +
    fmt_exec_card("3. Antigravity CLI（Gemini 4 Neon + Claude 5.5 顶班）", "用途：自动解冲突、常规红测返修与外围 PR 终审", agy_procs, agy_logs, "gemini-4-neon-medium / 顶班: " + agy_fb_model) +
    cloud_card
)

def fmt_age(info):
    return "未生成日志" if not info["exists"] else ("%d 分钟前更新" % info["age_min"])

now_str = datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S")
total_series = len(series_merged) + len(series_open)
pr_pct = int((len(series_merged) * 100) / total_series) if total_series > 0 else 100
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
<title>实时进度看板</title>
<style>
body { font-family: -apple-system, BlinkMacSystemFont, "PingFang SC", sans-serif; background: #0f172a; color: #e2e8f0; margin: 0; padding: 24px; }
.wrap { max-width: 1160px; margin: 0 auto; }
h1 { margin: 0 0 6px 0; font-size: 22px; }
.sub { color: #94a3b8; font-size: 13px; margin-bottom: 14px; }
.tabs { display: flex; gap: 8px; margin-bottom: 16px; border-bottom: 1px solid #334155; padding-bottom: 10px; flex-wrap: wrap; }
.tab-btn { background: #1e293b; color: #cbd5e1; border: 1px solid #334155; padding: 9px 16px; border-radius: 8px; cursor: pointer; font-size: 14px; font-weight: 600; }
.tab-btn.active { background: #2563eb; color: #fff; border-color: #3b82f6; }
.tab-pane { display: none; }
.tab-pane.active { display: block; }
.banner { padding: 11px 16px; border-radius: 10px; font-weight: 600; margin-bottom: 16px; color: #fff; font-size: 14px; }
.cards { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 16px; }
.card { background: #1e293b; padding: 14px 16px; border-radius: 10px; }
.card .k { color: #94a3b8; font-size: 12px; }
.card .v { font-size: 24px; font-weight: 700; margin-top: 4px; }
.bar-bg { background: #334155; border-radius: 999px; height: 14px; overflow: hidden; margin-bottom: 18px; }
.bar-fg { background: #22c55e; height: 100%%; }
.mbar-bg { background: #334155; border-radius: 999px; height: 8px; overflow: hidden; margin-bottom: 4px; }
.mbar-fg { height: 100%%; }
.tiny { font-size: 11px; color: #94a3b8; margin-top: 2px; }
table { width: 100%%; border-collapse: collapse; background: #1e293b; border-radius: 10px; overflow: hidden; margin-bottom: 20px; }
th, td { padding: 10px 12px; border-bottom: 1px solid #334155; text-align: left; font-size: 13px; vertical-align: top; }
th { background: #0b1220; color: #94a3b8; }
a { color: #60a5fa; text-decoration: none; font-weight: 600; }
.badge { display: inline-block; padding: 2px 8px; border-radius: 999px; color: #fff; font-size: 12px; font-weight: 600; white-space: nowrap; }
.chip { display: inline-block; padding: 2px 7px; border-radius: 6px; color: #fff; font-size: 11px; font-weight: 600; margin: 2px 3px 2px 0; white-space: nowrap; }
.chip-done { background: #15803d; }
.chip-muted { background: #475569; }
.logs { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
pre { background: #0b1220; padding: 12px; border-radius: 8px; font-size: 12px; overflow-x: auto; color: #cbd5e1; max-height: 260px; overflow-y: auto; }
h2 { font-size: 16px; margin: 0 0 10px 0; color: #f1f5f9; }
</style>
</head>
<body>
<div class="wrap">
  <h1>实时进度看板</h1>
  <div class="sub">最后刷新：%s（每 30 秒自动刷新并记住当前标签页，每 60 秒自动拉取 GitHub 实时状态）</div>

  <div class="tabs">
    <button class="tab-btn" data-tab="prs" onclick="switchTab('prs')">PR 实时收尾（剩 %d 张）</button>
    <button class="tab-btn" data-tab="sandadmin" onclick="switchTab('sandadmin')">SandAdmin 1.x 功能模块（约 %d%%）</button>
    <button class="tab-btn" data-tab="oa" onclick="switchTab('oa')">OA 与空间功能模块（代码约 %d%%）</button>
    <button class="tab-btn" data-tab="executors" onclick="switchTab('executors')">执行器状态（Local / GPT / AGY / 云端）</button>
  </div>

  <div id="pane-prs" class="tab-pane">
    <div class="banner" style="background:%s">%s</div>
    <div class="cards">
      <div class="card"><div class="k">收尾系列已合 main</div><div class="v" style="color:#22c55e">%d 张</div></div>
      <div class="card"><div class="k">剩余待合 PR</div><div class="v" style="color:#f59e0b">%d 张</div></div>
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

  <div id="pane-sandadmin" class="tab-pane">
    <div class="cards">
      <div class="card"><div class="k">1.x 核心闭环完成度（动态）</div><div class="v" style="color:#22c55e">约 %d%%</div></div>
      <div class="card"><div class="k">存量收尾已合 / 剩余</div><div class="v">%d / %d 张</div></div>
      <div class="card"><div class="k">待开新大块</div><div class="v" style="font-size:15px;color:#f59e0b">MCP 剩余 3 块</div></div>
      <div class="card"><div class="k">最终合龙门禁</div><div class="v" style="font-size:15px">TypePHP 实编 + 四道关</div></div>
    </div>
    <div class="bar-bg"><div class="bar-fg" style="width:%d%%"></div></div>
    <h2>SandAdmin 1.x 六大功能模块进度（随 PR 合入自动更新）</h2>
    <table>
      <thead><tr><th>大模块（条目分母）</th><th>工量占比</th><th>当前完成度</th><th>关联 PR 实时状态</th><th>现状与剩余项</th></tr></thead>
      <tbody>%s</tbody>
    </table>
  </div>

  <div id="pane-oa" class="tab-pane">
    <div class="cards">
      <div class="card"><div class="k">OA 工量加权代码进展</div><div class="v" style="color:#3b82f6">约 %d%%</div></div>
      <div class="card"><div class="k">业务 / 公共约束分母</div><div class="v" style="font-size:18px">63 业务 + 27 约束</div></div>
      <div class="card"><div class="k">sand-oa 待合 / 已合 PR</div><div class="v" style="font-size:18px">%d / %d 张</div></div>
      <div class="card"><div class="k">sand-spatial 待合 / 已合 PR</div><div class="v" style="font-size:18px">%d / %d 张</div></div>
    </div>
    <div class="bar-bg"><div class="bar-fg" style="width:%d%%;background:#3b82f6"></div></div>
    <h2>OA 与空间八大功能模块进度</h2>
    <table>
      <thead><tr><th>功能模块（条目分母）</th><th>工量占比</th><th>代码完成度</th><th>现状与剩余项</th></tr></thead>
      <tbody>%s</tbody>
    </table>
    <h2>sand-oa / sand-spatial 实时 PR 状态</h2>
    <table>
      <thead><tr><th>仓库</th><th>PR</th><th>标题</th><th>状态</th></tr></thead>
      <tbody>%s</tbody>
    </table>
  </div>

  <div id="pane-executors" class="tab-pane">
    <h2>四大执行器实时状态与模型</h2>
    %s
  </div>
</div>
<script>
function switchTab(name) {
  localStorage.setItem('sandadmin_live_tab', name);
  if (history.replaceState) { history.replaceState(null, '', '#' + name); }
  document.querySelectorAll('.tab-btn').forEach(function(b) {
    b.classList.toggle('active', b.getAttribute('data-tab') === name);
  });
  document.querySelectorAll('.tab-pane').forEach(function(p) {
    p.classList.toggle('active', p.id === 'pane-' + name);
  });
}
(function() {
  var h = (location.hash || '').replace('#', '');
  var saved = h || localStorage.getItem('sandadmin_live_tab') || 'prs';
  if (['prs', 'sandadmin', 'oa', 'executors'].indexOf(saved) === -1) saved = 'prs';
  switchTab(saved);
})();
</script>
</body>
</html>
""" % (
    now_str, len(series_open), sa_total_pct, oa_weighted_pct,
    banner_color, html.escape(banner_text), len(series_merged), len(series_open),
    html.escape(fmt_age(audit_log)), html.escape(fmt_age(fix_log)), pr_pct,
    "\n".join(rows_html), html.escape("\n".join(audit_log["tail"]) or "(暂无日志)"), html.escape("\n".join(fix_log["tail"]) or "(暂无日志)"),
    sa_total_pct, len(series_merged), len(series_open), sa_total_pct, "\n".join(sa_rows),
    oa_weighted_pct, len(oa_open), len(oa_merged), len(sp_open), len(sp_merged), oa_weighted_pct, "\n".join(oa_mod_rows), "\n".join(oa_pr_rows),
    executors_html,
)

tmp = html_path + ".tmp"
with open(tmp, "w", encoding="utf-8") as f:
    f.write(page)
os.replace(tmp, html_path)
PYEOF
MON_EOF
chmod +x "$SCRIPT"
"$SCRIPT"
ls -la "$HOME/Desktop/sandadmin-live.html"
