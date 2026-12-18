#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"

DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"

# === STEP 1: Fable 5.2 主写方案 ===
mkdir -p fable_work
cp task.md fable_work/task.md
cat <<'FEOF' > fable_work/prompt.md
阅读当前目录的 task.md，严格遵守其中全部护栏（严禁调用任何子代理、纯只读不改任何文件、严禁起容器），完成调研与方案设计后，将完整中文 Markdown 方案写入当前目录的 raw_fable.md，写完立即结束。
FEOF

F_START=$(date +%s)
(
  cd fable_work || exit 1
  "$DEVIN" --model claude-fable-5-2-medium --permission-mode dangerous --respect-workspace-trust false -p --prompt-file prompt.md > ../log_fable.txt 2>&1
) &
FPID=$!

F_TIMEOUT=720
F_TIMED_OUT=0
while kill -0 "$FPID" 2>/dev/null; do
  NOW=$(date +%s)
  if [ $((NOW - F_START)) -ge "$F_TIMEOUT" ]; then
    kill -TERM "$FPID" 2>/dev/null || true
    sleep 3
    kill -KILL "$FPID" 2>/dev/null || true
    F_TIMED_OUT=1
    break
  fi
  sleep 5
done
wait "$FPID" 2>/dev/null
F_RC=$?
F_ELAPSED=$(( $(date +%s) - F_START ))
cp fable_work/raw_fable.md fable_draft.md 2>/dev/null || true
F_SIZE=$(wc -c < fable_draft.md 2>/dev/null || echo 0)

# === STEP 2: Astra 6.3 独立深审 ===
A_RC=-1
A_ELAPSED=0
A_SIZE=0
if [ -s fable_draft.md ]; then
  A_START=$(date +%s)
  "$CODEX" exec --skip-git-repo-check --model gpt-6.3-astra -c model_reasoning_effort=high --sandbox read-only -o raw_astra.md - < astra_prompt.md > log_astra.txt 2>&1
  A_RC=$?
  A_ELAPSED=$(( $(date +%s) - A_START ))
  A_SIZE=$(wc -c < raw_astra.md 2>/dev/null || echo 0)
fi

# === 汇总写入 RESULT.md 并清理临时工作目录 ===
{
  echo "# SandAdmin 1.x 架构归位与极简部署总方案（Fable 5.2 主写 + Astra 6.3 独立深审）"
  echo ""
  echo "- Fable 5.2 (claude-fable-5-2-medium)：RC=${F_RC} | 超时=${F_TIMED_OUT} | 耗时=${F_ELAPSED}s | 字节=${F_SIZE}"
  echo "- Astra 6.3 (gpt-6.3-astra high read-only)：RC=${A_RC} | 耗时=${A_ELAPSED}s | 字节=${A_SIZE}"
  echo ""
  echo "## 第一部分：Fable 5.2 主设计方案"
  echo ""
  if [ -s fable_draft.md ]; then
    cat fable_draft.md
  else
    echo "（Fable 未产出 raw_fable.md，附 log_fable.txt 末尾 60 行）"
    tail -n 60 log_fable.txt 2>/dev/null || true
  fi
  echo ""
  echo "---"
  echo ""
  echo "## 第二部分：Astra 6.3 独立深审与补漏"
  echo ""
  if [ -s raw_astra.md ]; then
    cat raw_astra.md
  else
    echo "（Astra 未产出 raw_astra.md，附 log_astra.txt 末尾 60 行）"
    tail -n 60 log_astra.txt 2>/dev/null || true
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md

rm -rf fable_work fable_draft.md raw_astra.md log_fable.txt log_astra.txt
