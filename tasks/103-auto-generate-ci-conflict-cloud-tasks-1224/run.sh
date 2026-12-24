#!/bin/bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-audit.sh"
CLOUD_DIR="$HOME/Desktop/cloud-tasks"
ARCH_DIR="$CLOUD_DIR/已贴出"
TASK_DIR="$(pwd)"

mkdir -p "$CLOUD_DIR" "$ARCH_DIR"
# 顺手清掉之前留下的旧空替身
[ -L "$CLOUD_DIR/cloud-tasks" ] && rm -f "$CLOUD_DIR/cloud-tasks" || true

# 在 auto-audit.sh 的 update_progress_file 中：凡是 base=main 且（有冲突 或 CI 失败）且尚未生成/未在已贴出归档当前 SHA 的 PR，自动生成现成可复制的 pr-编号.md
if [ -f "$SCRIPT" ]; then
  python3 - "$SCRIPT" <<'PYEOF'
import sys
p = sys.argv[1]
s = open(p, encoding="utf-8").read()

marker = 'lines = ['
inject = '''# 自动为 base=main 且有冲突或 CI 失败的 PR 生成现成可复制任务稿（已贴出同 SHA 不重复生成）
for p in data:
    num = p["number"]
    if p.get("baseRefName") != "main":
        continue
    sha = p.get("headRefOid", "")
    short = sha[:7]
    fp = os.path.join(cloud_dir, f"pr-{num}.md")
    arch_fp = os.path.join(arch_dir, f"pr-{num}-{short}.md")
    if os.path.exists(fp) or (short and os.path.exists(arch_fp)):
        continue
    checks = p.get("statusCheckRollup") or []
    failed_names = [
        (c.get("name") or c.get("context") or "CI")
        for c in checks
        if (c.get("conclusion") or "").upper() in ("FAILURE", "ERROR", "TIMED_OUT", "CANCELLED")
    ]
    is_conflict = (p.get("mergeable") == "CONFLICTING")
    if not is_conflict and not failed_names:
        continue
    reasons = []
    if is_conflict:
        reasons.append("与最新 `origin/main` 存在合并冲突，需先执行 `git merge origin/main` 解净冲突并保留主干既有改动。")
    if failed_names:
        reasons.append("以下远端 CI 门禁失败，需拉取失败日志并全部修绿：" + "、".join(sorted(set(failed_names))) + "。")
    branch = p.get("headRefName", "")
    content = (
        f"<!-- base_sha: {sha} -->\\n"
        f"# 云端免费位返修任务：PR #{num}（本机自动生成，直接整份复制粘贴）\\n\\n"
        f"- 仓库：`supdger/sandadmin`\\n"
        f"- 目标分支：`{branch}`（关联 PR https://github.com/supdger/sandadmin/pull/{num} ）\\n"
        f"- 标题：{p.get('title', '')}\\n"
        f"- 铁律：原分支追加 `git commit -s` DCO 提交并推送，禁止新建 PR，禁止 force-push，严禁修改 0015-0040 历史迁移，新增报错文案必须满足 `ErrorI18nGateTest` 门禁。\\n\\n"
        f"## 当前需要修通的阻断\\n\\n"
        + "\\n".join(f"- {r}" for r in reasons)
        + "\\n\\n## 验收与交付\\n"
        f"1. 检出 `{branch}`，合入最新 `origin/main` 并解决所有冲突；查看最新失败 CI 日志及 PR 审查意见并全部修绿。\\n"
        f"2. 补齐对应回归测试，本地跑通相关测试、`phpstan` 与 `bash tools/pre-merge.sh --fast`。\\n"
        f"3. 执行 `git commit -s` 追加提交并推送到 `{branch}`（推送后本机守护会自动复审并合入 `main`）。\\n"
    )
    with open(fp, "w", encoding="utf-8") as f:
        f.write(content)

'''

