# 131: Add adaptive exponential backoff (5m -> 10m -> 20m -> 30m -> auto-pause) to 1.x patrol LaunchAgents
- Wraps com.assistant.agyfix, com.assistant.autofix, and com.assistant.autoaudit with backoff-wrap.sh.
- Stages: 5m (4 idle ticks) -> 10m (3 idle ticks) -> 20m (3 idle ticks) -> 30m (3 idle ticks) -> paused (zero polling until resumed).
- Any active task or busy lock immediately resets back to 5m.
