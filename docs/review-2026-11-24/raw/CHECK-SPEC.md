# Fix-check spec (independent verification of a fix package)

Repo root: /Users/danhtrongit/Projects/vielimousine. NEVER read archives/, node_modules/, dist/, vendor/. No git commit/push/branch/stash/reset/checkout.
Other workers are editing other files concurrently; only judge the files of the package you are checking.

Inputs: the package report docs/review-2026-11-24/raw/FIX-<PKG>-report.md, the verified findings it targets (raw/<AREA>.verified.md), and the actual diff: `git diff -- <owned paths>` plus new untracked files in those paths.

For each targeted finding ID:
1. Read the diff and surrounding code. Decide: FIXED (root cause addressed, edge cases handled), PARTIAL (what remains), NOT-FIXED, or REGRESSION (fix introduced a new bug; describe it).
2. Look for NEW high/medium problems introduced by the diff (logic, security/escaping, type errors, broken UX, Vietnamese copy errors, behavior changes for valid data).
Run: `php -l` on changed PHP files; `cd vielimousine-child && for f in inc/tests/unit/*.php; do printf '%s: ' $(basename $f); php $f 2>&1 | tail -1; done`; vue-tsc/vitest for the touched app (admin-app: `npx vue-tsc --noEmit && npx vitest run`; public-app: `npx vue-tsc --noEmit`). If a failure is in files outside the package (another worker in progress), say so.

You MAY directly fix small, clearly-correct problems you find inside the package's owned files (<= ~30 lines total); list each such edit. Anything larger: describe precisely for a follow-up worker.

Write docs/review-2026-11-24/raw/CHECK-<PKG>.md: table ID | verdict | note; new issues (severity, file:line, fix); edits you made; command tails. Final reply <= 10 lines.
