# 124: Fix AUDIT_SEEN filename mismatch in auto-fix.sh (auto-merge-seen.txt -> auto-audit-seen.txt) and kick immediately
- auto-audit.sh writes rejected PRs to ~/agent-work/assistant/auto-audit-seen.txt, while auto-fix.sh was reading auto-merge-seen.txt (empty).
- Point auto-fix.sh to auto-audit-seen.txt and immediately kick auto-fix.sh so Sol-rejected PRs (#251, #278, #255, #258, etc.) immediately escalate to Devin Local Sonnet 5.6 (max 2 concurrent).
