# Current continuation

See [11 December continuation verification](accounting-continuation-verification.md) for the subsequent Chrome PDF fix, payroll controls/calculations, current/noncurrent presentation, coordinated acquisition returns and inactive ETA transport. Its dated results supersede the older unresolved entries below; this earlier checkpoint remains as the historical audit trail.

# Accounting completion review

Status: implementation and independent verification in progress. This is the current scope inventory; earlier chronological “next boundary” entries in the accounting documents are historical, not a current completion claim.

The owner requested a complete integrated review, rather than further isolated additions. Baseline: `ae67b463ad4a8b704fbad03ea7f71d0bb733f9fc`, branch `codex/accounting-foundation`. No deployment, operational migration, merge or external financial activation is authorized by this work. Existing business data and Clients/Deals components are preserved.

## Current implementation map

| Original brief area | Evidence and present status |
|---|---|
| Original CRM, booths, sponsorships, payments, commissions | Existing authorities retained. The new browser cohort hashes original clients, deals, booths, CRM invoices, receipts, installments, commissions and issued sales invoices before/after the combined asset/treasury cycle. All hashes matched. Complete core/portal/CMS regression remains part of final verification. |
| GL, effective policies/taxes, source ownership | Existing ledger/outbox, entity mutex, immutable source plans, control accounts and policy versions are reused. No second GL or automatic financial adoption is introduced. |
| Sales, refunds, chargebacks, historical openings and commission continuity | Existing implementations retained. Four full-run failures were traced to synthetic December 9 cash fixtures using a moving policy clock. Freeze that test class to its documented date; all 14 post-cutover policy cases subsequently passed in the focused 30-test bank/forecast run. No production commission rule was changed. |
| Assets and inventory | New `AccountingLifecycle`: original supplier cost line → asset/stock registration → elapsed depreciation, transfers/disposal or quantity consumption/write-off. Reviewed physical counts retain book quantity, observed quantity and variance; linked shortage write-offs cannot exceed original evidence and preserve cumulative original cost. Surplus observations never create invented acquisition value. Existing protected asset controls and operating entries remain authoritative. Supplier credit against lifecycle-owned acquisition cost is blocked pending an explicitly reconciled return/cost correction; do not call this a completed asset-return workflow. |
| Treasury/funding | Independently approved cash-account identities, internal EGP transfers, actual bank fees, reviewed debt/equity agreement, funding receipt/principal return/interest. No investor percentage or automatic bank execution is invented. Existing FX authority remains separate. |
| Employee expenses | New `AccountingEmployeeExpenses`: original HR employee/mapping, float, merchant-bill claim, reimbursement, unspent float return, retained void/replacement. Salary and commission expense/cash are not reposted. Current payee cannot review own source or journal. |
| Payroll | Existing whole-month contract/run/settlement/correction/opening workflows retained. New optional reviewed calendar-day proration supports evidenced joiners/leavers. Original no-policy path remains unchanged. Statutory tax/contribution calculation, employer contribution schedules, bank instruction exports and variance alerts still require completion/review; manual approved deductions are not statutory certification. |
| Procurement | Original order/acceptance/invoice/settlement logic retained. Optional actual invoice due date now retained for dated aging. Missing original terms remain undated. No existing invoice is rewritten. |
| Bank reconciliation | Existing exact matches retained. New partial/many-to-many allocations share actual remaining capacities and independent bank review, with no GL effect. Bounded XLSX reader rejects formulas, macros, external relationships and malformed/oversized workbooks; literal original bytes are encrypted and retained alongside canonical evidence. Focused tests passed. A real independent-process oversubscription test passed. Native Chrome completed seven partial/many allocations and independent review of a 520.00 EGP closing balance. |
| Budgets/forecast | Existing complete budget versions and commitment reductions retained. New reviewed dated cash scenarios, actual registered cash at explicit base date, monthly projection, daily closing liquidity gap and independent 6,000/7,000/8,000 EGP/m² sensitivity. These are management assumptions, never contract prices, collections, VAT or commission facts. Focused tests passed. |
| Management statements | New dated customer/supplier aging, direct classified cash movement and equity rollforward. Existing trial balance/P&L/balance sheet/general ledger retained. Year-end transfer/reversal no longer erases original P&L presentation. New indirect cash-flow reconciliation retains original journal/account line drilldowns and bridges profit to classified operating cash. Reviewed current/noncurrent mapping/disclosures and some supporting schedules remain actual code gaps. |
| Issued documents/exports | New protected immutable EN/AR PDF archive for approved operating sources, posted journals and issued sales invoices/credits/debits, with retained number, source snapshot and SHA-256. Actual PDF rendering inspected. Management statement XLSX and bilingual PDFs passed protected download/content tests. All eight statement PDF pages and both purchase-order PDF pages were rendered and visually inspected. A separate spreadsheet engine opened and rendered all four XLSX sheets, verified typed AR 10,260.00 and balanced debits/credits; native Microsoft Excel was not tested. These are not ETA-valid fiscal documents or verified email deliveries. |
| Approval authority | New prospective finance-owner-reviewed entity/event/domain/kind/amount mandates. Module/entity/record/employee checks and maker/payee separation remain enforced. Immutable use proof retained. Focused approval tests passed, including SQL rejection of understated mandate exposure calculated against the retained source plan. This does not delegate bank review, policy approval or period close automatically. |
| Close/reopen/year-end | New independently reviewed frozen books and bank reconciliation evidence, explicit period/year close/reopen, source-owned reporting-year result transfer/reversal and P&L posting fence after year-end. Tests passed. Internal close is not external statutory certification. |
| Private financial supporting uploads | Existing client/exhibitor private attachments remain intact. New source-scoped private financial PDF evidence retains immutable revisions, original SHA-256, quarantined asynchronous scan results, independent owner/mandate review, change requests and protected clean-only downloads. Distinct view/upload/review permissions also enforce original source/domain/exhibition/employee scopes. It never rewrites financial source approval or GL. Live activation remains blocked on real scanner/worker verification; local synthetic scanner responses do not prove an actual engine. |
| ETA/eReceipts/withholding | Effective tax rates and original-treatment credits exist. Authenticated ETA submission/signing/status/retry, eReceipts and registration-specific withholding/certificates are not complete. Missing issuer credentials are an activation prerequisite, but must not be presented as the only missing work. |
| Real mail/WhatsApp | Preserve existing transport/onboarding and disabled gates. Domain mail is on a separate server whose access is pending; WhatsApp sender/API is not provisioned. No live recipient campaign or paid provider was created. Queued/logged is not delivered. |
| History/cutover | Existing explicit customer/commission/salary openings, zero-balance paths, correction evidence and paired isolated restore pattern retained. Already-earned/remitted-tax legacy revenue and some acquisition/settlement histories require explicit supported reconciliation before adoption. Never reset/adopt operational records implicitly. |

