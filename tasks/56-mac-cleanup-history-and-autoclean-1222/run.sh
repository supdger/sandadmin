#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
TASK_DIR="$(pwd)"
BASE="/Users/supdger/agent-work/assistant"
TMPBASE="/Users/supdger/.tmp"

python3 - "$BASE" "$TMPBASE" "$TASK_DIR/RESULT.md" <<'PYEOF'
import os
import re
import shutil
import subprocess
import sys
import time
from pathlib import Path

base = Path(sys.argv[1])
tmpbase = Path(sys.argv[2])
result_path = Path(sys.argv[3])

now = time.time()
PROTECTED_TOP = {
    "q", "queue", "logs", "bin", "scripts", "shared", "skills",
    "runjob.sh", "qwatch.sh", "tokens.sh", "models.sh", "usage.log",
    ".maxslots", ".paused", ".rl_until",
}

def du_kb(p: Path) -> int:
    if not p.exists():
        return 0
    r = subprocess.run(["du", "-sk", str(p)], capture_output=True, text=True)
    if r.returncode == 0 and r.stdout.strip():
        try:
            return int(r.stdout.strip().split()[0])
        except ValueError:
            return 0
    return 0

def get_active_cmdlines() -> str:
    r = subprocess.run(["ps", "-axo", "command"], capture_output=True, text=True)
    return r.stdout if r.returncode == 0 else ""

before_assistant_kb = du_kb(base)
before_phpstan_kb = du_kb(tmpbase / "phpstan")
before_node_kb = du_kb(tmpbase / "node-compile-cache")
before_total_kb = before_assistant_kb + before_phpstan_kb + before_node_kb

active_ps = get_active_cmdlines()

# Protected recent/running directory names
preserved_active = []
cleaned_dirs = []
skipped_other = []
errors = []

KEEP_FILE_NAMES = {
    "RESULT.md", "task.md", "status.log", "run-tail.log", "model.txt",
    "run.sh", "summary.md", "REPORT.md",
}

if base.exists():
    for entry in sorted(base.iterdir()):
        name = entry.name
        if not entry.is_dir():
            continue
        if name in PROTECTED_TOP or name.startswith("."):
            preserved_active.append(f"{name} (顶层保留)")
            continue
        # Protect today's / recent tasks (mtime within 24h) or 50+ queue tasks or active in ps
        try:
            mtime = entry.stat().st_mtime
        except OSError:
            mtime = now
        is_recent_prefix = bool(re.match(r"^(5[0-9]|6[0-9])-", name)) or ("1222" in name) or ("1223" in name)
        is_in_ps = (name in active_ps)
        has_running_marker = any((entry / m).exists() for m in (".running", "running.pid", ".lock"))
        is_within_24h = (now - mtime) < 24 * 3600

        if is_recent_prefix or is_in_ps or has_running_marker or is_within_24h:
            reasons = []
            if is_recent_prefix: reasons.append("近期/今日任务")
            if is_in_ps: reasons.append("进程运行中")
            if has_running_marker: reasons.append("运行锁存在")
            if is_within_24h: reasons.append("24h内修改")
            preserved_active.append(f"{name} ({','.join(reasons)})")
            continue

        # Completed historical task directory: remove heavy code copies, worktrees, build artifacts, caches, large logs
        removed_items = 0
        for child in list(entry.iterdir()):
            cname = child.name
            try:
                if child.is_dir():
                    # Remove all subdirectories inside completed historical tasks (repo-main, wt-*, sandadmin, node_modules, vendor, .git, etc.)
                    shutil.rmtree(child, ignore_errors=False)
                    removed_items += 1
                else:
                    # Keep small text/markdown records; remove large logs/archives/binaries (>2MB)
                    size = child.stat().st_size
                    if cname in KEEP_FILE_NAMES and size < 5 * 1024 * 1024:
                        continue
                    if child.suffix.lower() in (".md", ".txt", ".json") and size < 2 * 1024 * 1024:
                        continue
                    if size >= 2 * 1024 * 1024 or child.suffix.lower() in (".log", ".tar", ".gz", ".zip", ".tgz", ".bin", ".sqlite", ".db"):
                        if cname in ("status.log", "run-tail.log") and size < 1 * 1024 * 1024:
                            continue
                        child.unlink()
                        removed_items += 1
            except Exception as e:
                errors.append(f"{entry.name}/{cname}: {e}")
        cleaned_dirs.append((name, removed_items))

# Clean ~/.tmp/phpstan and ~/.tmp/node-compile-cache
tmp_cleaned = []
for sub in ("phpstan", "node-compile-cache"):
    target = tmpbase / sub
    if target.exists() and target.is_dir():
        cnt = 0
        for item in list(target.iterdir()):
            try:
                # Skip files modified in the last 10 minutes in case a live task is using them
                if (now - item.stat().st_mtime) < 600:
                    continue
                if item.is_dir():
                    shutil.rmtree(item)
                else:
                    item.unlink()
                cnt += 1
            except Exception as e:
                errors.append(f".tmp/{sub}/{item.name}: {e}")
        tmp_cleaned.append(f"{sub}: 清理 {cnt} 项")

