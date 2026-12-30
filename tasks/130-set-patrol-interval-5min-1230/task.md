# 130: Set patrol interval to 5 minutes (300s) across agy-fix, auto-fix, and auto-audit LaunchAgents
- Updates StartInterval to 300 in com.assistant.agyfix, com.assistant.autofix, and com.assistant.autoaudit plists (each has its own lock so running jobs never overlap).
- Reloads updated LaunchAgents via launchctl bootout/bootstrap.