## Actual evidence so far

- Lifecycle focused tests: 4 passed / 25 assertions.
- Management/year-end/reports: 13 passed / 65 assertions after correcting SQL alias and year-close status defects.
- Immutable PDF archive: 2 passed / 13 assertions; EN/AR pages rendered and inspected.
- Payroll proration plus original payroll/adjustments: 24 passed / 110 assertions.
- Employee expenses initial cycle: 2 passed / 10 assertions.
- Delegated approval plus lifecycle: 6 passed / 32 assertions after correcting Laravel regex-rule parsing.
- Partial bank/XLSX/forecast, original bank reconciliation, dated commission-policy tests: 30 passed / 159 assertions.
- Combined normal-login Chrome cycle: 13 independently reviewed lifecycle sources, exact combined balances, unchanged original CRM/commission/invoice hashes, EN desktop/AR mobile checks and zero page errors. Synthetic database only.
- Frontend checks at intermediate checkpoints: 53 tests, TypeScript and Vite build passed; repeat only for subsequent relevant changes.
- Final locked Composer audits: ERP and Website both report zero advisories and abandoned packages. ERP uses compatible Laravel 12.77.0, Guzzle 7.18.0, Carbon 3.15.2, CommonMark 2.10.11 patches and adds mPDF 8.3.2. Website security-only lock patches include Laravel 13.46.0, Guzzle 8.7.0, Carbon 3.15.2, CommonMark 2.10.11 and development laravel/mcp 1.4.0. No framework major or frontend dependency upgrade; no Website UI/content/application source edits. Final patched-runtime results are listed separately when complete.
- The first broad ERP run was interrupted/superseded after identifying four date-dependent failures and redundant concurrency teardown rebuilds. It is **not** a complete suite pass. A second broad run was interrupted to remove redundant isolated schema rebuilding; neither interrupted run is a full pass. The final complete regression uses serial guarded schema reuse and fails on warnings and risky tests.

