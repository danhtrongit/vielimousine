# Fix spec (shared by all fix workers)

Repo root: /Users/danhtrongit/Projects/vielimousine. Code in vielimousine-child/ (PHP 8.2 backend in inc/src, Vue admin-app, Vue public-app).
Verified findings live in docs/review-2026-11-24/raw/<AREA>.verified.md (Evidence + Fix recipe). Original reports: raw/<AREA>.md.

HARD RULES
- Edit ONLY the files your package owns (listed in your task). Several workers run concurrently on other files. If a fix truly needs a change in a file you do not own, do NOT edit it: describe the needed change under "Blocked / handoff" in your report.
- Never read/search archives/, node_modules/, dist/, vendor/. No git commit/push/branch/stash/checkout/reset. Do NOT run `npm run build` (rewrites committed dist/).
- Preserve existing architecture: DI Container, Repository/Service layers, prepared statements ($wpdb->prepare), HookRegistry constants, Validator schemas, existing error/exception types and REST error format. Keep code style (strict_types, final classes, typed props).
- Business context: Vietnamese hotel + limousine combo booking. Money is integer VND. Timezone Asia/Ho_Chi_Minh (use WordPress current_time / wp_timezone consistently with surrounding code). User-facing strings in Vietnamese with correct diacritics.
- Roles/capabilities: read the role/capability definitions in inc/src/Service/Auth/RoleInstaller.php before changing permission logic.
- Fix root causes, handle edge cases, keep type safety. No speculative refactors outside the listed findings.
- Tests: add or extend tests for each logic fix where the existing harness allows (inc/tests/unit/*.php run with plain `php <file>` and stub WP; follow existing patterns, e.g. booking-quote-*-test.php). E2E files in inc/tests/*-e2e.php need WordPress and cannot be run here: you may extend them but say so.

VERIFICATION (run all, paste the tail of each in your report)
- `php -l` on every PHP file you changed
- `cd vielimousine-child && for f in inc/tests/unit/*.php; do printf '%s: ' $(basename $f); php $f 2>&1 | tail -1; done`
- If you touched admin-app: `cd vielimousine-child/admin-app && npx vue-tsc --noEmit && npx vitest run`
- If you touched public-app: `cd vielimousine-child/public-app && npx vue-tsc --noEmit`
(Another worker's in-progress edits may make an unrelated test fail; if so, name the failing file and why it is unrelated.)

REPORT: docs/review-2026-11-24/raw/FIX-<PKG>-report.md with: per ID -> FIXED / PARTIAL / NOT-FIXED, what changed (file:function), tests added, verification tails, "Blocked / handoff" list. Final reply to caller <= 12 lines.
