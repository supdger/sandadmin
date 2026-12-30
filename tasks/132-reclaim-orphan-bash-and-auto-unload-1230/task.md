# 132: Reclaim orphan/stale assistant bash processes and auto-unload paused LaunchAgents
- Terminate any stale/orphan bash processes under ~/agent-work/assistant/ older than 90 minutes (never touching active qwatch/runjob or current healthy runs).
- Clean stale temp workdirs older than 2 hours under auto-fix-work/.
- Upgrade backoff-wrap.sh so when a patrol hits auto-pause (30m x3 idle), it also unloads its LaunchAgent (launchctl bootout) so zero background bash ticks remain.
