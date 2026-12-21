#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"

DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"
TASK_DIR="$(pwd)"

rm -rf "$TASK_DIR/fable_work"
mkdir -p "$TASK_DIR/fable_work"
cp "$TASK_DIR/prompt.md" "$TASK_DIR/fable_work/brief.md"

cat <<'FEOF' > "$TASK_DIR/fable_work/run_prompt.md"
阅读当前目录的 brief.md，严格遵守只读约束（严禁调用任何子代理、严禁修改任何代码仓库），将你独立撰写的完整中文 Markdown 战略与架构推演报告直接写入当前目录的 raw_fable.md，写完立即结束。
FEOF

START_TS=$(date +%s)
(
  cd "$TASK_DIR/fable_work" || exit 1
  "$DEVIN" --model claude-fable-5-2-medium --permission-mode dangerous --respect-workspace-trust false -p --prompt-file run_prompt.md > "$TASK_DIR/log_fable.txt" 2>&1
) &
PID=$!

TIMEOUT_SECS=600
TIMED_OUT=0
while kill -0 "$PID" 2>/dev/null; do
  NOW=$(date +%s)
  if [ $((NOW - START_TS)) -ge "$TIMEOUT_SECS" ]; then
    kill -TERM "$PID" 2>/dev/null || true
    sleep 3
    kill -KILL "$PID" 2>/dev/null || true
    TIMED_OUT=1
    break
  fi
  sleep 5
done
wait "$PID" 2>/dev/null
RC=$?
ELAPSED=$(( $(date +%s) - START_TS ))

cp "$TASK_DIR/fable_work/raw_fable.md" "$TASK_DIR/raw_fable.md" 2>/dev/null || true
SIZE=$(wc -c < "$TASK_DIR/raw_fable.md" 2>/dev/null || echo 0)

{
  echo "# Fable 5.2 独立推演：基于工程造价与律序双案例的 AI 应用终局与架构畅想"
  echo ""
  echo "- 模型：claude-fable-5-2-medium（单会话无子代理，硬超时 600s）"
  echo "- 退出码：${RC} | 超时：${TIMED_OUT} | 耗时：${ELAPSED}s | 产文字节：${SIZE}"
  echo ""
  echo "---"
  echo ""
  if [ -s "$TASK_DIR/raw_fable.md" ]; then
    cat "$TASK_DIR/raw_fable.md"
  else
    echo "（raw_fable.md 为空，以下附 log_fable.txt 末尾 80 行）"
    tail -n 80 "$TASK_DIR/log_fable.txt" 2>/dev/null || true
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/fable_work" "$TASK_DIR/log_fable.txt" "$TASK_DIR/raw_fable.md"
echo "=== RUN COMPLETE ==="
