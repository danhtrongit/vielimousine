# Regression review spec (round 2)
Repo root: /Users/danhtrongit/Projects/vielimousine. Branch feat/payment-email-full-review; all changes are UNCOMMITTED vs HEAD (`git diff HEAD -- <paths>` plus untracked files from `git status --short`).
Read docs/review-2026-11-24/raw/REVIEW-SPEC.md for severity definitions and report format. READ-ONLY except your report. Never read archives/, node_modules/, dist/, vendor/.
Goal: find NEW high/medium problems INTRODUCED OR LEFT by this round of changes in your scope (logic, money, security, data, UX/UI, a11y, Vietnamese copy, type safety), and any high/medium issue in your scope that the round-1 reports missed. Docs: docs/review-2026-11-24/ISSUES.md lists everything already found/fixed — do not re-report FIXED items unless the fix is wrong (then say so with evidence).
Be precise and evidence-based (file:line you actually read). Prefer fewer, real findings over speculation. Create the report early and append as you go.
