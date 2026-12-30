# 123: Fix auto-fix false dedup, agy sandbox, enforce 2-way temp cap, and kick immediately
- Only write auto-fix-seen.txt after git push actually advances remote HEAD.
- Auto-detect agy non-sandbox flag; fallback to Devin Local Sonnet 5.6 if agy produces no commit.
- Enforce max 2 concurrent (temporary +1 for 1.x backlog, auto-revert to 1 when 1.x backlog hits 0) with unrelated-module pairing.
- Clear stale auto-fix-seen.txt and immediately kick auto-fix.sh.
