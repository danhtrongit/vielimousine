# Verification spec (for verifiers of reviewer reports)

Repo root: /Users/danhtrongit/Projects/vielimousine. NEVER read archives/, node_modules/, dist/, vendor/. READ-ONLY except your output file.
Severity definitions are in docs/review-2026-11-24/raw/REVIEW-SPEC.md.

For EVERY finding of severity high or medium in the input report:
1. Open the cited file:line and the surrounding code paths (callers, validators, permission callbacks) needed to judge it. Do not trust the reviewer's description.
2. Verdict: CONFIRMED (real, severity right), ADJUSTED (real but severity should change; give the new severity), REJECTED (false positive; give the concrete reason with file:line evidence), DUPLICATE (same root cause as another finding; name it).
3. For CONFIRMED/ADJUSTED, write a precise fix recipe: files and functions to change, behavior after the fix, and a test idea. Keep the business intent in mind (Vietnamese hotel + limousine booking; roles: administrator, vie_admin?, vie_sales, vie_hotel_manager etc. — read the role/capability definitions in the code to be exact).
Low findings: copy them through unchanged with verdict UNVERIFIED-LOW.

Output file format (markdown):
### <ID>. <title>
- Verdict: CONFIRMED|ADJUSTED|REJECTED|DUPLICATE  · Final severity: high|medium|low
- Location: file:line (corrected if the reviewer's was wrong)
- Evidence: 1-3 sentences
- Fix recipe: (for CONFIRMED/ADJUSTED)
- Fix area: backend-php | admin-app | public-app | theme-php  (to group fix work)

End with a table: ID | final severity | verdict | fix area.
Final reply to the caller: <= 10 lines (counts by verdict and final severity).
