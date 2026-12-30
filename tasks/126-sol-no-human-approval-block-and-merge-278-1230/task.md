# 126: Fix Sol false-reject on 0 GitHub human approvals and merge #278 (already verified 0 P0/P1 & CI green)
- Add explicit rule 5 to auto-audit.sh Sol prompt: single-owner repo with owner-authorized Sol merge; never reject for 0 GitHub human approvals / CODEOWNERS clicks or P2-only notes.
- Merge #278 if head is still Sol-verified 2c0d1a6544512922d6a81e8e73f8ca87ba1f9ad9 and remove Desktop/cloud-tasks/pr-278.md.
- Refresh live-monitor.sh immediately.
