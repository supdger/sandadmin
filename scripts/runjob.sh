#!/bin/bash
# usage: runjob.sh <name>   (task file ~/agent-work/assistant/<name>/task.md)
export LC_ALL=en_US.UTF-8
D=/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin
name=$1; W=~/agent-work/assistant/$name; cd "$W" || exit 1
log=run.log; tries=0
M=""; [ -s model.txt ] && M="--model $(cat model.txt)"
echo "[$(date)] start $name" >> status.log
T0=$(date +%s)
trap 'echo "$(date "+%F %T")	$name	${M#--model }	$(( ($(date +%s)-T0)/60 ))min	$(grep -c run_subagent run.log 2>/dev/null)subagent	$(grep -c "agy " run.log 2>/dev/null)agy" >> ~/agent-work/assistant/usage.log; cp ~/agent-work/assistant/usage.log "$W/usage-all.log" 2>/dev/null' EXIT
if [ -f run.sh ]; then
  bash ./run.sh >> "$log" 2>&1
else
  $D $M --permission-mode dangerous --respect-workspace-trust false -p --prompt-file task.md >> "$log" 2>&1
fi
# 免费模型限速（官方说法：平台算力容量限流，报错写“几秒到几分钟后重置、可重试”）：
# 同时运行数减 1（最少 2），等到报错写的重置时间再加 30 秒，在同一个会话里接着做（devin -c，不重读任务），每项最多 3 次；只限免费 swe 任务（老板 2026-12-06）
rl=0
while tail -c 4000 "$log" | grep -q "Reached free model rate limit" && [ $rl -lt 8 ] && grep -q '^swe-' model.txt 2>/dev/null; do
  rl=$((rl+1))
  F=~/agent-work/assistant/.maxslots; C=4; [ -s $F ] && read C T < $F; C=$((C-1)); [ $C -lt 2 ] && C=2; echo "$C $(date +%s)" > $F
  w=$(tail -c 4000 "$log" | python3 -c 'import re,sys; ms=re.findall(r"reset in ([0-9]+ hour[s]? ?)?([0-9]+ minute[s]? ?)?([0-9]+ second[s]?)?", sys.stdin.read()); s=0
if ms:
 h,m,sec=ms[-1]
 s=(int(h.split()[0])*3600 if h else 0)+(int(m.split()[0])*60 if m else 0)+(int(sec.split()[0]) if sec else 0)
print(s+60 if s>0 else 180)')
  echo $(( $(date +%s) + w )) > ~/agent-work/assistant/.rl_until
  j=$(( RANDOM % 90 )); w=$(( w + j ))
  echo "[$(date)] rate limited #$rl, max slots now $C, wait ${w}s (jitter ${j}s) then continue same session" >> status.log
  sleep "$w"
  $D $M --permission-mode dangerous --respect-workspace-trust false -c -p "刚才被免费模型限速打断了。从中断处接着做，不要重读任务文件和日志。全部完成后单独一行输出 === RUN COMPLETE ===。" >> "$log" 2>&1
done
while ! grep -q "=== RUN COMPLETE ===" "$log"; do
  tries=$((tries+1))
  if [ $tries -gt 0 ]; then  # 老板 2026-12-02：不再自动续跑，断了就停
    echo "[$(date)] gave up after $tries" >> status.log; exit 1; fi
  if tail -c 2000 "$log" | grep -qi "rate limit\|quota"; then sleep 900; else sleep 60; fi
  cat > resume.md <<P
# 续跑（第 $tries 次）：上一轮被打断
任务文件：$W/task.md（要求、约束、完成标记照旧有效，必须完整读）。
进度日志：$W/run.log（读末尾，弄清已完成到哪一步，不重复已完成的工作）。
从中断处继续，直到全部完成，最后单独一行输出 === RUN COMPLETE ===。
P
  echo "[$(date)] resume #$tries" >> status.log
  $D $M --permission-mode dangerous --respect-workspace-trust false -p --prompt-file resume.md >> "$log" 2>&1
done
echo "[$(date)] done $name" >> status.log
