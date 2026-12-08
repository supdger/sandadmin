#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"

if [ -f "$HOME/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md" ]; then
  cp "$HOME/agent-work/assistant/sol-step2-contract-1207/step2-core-contract.md" "$TASK_DIR/step2-core-contract.md"
fi

# Wait up to 8 minutes for PR #189 pending CI checks to settle
for i in $(seq 1 32); do
  pending=$(gh pr checks 189 -R "$REPO" 2>&1 | grep -cE '\bpending\b|\bqueued\b|\bin_progress\b' || true)
  if [ "$pending" -eq 0 ]; then break; fi
  sleep 15
done

# Clone shallow repo so Astra can inspect full git diff/files locally if diff is large
rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" -- --depth=50 > "$TASK_DIR/clone.log" 2>&1 || true
if [ -d "$TASK_DIR/repo/.git" ]; then
  git -C "$TASK_DIR/repo" fetch origin main feat/step2-unified-1208 >> "$TASK_DIR/clone.log" 2>&1 || true
fi

mkdir -p "$TASK_DIR/prs"
for p in 165 189 188; do
  {
    gh pr view "$p" -R "$REPO" --json number,title,state,mergeable,headRefName,headRefOid,statusCheckRollup 2>&1
    echo "--- CHECKS ---"
    gh pr checks "$p" -R "$REPO" 2>&1 || true
  } > "$TASK_DIR/prs/pr-${p}.meta.txt"
  gh pr diff "$p" -R "$REPO" | head -c 350000 > "$TASK_DIR/prs/pr-${p}.diff" 2>&1 || true
done

echo "[$(date)] Starting Astra 6.2 final audit for #165, #189, #188"
"$CODEX" exec --skip-git-repo-check --model gpt-6.2-astra -c model_reasoning_effort=high --sandbox read-only -o "$TASK_DIR/astra-audit-report.md" - < "$TASK_DIR/task.md" > "$TASK_DIR/codex.log" 2>&1
RC=$?
echo "[$(date)] ASTRA_EXIT rc=$RC"

MERGE_LINE="$(grep -m1 -E '^MERGE_ORDER:' "$TASK_DIR/astra-audit-report.md" 2>/dev/null | sed 's/^MERGE_ORDER:[[:space:]]*//' | tr -d '\r')"
MERGED=""
FAILED_MERGE=""
if [ -n "$MERGE_LINE" ] && [ "$MERGE_LINE" != "NONE" ]; then
  for p in $(echo "$MERGE_LINE" | tr ',#' '  '); do
    case "$p" in
      165|189|188)
        echo "[$(date)] Attempting squash merge for PR #$p"
        if gh pr merge "$p" -R "$REPO" --squash --delete-branch=false >> "$TASK_DIR/merge.log" 2>&1; then
          MERGED="${MERGED} #${p}"
        else
          FAILED_MERGE="${FAILED_MERGE} #${p}"
        fi
        ;;
    esac
  done
fi

{
  echo "# 第一步尾巴(#165) + 第二步整合(#189, #188) Astra 6.2 终审与审放结果"
  echo ""
  echo "- 已通过 Astra 6.2 终审并实际合入主干：${MERGED:-无}"
  echo "- 通过但暂未合入（待 rebase 或 CI 补绿）：${FAILED_MERGE:-无}"
  echo "- Astra 6.2 原始推荐合并顺序：${MERGE_LINE:-NONE}"
  echo "- Astra 退出码：$RC"
  echo ""
  echo "---"
  echo ""
  cat "$TASK_DIR/astra-audit-report.md" 2>/dev/null
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
echo "=== RUN COMPLETE ==="