All local evidence lives outside Git under `outputs/accounting` and `outputs/stage5-validation`. Private database descriptors, secrets, database dumps and temporary application copies must never be staged.

## Runtime and release boundaries

All tests use verified loopback MySQL port 33198, actual database identity checks, dedicated `space_crm_test` or a newly named `acct_ui_*` synthetic schema. Destructive ERP suites run serially. Browser cohorts use normal session/CSRF/auth-version enforcement and a private guarded test clock. No operational records are used.

The owned disposable MySQL commit-flush setting was changed to 2 to reduce local test disk overhead. These tests do not certify host crash durability. No hosted configuration was changed; a production configuration must not copy this test-only tuning.

Migration additions 24–30 are schema-first, additive authorities/evidence. Several later migrations narrowly replace existing trigger bodies after exact preflight matching. MySQL DDL is not transactionally reversible: back up both databases, keys, private files and trigger definitions, rehearse on an isolated clone, stop affected writes/workers, apply in sequence, verify triggers and deploy compatible code with new flags off before any deliberate activation. Populated `down()` paths intentionally refuse to destroy retained history. After new sources exist, rollback means preserving schema/history and forward correction or verified full restore, not reverting to code that cannot enforce the new source ownership.

Do not call the complete original accounting brief done while the code gaps above remain. Continue independent implementation; distinguish actual code gaps from owner-policy, external credential and production-validation prerequisites.

## Additional actual verification

- Export/lifecycle controls: 11 tests / 60 assertions passed.
- Isolated committed-schema reuse and bank concurrency: 5 tests / 40 assertions passed, with no risky-test result.
- Mandate SQL exposure, management/indirect cash flow and exports: 10 tests / 54 assertions passed.
- Employee-expense privacy and original document/report rules: 11 tests / 49 assertions passed.
- Inventory counts, linked shortage resolution and bilingual original purchase-order PDFs: 20 tests / 101 assertions passed.
- Native Chrome indirect cash-flow cycle: ending cash 570.00 EGP; financing +500.00, investing +90.00, operating -20.00. Original profit -130.01 plus indirect adjustments +110.01 equals operating -20.00. Original CRM and all posted journal balances remained unchanged by report/classification operations.
- Native Chrome XLSX download succeeded. PDF HTTP/download tests and rendered bytes passed; Chrome PDF delivery remains unresolved: authenticated request context received valid PDF200 while browser fetch received an empty204, and native-link checks were cancelled. No authentication, TLS, browser protection or security gate was disabled. Do not call this browser PDF delivery passed.
- ERP PR6 and Website PR4 were verified open, Draft and unmerged. No GitHub Actions result is asserted for local unpushed changes.

## Full regression and final security patch distinction

The complete ERP run `completion-all-systems` passed **626 tests / 6,960 assertions**, 918.23 seconds, with warning/risky failures enabled. That immutable test-runtime snapshot contains the completion batch through inventory counts, indirect statements, document privacy and source PDFs, before the new financial-evidence files and final CommonMark patch. Do not describe it as a full-suite pass for subsequent changes.

The separately patched Website full suite `completion-security-regression` passed **126 tests / 810 assertions**, one skipped real-engine restart test (127 discovered), 38.53 seconds. The skipped case requires the actual live scanner and is not a pass. ERP final-patch cross-application/evidence regression is tracked separately. No GitHub Actions result is claimed for these local changes.

## Financial evidence worker and retention contract

