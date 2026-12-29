#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
REPO="supdger/sandadmin"
BRANCH="chore/bump-carbon-audit-1229"
TASK_DIR="$(pwd)"
WORK="$TASK_DIR/repo"
rm -rf "$WORK"

gh repo clone "$REPO" "$WORK" -- --depth=40 > "$TASK_DIR/clone.log" 2>&1
git -C "$WORK" checkout -B "$BRANCH" origin/main >> "$TASK_DIR/clone.log" 2>&1

(cd "$WORK/server" && composer update nesbot/carbon --with-all-dependencies --no-interaction && composer audit --locked) > "$TASK_DIR/composer.log" 2>&1
EC=$?
STATUS="composer_failed(ec=${EC})"
PR_URL=""

if [ "$EC" -eq 0 ] && [ -n "$(git -C "$WORK" status --porcelain)" ]; then
  git -C "$WORK" add server/composer.json server/composer.lock
  git -C "$WORK" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "chore(deps): bump nesbot/carbon to >=3.17.0 to clear dependency-audit" >> "$TASK_DIR/git.log" 2>&1
  if git -C "$WORK" push -u origin "$BRANCH" >> "$TASK_DIR/git.log" 2>&1; then
    PR_URL=$(gh pr create -R "$REPO" --base main --head "$BRANCH" --title "chore(deps): 升级 nesbot/carbon 至 >=3.17.0 修复全局依赖审计门禁" --body "12 月 26 日 Packagist 新增 nesbot/carbon (<3.17.0) 两条安全通告导致全仓 PR 的 dependency-audit 失败。本 PR 仅升级 server/composer.lock 中的 nesbot/carbon 并确认 composer audit --locked 通过。" 2>&1)
    STATUS="pr_created"
  else
    STATUS="push_failed"
  fi
fi

rm -rf "$WORK"
{
  echo "# 第 110 批：修复全局 nesbot/carbon dependency-audit 结果"
  echo ""
  echo "- 状态：${STATUS}"
  echo "- PR：${PR_URL}"
  echo ""
  echo "## composer 日志尾"
  tail -n 25 "$TASK_DIR/composer.log" 2>/dev/null || true
} > "$TASK_DIR/RESULT.md"
