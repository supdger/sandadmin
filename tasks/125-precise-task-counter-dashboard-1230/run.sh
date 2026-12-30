#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/live-monitor.sh"

python3 - "$SCRIPT" <<'PYEOF'
import sys

path = sys.argv[1]
with open(path, "r", encoding="utf-8") as f:
    src = f.read()

old_pgrep = '''_, ps_out, _ = run_cmd(["pgrep", "-af", "codex|agy|devin.*--model|devin.*-p|auto-audit|auto-fix"])
active_procs = [ln for ln in ps_out.splitlines() if ln and "live-monitor" not in ln and "pgrep" not in ln]'''

new_pgrep = '''_, ps_out, _ = run_cmd(["ps", "-axo", "pid=,command="])
raw_procs = [ln.strip() for ln in ps_out.splitlines() if ln.strip() and "live-monitor" not in ln and "pgrep" not in ln]
def is_noise(ln):
    low = ln.lower()
    return any(x in low for x in ("--type=", "helper", "crashpad", "gpu-process", "renderer", "utility", "grep ", "tail "))

local_procs = [p for p in raw_procs if not is_noise(p) and ("devin/bin/devin" in p) and ("--prompt-file" in p or "--model " in p)]
gpt_procs = [p for p in raw_procs if not is_noise(p) and ("codex" in p.lower()) and (" exec" in p or " --model" in p or " -m " in p)]
agy_procs = [p for p in raw_procs if not is_noise(p) and ("/agy " in p or p.endswith("/agy")) and ("--print=" in p or "--model " in p)]
patrol_procs = [p for p in raw_procs if not is_noise(p) and ("auto-audit.sh" in p or "auto-fix.sh" in p)]
real_task_procs = local_procs + gpt_procs + agy_procs
active_procs = real_task_procs + patrol_procs'''

if old_pgrep not in src:
    print("ERROR: old_pgrep block not found")
    sys.exit(1)
src = src.replace(old_pgrep, new_pgrep, 1)

old_split = '''local_procs = [p for p in active_procs if "devin/bin/devin" in p or "devin --model" in p]
gpt_procs = [p for p in active_procs if "codex" in p.lower()]
agy_procs = [p for p in active_procs if "/agy" in p or " agy " in p]'''

if old_split in src:
    src = src.replace(old_split, "# local_procs / gpt_procs / agy_procs already computed precisely above", 1)

old_banner = '''banner_text = (
    "告警：守护已超过 30 分钟无活动，请检查日志"
    if stalled else
    ("运行中：检测到 %d 个本机代理/守护进程正在工作" % len(active_procs) if active_procs else "待命中：本机定时守护正常（每 10-15 分钟自动巡检）")
)'''

new_banner = '''active_pr_nums = sorted(set(re.findall(r"prompt-(\\d+)\\.md", "\\n".join(real_task_procs))))
pr_hint = ("（PR " + ", ".join("#" + n for n in active_pr_nums) + "）") if active_pr_nums else ""
if stalled:
    banner_text = "告警：守护已超过 30 分钟无活动，请检查日志"
elif real_task_procs:
    banner_text = "运行中：正在执行 %d 个任务%s（Local %d / GPT %d / Antigravity %d）" % (
        len(real_task_procs), pr_hint, len(local_procs), len(gpt_procs), len(agy_procs)
    )
elif patrol_procs:
    banner_text = "巡检中：本机守护正在拉取最新 PR 状态与分配任务"
else:
    banner_text = "待命中：本机定时守护正常（每 10-15 分钟自动巡检）"'''

if old_banner not in src:
    print("ERROR: old_banner block not found")
    sys.exit(1)
src = src.replace(old_banner, new_banner, 1)

with open(path, "w", encoding="utf-8") as f:
    f.write(src)
print("Patched live-monitor.sh with precise task counting")
PYEOF

# Verify both bash and embedded python syntax before running
bash -n "$SCRIPT"
python3 - "$SCRIPT" <<'PYCHK'
import sys
with open(sys.argv[1], "r", encoding="utf-8") as f:
    s = f.read()
start = s.index("<<'PYEOF'\n") + len("<<'PYEOF'\n")
end = s.index("\nPYEOF", start)
compile(s[start:end], "live-monitor-embedded.py", "exec")
print("EMBEDDED_PY_COMPILE_OK")
PYCHK

bash "$SCRIPT"
ls -la "$HOME/Desktop/sandadmin-live.html"