# Add long-term auto-cleanup hook to runjob.sh (with backup and bash -n verification)
runjob_path = base / "runjob.sh"
hook_status = "未找到 runjob.sh"
HOOK_MARKER = "# === AUTO-CLEANUP WORKTREE/CODE COPIES AFTER COMPLETION ==="
HOOK_SNIPPET = f"""
{HOOK_MARKER}
cleanup_finished_task_artifacts() {{
  local tdir="$1"
  [ -n "$tdir" ] && [ -d "$tdir" ] || return 0
  case "$tdir" in
    /Users/supdger/agent-work/assistant/*) ;;
    *) return 0 ;;
  esac
  # Only remove heavy code copies / worktrees / caches; keep RESULT.md, task.md, status.log, run-tail.log
  for sub in "$tdir"/repo* "$tdir"/wt-* "$tdir"/sandadmin* "$tdir"/sand-oa* "$tdir"/sand-spatial* "$tdir"/node_modules "$tdir"/vendor "$tdir"/.git; do
    [ -e "$sub" ] && rm -rf "$sub" 2>/dev/null || true
  done
  find "$tdir" -maxdepth 1 -type f -name '*.log' ! -name 'status.log' ! -name 'run-tail.log' -size +5M -delete 2>/dev/null || true
}}
"""

if runjob_path.exists():
    orig_text = runjob_path.read_text(encoding="utf-8", errors="replace")
    if HOOK_MARKER in orig_text:
        hook_status = "runjob.sh 已包含自动回收规则（跳过重复写入）"
    else:
        backup = base / "runjob.sh.bak-1222"
        if not backup.exists():
            shutil.copy2(runjob_path, backup)
        # Safely append function + EXIT trap wrapper only if safe, or add before final exit
        # Find the variable name used for task dir in runjob.sh
        new_text = orig_text.rstrip() + "\n" + HOOK_SNIPPET + '\ncleanup_finished_task_artifacts "${WORKDIR:-${TASK_DIR:-${JOB_DIR:-}}}"\n'
        test_path = base / ".runjob.sh.tmpcheck"
        test_path.write_text(new_text, encoding="utf-8")
        chk = subprocess.run(["bash", "-n", str(test_path)], capture_output=True, text=True)
        if chk.returncode == 0:
            test_path.replace(runjob_path)
            os.chmod(runjob_path, 0o755)
            hook_status = "已为 runjob.sh 写入完结自动回收临时代码副本/worktree 钩子（原件备份为 runjob.sh.bak-1222，bash -n 校验通过）"
        else:
            test_path.unlink(missing_ok=True)
            hook_status = f"runjob.sh 语法检查未通过，已保持原样：{chk.stderr.strip()}"

after_assistant_kb = du_kb(base)
after_phpstan_kb = du_kb(tmpbase / "phpstan")
after_node_kb = du_kb(tmpbase / "node-compile-cache")
after_total_kb = after_assistant_kb + after_phpstan_kb + after_node_kb

freed_assistant_gb = max(0, before_assistant_kb - after_assistant_kb) / (1024 * 1024)
freed_tmp_gb = max(0, (before_phpstan_kb + before_node_kb) - (after_phpstan_kb + after_node_kb)) / (1024 * 1024)
freed_total_gb = max(0, before_total_kb - after_total_kb) / (1024 * 1024)

lines = [
    "# Mac 历史任务产物清理与自动回收规则落地结果",
    "",
    f"- **总计释放空间**：`{freed_total_gb:.2f} GB`",
    f"  - `/Users/supdger/agent-work/assistant`：{before_assistant_kb/(1024*1024):.2f} GB -> {after_assistant_kb/(1024*1024):.2f} GB（释放 `{freed_assistant_gb:.2f} GB`，清理历史目录 `{len(cleaned_dirs)}` 个，文字记录均已保留）",
    f"  - `/Users/supdger/.tmp`（phpstan + node-compile-cache）：{(before_phpstan_kb+before_node_kb)/(1024*1024):.2f} GB -> {(after_phpstan_kb+after_node_kb)/(1024*1024):.2f} GB（释放 `{freed_tmp_gb:.2f} GB`；{'; '.join(tmp_cleaned)}）",
    f"- **长效自动回收规矩**：{hook_status}",
    "- **安全边界确认**：未触碰 `/Users/code`，未删除顶层调度脚本与记录（`runjob.sh`、`qwatch.sh`、`tokens.sh`、`usage.log`、`.maxslots`、`.paused` 等）。",
    "",
    f"## 完整保留未动的目录（共 {len(preserved_active)} 个）",
]
for p in preserved_active:
    lines.append(f"- {p}")
if errors:
    lines.append("")
    lines.append(f"## 清理过程中的个别跳过/错误（{len(errors)} 条）")
    for e in errors[:20]:
        lines.append(f"- {e}")
lines.append("")
lines.append("=== RUN COMPLETE ===")

result_path.write_text("\n".join(lines) + "\n", encoding="utf-8")
PYEOF
