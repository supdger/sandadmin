# 134: Consolidate all 6 assistant LaunchAgents into 1 single com.assistant.queue master dispatcher
- Creates ~/agent-work/assistant/master-tick.sh (60s tick) dispatching live-monitor (60s), qwatch (300s), agyfix/autofix/autoaudit via backoff-wrap (300s), and oa-free-runner (1200s), each under its own lock.
- Unloads and retires all other com.assistant.*.plist from ~/Library/LaunchAgents/ so macOS Login Items shows only 1 bash item.
- Updates com.assistant.queue.plist and reloads it cleanly after a brief delay so result push completes.