- Authenticated routes: `GET /api/accounting/{entity}/evidence-sources`, `GET/POST /api/accounting/{entity}/operations/{operation}/evidence`, `POST /api/accounting/{entity}/evidence/{id}/retry`, `POST .../review`, `GET .../download`. Source choices are limited to latest200 authorized sources; revision history lists latest100, not a completeness guarantee.
- Upload multipart fields: PDF `file` (maximum2MiB), UUID `command_key`, `label`, `reason`, optional current `supersedes_id`. The original name never determines storage paths. Files are under private local `accounting-evidence`, excluded from public serving. Retain files, application keys, tables, scans, reviews and audits in backups.
- `ACCOUNTING_EVIDENCE_ENABLED=false` and `ACCOUNTING_SCANNER_VERIFIED=false` remain defaults. Configure the approved private TLS endpoint, CA and optional mTLS identity only in server secrets. The reused scanner checks PING/PONG, VERSION signature freshness and INSTREAM, validates peer certificate/hostname, and never disables TLS verification.
- A dedicated supervised `accounting-evidence` queue worker must have a timeout45 seconds, bounded3 attempts/backoff30/120/600 and queue retry_after strictly greater than timeout. The existing application queue connection must support the deployment; do not silently switch production to synchronous uploads. Verify restart/retry/failed-job recovery against the actual engine before flag activation.
- Upload commits before dispatch. A queue outage leaves a retained quarantined record; an authorized explicit retry reschedules it. Duplicate jobs serialize the same evidence and cannot duplicate final scan/review. Missing, altered, infected or unscanned bytes cannot download or be reviewed. Scanner outages retry and fail closed.
- Review and download recheck current source/entity/domain/employee permissions and hash. Only the current revision may receive a new review; earlier immutable review and scan proof remain visible. A supporting-file review neither approves the financial source nor proves ETA validity. No automatic evidence-required policy was imposed on legacy sources.
- Native normal-session browser check verified the new shared-style Documents card with uploads disabled and no JavaScript errors. The earlier initial tab lookup failure was a harness race/case mismatch, corrected using exact existing `Financial documents` and browser waiting. This browser check is not a live malware-scan proof.

## Final focused results and recovery evidence

- `completion-evidence-security`: 9 tests discovered, 7 passed and 2 failed due to new test expectations. All three real signed HTTP integration cases passed: CMS upload/save/public readback, first-party registration/ticket/gate/withdrawal and original readiness upload/submission/review/replacement/download. ERP and Website test copies used their final patched Composer locks. The two failed evidence assertions were corrected to use a normal finance actor rather than intentional super-admin override behavior and to expect exactly one dispatched scan job.
- `completion-evidence-final`: **13 passed / 72 assertions**, 69.08 seconds. Covers final financial-evidence migration and integrity triggers, quarantine/unavailable/infected/tampered/replay/size/permission checks, independent revision review, immutable history, original bilingual source PDFs, employee-expense privacy and approval mandates. No failed/warning/risky result. Test scanner responses are isolated test doubles, not a real-engine activation claim.
- Latest frontend result: **53 passed**, TypeScript and production Vite build passed after financial-evidence UI. Changed PHP syntax: **72 files passed**.
- Locked ERP frontend dependency check: npm registry bulk advisory API evaluated all365 package versions using installed semver; zero applicable advisories. The npm CLI was unavailable, so this is not represented as an `npm audit` CLI result. Both Composer locked audits have zero advisories/abandoned packages.
- Paired isolated restore: ERP **174 tables / 454 rows / 198 trigger definitions** and Website **37 tables / 34 rows / 0 triggers** restored into separately named new schemas. Exact per-table row hashes and trigger bodies matched; source databases remained unchanged. This is not certification of hosted/operational backups. No retained file, key or original source cohort was deleted.

## Remaining completion prerequisites

The system is not yet the complete original accounting brief. Actual code gaps still include ETA/eReceipt signing/submission/status/retry integration, approved statutory payroll contribution/tax schedules and bank instructions/variance alerts, versioned current/noncurrent disclosures, acquisition credit/return correction and some explicit historical recognition/import cases. Owner-approved payroll/issuer rules are requested rather than guessed. Credentials, signing identity and bank/provider contracts are separate activation dependencies; they do not excuse missing adapter code. Real mail/WhatsApp delivery, actual financial-evidence scanner/queue activation and the unresolved Chrome PDF download must also be verified before a full completion claim.

No merge, deployment, operational migration, production data edit or paid service activation occurred. Draft PRs remain unmerged.
