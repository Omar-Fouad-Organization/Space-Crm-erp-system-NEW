# Accounting implementation progress

Last verified: 7 December 2026. Active branch codex/accounting-foundation; baseline 9173fdb. Master brief: owner attachment 3c71eb9f-9630-4da9-8ecb-e409378221cf/Pasted text.txt. Engineering language English; product Arabic RTL + English preserved.

MANDATORY OWNER DESIGN STEERING: every added accounting tab/page must match the existing Clients.tsx and DealsPage.tsx design system. Reuse existing Card, Table, Tabs, filters, Select, Button and Dialog components, spacing and header patterns. Do not introduce a separate accounting visual theme or modify shared design tokens. Include side-by-side responsive browser verification before reporting UI complete.

## Completed
- Phase0 source audit and read-only hosted inventory. ERP Laravel12.74/MariaDB10.11.20/98 tables; no accounting tables, no enrolled commission accounts. Existing data untouched.
- Seven required implementation documents created with current architecture, evidence paths, posting proposal, decisions, staged cutover and all24 acceptance cases.
- Verified official IFRS15/18 and ETA SDK entry references; applicability/issuer configuration not presumed. Workbook not found; no assumptions imported into actuals.
- Separate dependent feature branch created; both existing Draft PRs unmerged. No operational schema/flag/provider change.

## Phase1 working implementation (not complete)
- Added 11 separate accounting tables with no crm.resources changes, old-table rewrite, auto-backfill or live migration. Exact minor-unit money, entity/composite FKs, balanced-posting/immutable-history triggers, refused populated downgrade, policy ownership/effectivity and separate posting/cutover gates.
- Native Finance & Accounting route plus five tabs: Accounts, Periods, Policies, Journals and Trial balance. Uses Clients/Deals layout, original shared UI, actual persisted records and English/Arabic RTL. Existing Clients/Deals/shared CSS/UI files are byte-identical. Proposed chart is configuration only, not policy approval, investor classification or opening balances.
- Draft -> submit -> independent approve -> post; request-key payload conflict and replay protection; transactional immutable outbox/audit; no manual control-account posting until real reconciled subledgers exist. Native original-journal details and account-level posted trial balance available. GL-only linked reversal and posting-lock/finance-owner reopening added; they are not cash refunds or certified month/year closing.

## Actual verification so far
- First focused accounting API suite: 7 tests/54 assertions; expanded date/chart suite: 9/66; reversal/posting-lock suite: 11/81. Final focused accounting suite: 13 tests / 94 assertions PASS, including disabled readiness and own/team ownership versus broader exhibition access. A prior 403 expectation was corrected to the new consistent hidden-record 404; the denial itself remained enforced.
- Independent-process stale-snapshot races: 1 test/24 assertions PASS for duplicate post and post versus period lock. Uses only guarded disposable space_crm_test; no concurrent destructive suites against a shared database.
- Relevant accounting/legacy commission/invoice/workflow/attachment subset: 60 tests/467 assertions PASS before the reversal/posting-lock additions. Final broader financial/security subset (including both accounting and existing commission independent-process races): 65 tests / 534 assertions PASS before the final own-scope addition; final 13-test accounting suite then passed.
- 52 frontend tests PASS, TypeScript and Vite build passed on the initial slice. Final updated UI typecheck and production build PASS; new route coverage is 40 sidebar destinations.
- Real isolated Laravel/MySQL + Chromium: 7 native browser checks PASS, including persisted draft/independent approval/post/100.01 EGP balanced TB; one outbox, unchanged synthetic legacy CRM sources, zero JS errors. Synthetic database acct_ui_* separate from unit tests. Original Clients/Deals and new accounting screenshots compared; settled English desktop and Arabic mobile native dialogs inspected, no body overflow. Additional native browser cycle: 4 checks PASS for linked reversal, posting lock/designated-owner reopening, legal-entity/proposed-chart preview, unchanged original synthetic CRM rows, exactly 2 posted journals/2 outbox events/1 reversal. Final read-only English desktop/Arabic mobile dialogs PASS after rebuild and scope hardening.
- Browser setup corrections: seeded the required company-settings fixture after empty-synthetic-schema initialization; corrected heading and portal-option selectors. These were fixture/harness failures, not passed production tests or application-design changes. No live logins attempted.

## Exact continuation state
ERP branch codex/accounting-foundation based on 9173fdb; review checkpoint being prepared; use git log and the dependent Draft PR for exact committed head. Website untouched. No full GitHub CI result at document-write time; report its exact result separately in the Draft PR. Unit harness held in command session; metadata outputs/stage5-validation/temporary-backends.json (private envs excluded from source). Existing loopback test MySQL33198. Browser backend/DB metadata in outputs/accounting/browser-private.json contains synthetic secrets: do not print or commit. Browser process closed; synthetic source DB retained for targeted checks. Financial scripts/outputs stay outside ERP repository.

Next: complete Linux full CI / review of the checkpoint; complete remaining scope/security cases, entity membership management, tax-code approval/versioning, effective policy supersession, robust rejection/version workflow and reconciliation-aware closing dependencies before marking Phase1 complete. Add exact test evidence to docs; commit/push focused checkpoint and keep any dependent PR Draft. Continue Phases2-7 from implementation plan; do not call this the full accounting system.

## Required next verification
Use existing isolated harness and strict TestCase identity checks; run focused financial tests before wider regressions. Prove balances/immutability/approval/replay/close concurrency; preserve legacy finance/commission/booking behavior. Inspect actual artifacts/downloads before claiming exports. Record exact commits/runs and update this file before a session boundary.

## Not complete / not activated
Phases1-7 not complete. No operational GL posting/cutover, automatic history replay, ETA/SMTP/provider operation, new commission recognition or payout activation. Policy framework/finance owner/legal entity, tax/payroll/FX rules, investor terms, event month/envelope split, source workbook, external credentials and approved opening balances remain unresolved. Continue independent code/tests; isolate only the dependent activation. Do not report the complete accounting system delivered based on these documents.
