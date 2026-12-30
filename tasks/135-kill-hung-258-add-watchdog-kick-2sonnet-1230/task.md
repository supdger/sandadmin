# 135: Kill deadlocked #258 Sonnet process, add 35m hard timeout to run_local_sonnet, and immediately start 2 fresh Sonnet 5.6 slots
- Terminate the deadlocked prompt-258.md devin process (stuck >51m waiting on a stale sibling) without touching the healthy OA swe-2-1-medium process.
- Add a 35-minute (2100s) hard watchdog timeout around run_local_sonnet in auto-fix.sh so no single PR can ever deadlock the 2-way lock again.
- Clear auto-fix.lock and immediately kick auto-fix.sh to launch 2 fresh parallel Sonnet 5.6 tasks (#264 + #261/#258).
