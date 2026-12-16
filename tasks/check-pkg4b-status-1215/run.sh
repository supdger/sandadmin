#!/usr/bin/env bash
set -u
{
  echo "=== DATE ==="
  date
  echo "=== RUNNING DEVIN/RUNJOB PROCS ==="
  ps aux | grep -E 'runjob|devin --prompt|shdemo-pkg4b' | grep -v grep || true
  echo "=== QWATCH LOG TAIL ==="
  tail -n 30 ~/agent-work/assistant/qwatch.log 2>/dev/null || true
  echo "=== PKG4B DIR & STATUS ==="
  ls -la ~/agent-work/assistant/work/shdemo-pkg4b-oa-floorplan-ux-1215 2>/dev/null || ls -la ~/agent-work/assistant/shdemo-pkg4b-oa-floorplan-ux-1215 2>/dev/null || true
  tail -n 30 ~/agent-work/assistant/work/shdemo-pkg4b-oa-floorplan-ux-1215/run.log 2>/dev/null || tail -n 30 ~/agent-work/assistant/shdemo-pkg4b-oa-floorplan-ux-1215/run.log 2>/dev/null || true
  echo "=== SH-DEMO GIT LOG ==="
  git -C /Users/code/htdocs/shenghai/sh-demo/sandadmin log -n 5 --oneline 2>/dev/null || true
  echo "=== RUN COMPLETE ==="
} > RESULT.md
