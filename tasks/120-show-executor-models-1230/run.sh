#!/usr/bin/env bash
set -euo pipefail

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/live-monitor.sh"

python3 - "$SCRIPT" <<'PYEOF'
import sys

path = sys.argv[1]
with open(path, "r", encoding="utf-8") as f:
    src = f.read()

old_fn = '''def fmt_exec_card(title, subtitle, procs, recent_logs, extra_html=""):
    st_badge = ('<span class="badge" style="background:#16a34a">运行中 (%d)</span>' % len(procs)) if procs else '<span class="badge" style="background:#475569">空闲待命</span>'
    proc_txt = "\\n".join(procs[:6]) if procs else "(当前无活跃进程)"'''

new_fn = '''def extract_models(procs, default_model):
    import re
    found = []
    for p in procs:
        m = re.search(r"--model[= ]+([^ ]+)", p)
        if m:
            found.append(m.group(1))
    if found:
        return ", ".join(sorted(set(found)))
    return default_model

def read_txt(p, fallback):
    try:
        with open(p, "r", encoding="utf-8") as rf:
            v = rf.read().strip()
            return v or fallback
    except Exception:
        return fallback

local_cfg_model = read_txt(os.path.join(base, "local-sonnet56-model.txt"), "Sonnet 5.6 (待探测) / 免费 SWE-2.1")
agy_fb_model = read_txt(os.path.join(base, "agy-fallback-model.txt"), "claude-sonnet-5-5")

def fmt_exec_card(title, subtitle, procs, recent_logs, extra_html="", default_model="未指定"):
    st_badge = ('<span class="badge" style="background:#16a34a">运行中 (%d)</span>' % len(procs)) if procs else '<span class="badge" style="background:#475569">空闲待命</span>'
    model_str = extract_models(procs, default_model)
    model_badge = '<span class="badge" style="background:#7c3aed;margin-right:6px;">模型：%s</span>' % html.escape(model_str)
    st_badge = model_badge + st_badge
    proc_txt = "\\n".join(procs[:6]) if procs else "(当前无活跃进程)"'''

if old_fn not in src:
    print("ERROR: old_fn not found")
    sys.exit(1)
src = src.replace(old_fn, new_fn, 1)

src = src.replace(
    'fmt_exec_card("1. Devin Local（本机 Devin CLI）", "用途：免费 SWE 跑 OA，Claude Sonnet 5.6 专啃 Sol 打回硬骨头", local_procs, local_logs)',
    'fmt_exec_card("1. Devin Local（本机 Devin CLI）", "用途：免费 SWE 跑 OA，Claude Sonnet 5.6 专啃 Sol 打回硬骨头", local_procs, local_logs, default_model=local_cfg_model)',
    1
)
src = src.replace(
    'fmt_exec_card("2. GPT CLI（Codex / Sol）", "用途：全线核心 PR 独立终审与安全/双库把关", gpt_procs, audit_sol_lines)',
    'fmt_exec_card("2. GPT CLI（Codex / Sol）", "用途：全线核心 PR 独立终审与安全/双库把关", gpt_procs, audit_sol_lines, default_model="gpt-6.2-sol (high)")',
    1
)
src = src.replace(
    'fmt_exec_card("3. Antigravity CLI（Gemini 4 Neon + Claude 5.5 顶班）", "用途：自动解冲突、常规红测返修与外围 PR 终审", agy_procs, agy_logs)',
    'fmt_exec_card("3. Antigravity CLI（Gemini 4 Neon + Claude 5.5 顶班）", "用途：自动解冲突、常规红测返修与外围 PR 终审", agy_procs, agy_logs, default_model="gemini-4-neon-medium / 顶班: " + agy_fb_model)',
    1
)
src = src.replace(
    '<a class="badge" style="background:#2563eb" href="https://app.devin.ai/sessions" target="_blank">打开云端列表</a>',
    '<span class="badge" style="background:#7c3aed;margin-right:6px;">模型：free-for-teams (0 ACU)</span><a class="badge" style="background:#2563eb" href="https://app.devin.ai/sessions" target="_blank">打开云端列表</a>',
    1
)

with open(path, "w", encoding="utf-8") as f:
    f.write(src)
print("Added model badges to all 4 executor cards")
PYEOF

chmod +x "$SCRIPT"
"$SCRIPT" || true
