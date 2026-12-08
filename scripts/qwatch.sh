#!/bin/bash
# 助理任务队列 v2：launchd com.assistant.queue 每 5 分钟调用；任务在 GitHub supdger/sandadmin 分支 assistant-queue 的 tasks/<名>/，结果推回 results/<名>/。最多同时跑 5 项（老板 2026-11-30 定）。脚本自动从 scripts/ 更新。
A=~/agent-work/assistant; Q=$A/q; MAX=4; cd "$A" || exit 0
# 按限流规律贴近满负载控制免费并发（老板 2026-12-07 定）：美西白天 09-17 点上限 3 槽、晚间 18-08 点上限 4 槽；限速减 1（最低 2），30 分钟无限速立刻加 1 回探上限
H=$(TZ=America/Los_Angeles date +%H | sed 's/^0//')
CAP=3; [ "$H" -ge 9 ] && [ "$H" -lt 18 ] && CAP=2
MAX=$CAP
F="$A/.maxslots"
if [ -s "$F" ]; then read SL ST < "$F"; MAX=${SL:-$CAP}
  if [ "$MAX" -lt "$CAP" ] && [ $(( $(date +%s) - ${ST:-0} )) -ge 1800 ]; then MAX=$((MAX+1)); echo "$MAX $(date +%s)" > "$F"; fi
  [ "$MAX" -gt "$CAP" ] && MAX=$CAP
fi
export LC_ALL=en_US.UTF-8
G=~/agent-work/grokbot/交接-实时进度.md
# 锁超过 10 分钟视为上次被杀后残留，清掉（2026-12-06：12-02 暂停时残留的锁让队列卡死四天）
lock() { until mkdir "$A/.gitlock" 2>/dev/null; do [ -n "$(find "$A/.gitlock" -maxdepth 0 -mmin +10 2>/dev/null)" ] && rmdir "$A/.gitlock" 2>/dev/null; sleep 2; done; }
unlock() { rmdir "$A/.gitlock" 2>/dev/null; }
lock
if [ ! -d "$Q/.git" ]; then git clone -q -b assistant-queue https://github.com/supdger/sandadmin "$Q"; fi
git -C "$Q" pull -q --rebase --autostash origin assistant-queue
# 本地有没推上去的结果就补推（2026-12-06：12-02 起工作区有改动，rebase 失败，结果在本机攒了 4 条没推）
[ -n "$(git -C "$Q" log origin/assistant-queue..HEAD --oneline 2>/dev/null)" ] && git -C "$Q" push -q origin assistant-queue
unlock
# 自更新（mv 原子替换，不影响正在跑的旧进程）
for s in qwatch.sh runjob.sh; do
  if [ -e "$Q/scripts/$s" ] && ! cmp -s "$Q/scripts/$s" "$A/$s"; then cp "$Q/scripts/$s" "$A/.$s.new" && mv "$A/.$s.new" "$A/$s"; fi
done
# 暂停开关（老板 2026-12-02 额度问题）：队列根目录有 PAUSE 文件就停掉正在跑的队列任务，不再起新任务
if [ -e "$Q/PAUSE" ]; then
  pkill -f "$A/runjob.sh" 2>/dev/null; pkill -f -- "--prompt-file" 2>/dev/null
  date > "$A/.paused"; exit 0
fi
hq() { # 结果推回后追加一段到 grokbot 实时进度（时间/任务名/状态/结论/结果路径）
  n=$1; f=$Q/results/$n/RESULT.md; st=done
  tail -1 "$A/$n/status.log" 2>/dev/null | grep -q "gave up" && st=failed
  if [ ! -e "$G" ]; then
    printf '# 助理队列实时进度\n\n由助理队列自动维护，grokbot 开工先读；汇报口径见 交接-进度汇报口径-1119.md 和 交接-给老板汇报规范-1119.md\n' > "$G.new" && mv "$G.new" "$G"
  fi
  {
    printf '\n## %s · %s · %s\n' "$(date '+%Y-%m-%d %H:%M')" "$n" "$st"
    if [ -e "$f" ]; then
      s=$(awk 'c&&i>0&&(!NF||/^#/){exit} c&&i>0{print;i++;if(i>=5)exit;next} c&&/^#/{exit} c&&NF{print;i++;next} c{next} /^#+.*结论/{c=1}' "$f")
      [ -n "$s" ] || s=$(awk '{if(i>0&&(!NF||/^#/))exit; if(!NF||/^#/)next; print;i++;if(i==5)exit}' "$f")
      if [ -n "$s" ]; then printf '%s\n' "$s"; else echo '（RESULT.md 无正文）'; fi
    else echo '（无 RESULT.md）'; fi
    echo "结果：$Q/results/$n/"
  } >> "$G"
}
publish() {
  n=$1; lock; R=$Q/results/$n; mkdir -p "$R"
  for x in RESULT.md status.log; do [ -e "$A/$n/$x" ] && cp "$A/$n/$x" "$R/"; done
  [ -e "$A/$n/run.log" ] && tail -c 6000 "$A/$n/run.log" > "$R/run-tail.log"
  git -C "$Q" add "results/$n"
  git -C "$Q" -c user.name=assistant-queue -c user.email=queue@localhost commit -q -m "result: $n" || true
  git -C "$Q" pull -q --rebase --autostash origin assistant-queue; git -C "$Q" push -q origin assistant-queue
  unlock; date > "$A/$n/.published"; hq "$n"
}
running_swe() { c=0; for p in "$A"/*/.pid; do [ -e "$p" ] || continue; d=$(dirname "$p"); [ -e "$d/.published" ] && continue; grep -q '^swe-' "$d/model.txt" 2>/dev/null || continue; kill -0 "$(cat "$p")" 2>/dev/null && c=$((c+1)); done; echo $c; }
running_paid() { c=0; for p in "$A"/*/.pid; do [ -e "$p" ] || continue; d=$(dirname "$p"); [ -e "$d/.published" ] && continue; grep -q '^swe-' "$d/model.txt" 2>/dev/null && continue; kill -0 "$(cat "$p")" 2>/dev/null && c=$((c+1)); done; echo $c; }
# 补发：跑完但没推结果的
for d in "$A"/*/; do n=$(basename "$d"); [ -e "$d/.launched" ] || continue; [ -e "$d/.published" ] && continue
  grep -q "done $n\|gave up" "$d/status.log" 2>/dev/null || continue
  if [ -e "$d/.pid" ] && kill -0 "$(cat "$d/.pid")" 2>/dev/null; then continue; fi
  publish "$n"; done
# 错峰：每轮（5 分钟）最多起 1 个新任务，避免同时开工挤爆限流
started=0
for t in "$Q"/tasks/*/; do
  [ -e "$t/task.md" ] || continue; n=$(basename "$t")
  [ -e "$A/$n/.launched" ] && continue
  if grep -q '^swe-' "$t/model.txt" 2>/dev/null; then
    if [ -s "$A/.rl_until" ] && [ "$(date +%s)" -lt "$(cat "$A/.rl_until")" ]; then continue; fi
    [ "$(running_swe)" -ge $MAX ] && continue
  else
    [ "$(running_paid)" -ge 1 ] && continue
  fi
  [ $started -ge 1 ] && break; started=1
  mkdir -p "$A/$n"; cp -R "$t/." "$A/$n/"
  date > "$A/$n/.launched"
  ( bash "$A/runjob.sh" "$n"; ) >/dev/null 2>&1 &
  echo $! > "$A/$n/.pid"
done
exit 0
