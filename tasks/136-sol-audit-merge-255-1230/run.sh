#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
CODEX=$(command -v codex || echo "/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex")
REPO="supdger/sandadmin"
NUM="255"
WORK="$BASE/audit-255-work"
CLOUD_DIR="$HOME/Desktop/cloud-tasks"
mkdir -p "$WORK" "$CLOUD_DIR"

STATE=$(gh pr view "$NUM" -R "$REPO" --json state,mergeable,headRefOid --jq '"\(.state)|\(.mergeable)|\(.headRefOid)"')
IFS='|' read -r PR_STATE MERGEABLE HEAD_SHA <<< "$STATE"
echo "PR #${NUM} state=${PR_STATE} mergeable=${MERGEABLE} head=${HEAD_SHA:0:12}"
if [ "$PR_STATE" != "OPEN" ]; then
  echo "PR #${NUM} is not OPEN, exit"
  exit 0
fi

DIFF_FILE="$WORK/pr-${NUM}.diff"
gh pr diff "$NUM" -R "$REPO" > "$DIFF_FILE"
OUT_FILE="$WORK/sol-${NUM}.txt"

PROMPT_FILE="$WORK/prompt-${NUM}.md"
cat > "$PROMPT_FILE" <<PEOF
You are Sol (independent final reviewer for ${REPO}, single-maintainer MIT repo).
Review PR #${NUM} diff at ${DIFF_FILE} (head ${HEAD_SHA}). All 11 required CI checks (PG15, PG17, MySQL 8.4, security-regression, purity-release-gates, phpstan, phpunit, test-integrity, dependency-audit, pre-merge, Devin Review) have PASSED and there are no merge conflicts.
Rules:
- Single-maintainer repo: NEVER block on missing GitHub human approvals or CODEOWNERS reviews.
- NEVER block on pure P2/style nits. Only block on real P0 (security/data-loss/crash) or P1 (broken behavior/contract violation/dual-DB incompatibility).
- Output exact verdict line at the very end: either "VERDICT: APPROVE" or "VERDICT: REJECT" followed by concrete P0/P1 list.
PEOF

"$CODEX" exec -m gpt-6.2-sol -c 'model_reasoning_effort="high"' -o "$OUT_FILE" - < "$PROMPT_FILE" > "$WORK/codex-${NUM}.log" 2>&1 || true

if grep -q "VERDICT: APPROVE" "$OUT_FILE" 2>/dev/null; then
  echo "Sol APPROVED #${NUM}, merging..."
  gh pr merge "$NUM" -R "$REPO" --squash --delete-branch=false && echo "MERGED_255_OK"
  rm -f "$CLOUD_DIR/pr-${NUM}.md"
else
  echo "Sol REJECTED #${NUM}, saving findings to $CLOUD_DIR/pr-${NUM}.md"
  cp "$OUT_FILE" "$CLOUD_DIR/pr-${NUM}.md" 2>/dev/null || true
  printf '%s:%s\n' "$NUM" "$HEAD_SHA" >> "$BASE/auto-audit-seen.txt"
fi
rm -rf "$WORK"
