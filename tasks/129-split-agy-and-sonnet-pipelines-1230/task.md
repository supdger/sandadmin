# 129: Decouple Antigravity (agy) and Devin Local Sonnet 5.6 into two independent parallel pipelines
- Pipeline 1 (agy-fix.sh, own lock, LaunchAgent com.assistant.agyfix, every 10m): picks 1.x PRs with conflict/CI-fail that have NOT been Sol-rejected and NOT tried by agy yet (up to 2 concurrent); marks them in agy-tried.txt once attempted.
- Pipeline 2 (auto-fix.sh, own lock, max 2 concurrent temp cap -> auto-reverts to 1): picks 1.x PRs that ARE Sol-rejected OR already tried by agy (still red/conflicting) OR #264, and runs Devin Local Sonnet 5.6 directly without waiting on agy.
- Both pipelines kick off immediately so agy and Sonnet 5.6 run in parallel without blocking each other or colliding on the same PR.
