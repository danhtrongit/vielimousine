# Review spec (shared by all reviewers)

Repo root: /Users/danhtrongit/Projects/vielimousine. Product: Vietnamese hotel + limousine combo booking site.
WordPress child theme in vielimousine-child/: PHP 8.2 backend (inc/src: DI Container, Repository, Service, Http/Controllers REST, Validation, Email, Cron, Schema),
Vue 3 + TS + PrimeVue admin SPA (admin-app/src), Vue 3 public booking SPA (public-app/src), PHP theme templates (single-hotel.php, templates/, inc/templates/).

RULES
- READ-ONLY. Do not modify, create, or delete any file except your own report file.
- NEVER search or read: archives/, node_modules/, dist/, vendor/, .git/.
- Only review the paths assigned in your task. Read the code carefully; every finding must cite a real file:line you actually read.
- An older review exists at docs/code-review-2026-06-18-full-theme-review.md. Many items there may already be fixed. You may use it as a hint, but only report what is STILL true in the current code.
- Do not report pure style nits. Focus on: logic bugs, data integrity, money/price correctness, race conditions, security/authz, error handling, validation gaps, broken or confusing UX, UI defects (layout, responsiveness, accessibility, missing loading/empty/error states, Vietnamese copy errors), performance problems with real impact.

SEVERITY
- high: wrong money/price/stock, data loss or corruption, security/authz hole, core flow broken (booking, payment, order management), crash on a realistic path.
- medium: incorrect behavior on a realistic edge case, missing validation with user impact, UX defect that confuses/blocks users or staff, missing error/loading state on important actions, notable a11y/responsive break, perf issue with visible impact.
- low: minor polish, rare edge, cosmetic.

REPORT FORMAT (markdown, write to the report path given in your task)
For each finding:
### <PREFIX>-<n>. <one-line title>
- Severity: high|medium|low
- Category: logic|security|data|ux|ui|a11y|perf|validation
- Location: path/to/file:line[-line]
- Problem: what is wrong (2-5 sentences)
- Failure scenario: concrete input/state -> wrong result
- Suggested fix: concise

End with a summary table: counts per severity.
