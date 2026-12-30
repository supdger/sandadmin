#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/oa-free-runner.sh"
MODEL_FILE="$BASE/local-oa-free-model.txt"
PLIST="$HOME/Library/LaunchAgents/com.assistant.oafree.plist"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"

mkdir -p "$BASE" "$HOME/Library/LaunchAgents"

# Detect Devin Local free SWE model (strictly non-Claude, prefer swe-2.1 / swe21)
MODELS_OUT="$("$DEVIN" models 2>&1 || true)"
FREE_MODEL="$(printf '%s\n' "$MODELS_OUT" | grep -oE '[a-zA-Z0-9._-]*swe[-_.]?2[-_.]?1[a-zA-Z0-9._-]*' | grep -viE 'claude|sonnet|opus|gpt|gemini' | grep -i 'medium' | head -n 1 || true)"
if [ -z "$FREE_MODEL" ]; then
  FREE_MODEL="$(printf '%s\n' "$MODELS_OUT" | grep -oE '[a-zA-Z0-9._-]*swe[a-zA-Z0-9._-]*' | grep -viE 'claude|sonnet|opus|gpt|gemini' | head -n 1 || true)"
fi
if [ -z "$FREE_MODEL" ]; then
  echo "ERROR: Could not detect free SWE model in Devin Local CLI"
  exit 1
fi
echo "$FREE_MODEL" > "$MODEL_FILE"
echo "Detected Devin Local free SWE model for OA: $FREE_MODEL"

cat > "$SCRIPT" <<'OAEOF'
#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
LOCK="$BASE/oa-free.lock"
LOG="$BASE/oa-free.log"
WORK="$BASE/oa-free-work"
MODEL_FILE="$BASE/local-oa-free-model.txt"
DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
REPO="supdger/sand-oa"
BASE_BRANCH="release/sand-oa-1x-ready-1219"

mkdir -p "$BASE" "$WORK"
touch "$LOG"

log() {
  printf '[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >> "$LOG"
}

if ! mkdir "$LOCK" 2>/dev/null; then
  if [ -d "$LOCK" ] && [ -n "$(find "$LOCK" -maxdepth 0 -mmin +120 2>/dev/null)" ]; then
    rm -rf "$LOCK"
    mkdir "$LOCK" 2>/dev/null || exit 0
  else
    log "OA free channel busy (1-way lock), skip"
    exit 0
  fi
fi
trap 'rm -rf "$LOCK"' EXIT

FREE_MODEL=$(cat "$MODEL_FILE" 2>/dev/null || echo "")
if [ -z "$FREE_MODEL" ] || [ ! -x "$DEVIN" ]; then
  log "free SWE model or devin CLI unavailable"
  exit 0
fi

log "=== OA free channel patrol start (model=${FREE_MODEL}) ==="

# Find open PRs targeting release/sand-oa-1x-ready-1219 first (e.g. #10)
OPEN_PR=$(gh pr list -R "$REPO" --state open --base "$BASE_BRANCH" --limit 5 --json number,headRefName,title --jq 'sort_by(.number) | .[0] | "\(.number)|\(.headRefName)|\(.title)"' 2>/dev/null || echo "")

REPO_DIR="$WORK/sand-oa"
rm -rf "$REPO_DIR"
if ! gh repo clone "$REPO" "$REPO_DIR" -- --depth=50 >/dev/null 2>&1; then
  log "clone $REPO failed"
  exit 1
fi

PROMPT="$WORK/oa-prompt.md"

if [ -n "$OPEN_PR" ] && [ "$OPEN_PR" != "null|null|null" ]; then
  IFS='|' read -r PR_NUM PR_BRANCH PR_TITLE <<< "$OPEN_PR"
  log "Continuing open OA PR #${PR_NUM}: ${PR_TITLE}"
  git -C "$REPO_DIR" fetch origin "$BASE_BRANCH" "$PR_BRANCH" >/dev/null 2>&1 || true
  git -C "$REPO_DIR" checkout -B "$PR_BRANCH" "origin/$PR_BRANCH" >/dev/null 2>&1 || true

  cat > "$PROMPT" <<PEOF
你在当前目录（supdger/sand-oa，分支 ${PR_BRANCH}）继续推进 OA 待合 PR #${PR_NUM}（${PR_TITLE}）。
约束：
1. 第一版仅声明 MySQL 8.4（DDL 保持双库兼容交集写法，不加 org_id），MIT 许可证，不碰 brain6/pet_retail/进销存。
2. 先同步 origin/${BASE_BRANCH} 解决任何冲突，跑齐本地 PHPUnit / PHPStan / 语法与契约检查，修完所有失败项和边界缺陷。
3. 全部通过后用 git commit -s 提交并推送到 ${PR_BRANCH}；若检查全部通过且无阻塞项，可直接 \`gh pr merge ${PR_NUM} -R ${REPO} --squash --delete-branch=false\` 合入 ${BASE_BRANCH}。
PEOF
else
  log "No open PR on ${BASE_BRANCH}; picking next sequential OA module"
  git -C "$REPO_DIR" fetch origin "$BASE_BRANCH" >/dev/null 2>&1 || true
  git -C "$REPO_DIR" checkout -B "$BASE_BRANCH" "origin/$BASE_BRANCH" >/dev/null 2>&1 || true

  cat > "$PROMPT" <<PEOF
你在当前目录（supdger/sand-oa，基线分支 ${BASE_BRANCH}）按既有 OA 模块顺序继续实现下一个尚未完成的业务交付包。
约束：
1. 先检查当前仓库已有目录、迁移、测试和近期提交（如 03B001-03B013 / 03B044-03B053），找出按顺序紧接着的下一小块未实现业务需求，单张 PR 控制在清晰可独立验收的粒度。
2. 第一版仅声明 MySQL 8.4（DDL 保持双库兼容交集写法，不加 org_id），MIT 许可证，不碰 brain6/pet_retail/进销存，保持极简、拒绝过度抽象。
3. 从 ${BASE_BRANCH} 新建特性分支，补齐后端/前端/迁移与自动化测试，确保 PHPUnit 与 PHPStan 全绿，用 git commit -s 提交推送，并用 \`gh pr create -R ${REPO} --base ${BASE_BRANCH}\` 打开 PR。
PEOF
fi

(cd "$REPO_DIR" && "$DEVIN" \
  --model "$FREE_MODEL" \
  --permission-mode dangerous \
  --respect-workspace-trust false \
  -p --prompt-file "$PROMPT") > "$WORK/oa-free-latest.log" 2>&1 || true

log "=== OA free channel run finished ==="
OAEOF

chmod +x "$SCRIPT"
bash -n "$SCRIPT"
echo "oa-free-runner.sh syntax OK"

cat > "$PLIST" <<PLISTEOF
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key>
  <string>com.assistant.oafree</string>
  <key>ProgramArguments</key>
  <array>
    <string>/bin/bash</string>
    <string>${SCRIPT}</string>
  </array>
  <key>StartInterval</key>
  <integer>1200</integer>
  <key>RunAtLoad</key>
  <true/>
  <key>StandardOutPath</key>
  <string>${BASE}/oa-free-launchd.log</string>
  <key>StandardErrorPath</key>
  <string>${BASE}/oa-free-launchd.log</string>
</dict>
</plist>
PLISTEOF

launchctl bootout "gui/$(id -u)" "$PLIST" 2>/dev/null || true
launchctl bootstrap "gui/$(id -u)" "$PLIST"
echo "Loaded com.assistant.oafree LaunchAgent (1-way free SWE channel)"
