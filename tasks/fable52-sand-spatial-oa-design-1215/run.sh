#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"

DEVIN="/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin"

mkdir -p fable_work
cp task.md fable_work/task.md
cat <<'FEOF' > fable_work/prompt.md
阅读当前目录的 task.md，严格遵守其中全部护栏（严禁调用任何子代理、纯只读不改任何文件、严禁读取旧版生产 saiadmin 代码），完成只读调研与方案设计后，将完整中文 Markdown 报告写入当前目录的 raw_fable.md，写完立即结束。
FEOF

START_TS=$(date +%s)
(
  cd fable_work || exit 1
  "$DEVIN" --model claude-fable-5-2-medium --permission-mode dangerous --respect-workspace-trust false -p --prompt-file prompt.md > ../log_fable.txt 2>&1
) &
PID=$!

# 12 分钟硬超时保护，防止失控消耗额度
TIMEOUT_SECS=720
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

cp fable_work/raw_fable.md raw_fable.md 2>/dev/null || true
SIZE=$(wc -c < raw_fable.md 2>/dev/null || echo 0)

{
  echo "# sand-spatial + sand-oa 一期架构设计（Fable 5.2 主设计）"
  echo ""
  echo "- 模型：claude-fable-5-2-medium（单会话无子代理，硬超时 720s）"
  echo "- 退出码：${RC} | 超时：${TIMED_OUT} | 耗时：${ELAPSED}s | 产文字节：${SIZE}"
  echo ""
  echo "---"
  echo ""
  if [ -s raw_fable.md ]; then
    cat raw_fable.md
  else
    echo "（raw_fable.md 为空，以下附 log_fable.txt 末尾 80 行）"
    tail -n 80 log_fable.txt 2>/dev/null || true
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