if '# 自动为 base=main 且有冲突或 CI 失败的 PR 生成现成可复制任务稿' not in s and marker in s:
    s = s.replace(marker, inject + marker, 1)
    open(p, "w", encoding="utf-8").write(s)
PYEOF
  chmod +x "$SCRIPT"
fi

# 立即触发一次只读刷新（不等待下个 10 分钟），把现成 pr-编号.md 直接铺满桌面 cloud-tasks/
OPEN_JSON=$(gh pr list -R supdger/sandadmin --state open --limit 50 --json number,title,baseRefName,headRefName,headRefOid,mergeable,statusCheckRollup 2>/dev/null || echo "[]")
OPEN_JSON="$OPEN_JSON" python3 - "$CLOUD_DIR" "$ARCH_DIR" <<'PYEOF'
import json, os, sys
cloud_dir, arch_dir = sys.argv[1], sys.argv[2]
data = [p for p in json.loads(os.environ.get("OPEN_JSON", "[]")) if p["number"] >= 250 and p["number"] != 262]
created = []
for p in sorted(data, key=lambda x: x["number"]):
    num = p["number"]
    if p.get("baseRefName") != "main":
        continue
    sha = p.get("headRefOid", "")
    short = sha[:7]
    fp = os.path.join(cloud_dir, f"pr-{num}.md")
    arch_fp = os.path.join(arch_dir, f"pr-{num}-{short}.md")
    if os.path.exists(fp) or (short and os.path.exists(arch_fp)):
        continue
    checks = p.get("statusCheckRollup") or []
    failed_names = [
        (c.get("name") or c.get("context") or "CI")
        for c in checks
        if (c.get("conclusion") or "").upper() in ("FAILURE", "ERROR", "TIMED_OUT", "CANCELLED")
    ]
    is_conflict = (p.get("mergeable") == "CONFLICTING")
    if not is_conflict and not failed_names:
        continue
    reasons = []
    if is_conflict:
        reasons.append("与最新 `origin/main` 存在合并冲突，需先执行 `git merge origin/main` 解净冲突并保留主干既有改动。")
    if failed_names:
        reasons.append("以下远端 CI 门禁失败，需拉取失败日志并全部修绿：" + "、".join(sorted(set(failed_names))) + "。")
    branch = p.get("headRefName", "")
    content = (
        f"<!-- base_sha: {sha} -->\n"
        f"# 云端免费位返修任务：PR #{num}（本机自动生成，直接整份复制粘贴）\n\n"
        f"- 仓库：`supdger/sandadmin`\n"
        f"- 目标分支：`{branch}`（关联 PR https://github.com/supdger/sandadmin/pull/{num} ）\n"
        f"- 标题：{p.get('title', '')}\n"
        f"- 铁律：原分支追加 `git commit -s` DCO 提交并推送，禁止新建 PR，禁止 force-push，严禁修改 0015-0040 历史迁移，新增报错文案必须满足 `ErrorI18nGateTest` 门禁。\n\n"
        f"## 当前需要修通的阻断\n\n"
        + "\n".join(f"- {r}" for r in reasons)
        + "\n\n## 验收与交付\n"
        f"1. 检出 `{branch}`，合入最新 `origin/main` 并解决所有冲突；查看最新失败 CI 日志及 PR 审查意见并全部修绿。\n"
        f"2. 补齐对应回归测试，本地跑通相关测试、`phpstan` 与 `bash tools/pre-merge.sh --fast`。\n"
        f"3. 执行 `git commit -s` 追加提交并推送到 `{branch}`（推送后本机守护会自动复审并合入 `main`）。\n"
    )
    with open(fp, "w", encoding="utf-8") as f:
        f.write(content)
    created.append(f"pr-{num}.md")
print("CREATED:", " ".join(created) if created else "none")
PYEOF

{
  echo "# 自动为冲突与红 CI PR 生成桌面现成任务稿结果（第 103 批）"
  echo ""
  ls -la "$CLOUD_DIR" 2>&1 || true
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
