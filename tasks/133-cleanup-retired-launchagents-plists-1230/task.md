# 133: Audit and clean up obsolete LaunchAgent plists (macOS Background Items /bin/bash entries) and auto-retire plists on pause
- Bootout and remove any obsolete/unknown com.assistant.*.plist not in the current active set.
- Upgrade backoff-wrap.sh so when a patrol enters auto-pause, it both unloads AND moves its .plist out of ~/Library/LaunchAgents/ into ~/agent-work/assistant/retired-plists/ so macOS Login Items no longer shows idle /bin/bash entries.
- Print the exact remaining active LaunchAgents for inventory.
