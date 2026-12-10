# Accounting implementation plan

> Current consolidated completion scope, actual verification and remaining gaps: [Accounting completion review](accounting-completion-review.md). Historical entries below retain their original scope/date; they are not a current whole-system completion claim.


Branch: codex/accounting-foundation, dependent on unmerged ERP 9173fdb. Website Draft PR4 and ERP Draft PR6 stay unmerged. Use focused commits and resumable accounting-progress.md. No framework upgrades or existing-record cleanup. Existing interface/components are extended, not rebuilt.

| Phase / PR boundary | Working scope | Dependencies / acceptance / rollback |
|---|---|---|
| 0 audit | Seven accounting documents, actual source/schema/runtime evidence, decision register | No DB changes; inspect contracts not README assertions; preserve provenance. |
| 1 foundation | Entity membership, approved policy versions, chart, periods, dimensions, effective tax-code configuration, centralized GL posting/reversal, audit/outbox, native Finance & Accounting workspace | Synthetic maker/checker, balanced/invalid account, closed period, duplicate/concurrent post, immutability, entity/exhibition/payroll scopes. No actual posting until finance-owner policy/cutover approved. Additive schema only; never downgrade populated ledgers. |
| 2 sales bridge | Issued snapshots, obligation/tax allocations, installments, confirmed receipts vs pending checks, executed refund state, original-rate commissions and employee recovery, deferred recognition | Reuse CRM/commission authority; explicitly version legacy semantics; mandatory acceptance 1-9,17; preserve booth lock/cancellation. Unique source-event bridge, staged reconciliation. |
| 3 procurement/treasury | Suppliers, requests/PO/acceptance/AP/matching, expenses/advances/petty cash, bank import/matching/settlements | 10-12,20; supplier 100k advance + 150k invoice leaves 50k AP; never duplicated expense or commitment. No existing customer/employee duplication. |
| 4 payroll/assets/budgets | Effective approved payroll parameters, liability clearing, fixed assets/depreciation/prepayments, financing inputs, forecast envelope/commitments | 13-16; leave investor inputs unresolved; statutory rules need official review; 2m envelope not provision. |
| 5 tax/documents/email | ETA sandbox adapter/status versions/signing readiness, immutable bilingual issued PDFs/private evidence, existing approved mail queue | Current official ETA docs, issuer applicability/credentials/signing; external writes gated; queued != delivered; integration failures do not reverse books. |
| 6 reporting/closing | GL/subledgers, TB/statements/notes/comparatives/drilldown, indirect/direct cash flow, equity rollforward, aging, close/reopen/year-end | 18-23; reconciliations and usable numeric/formula-safe XLSX/PDF opened in real applications, management drafts until policies/disclosures approved. |
| 7 rehearsal/release | Repeatable preview/import, approved cutover mapping, isolated restore/replay/old-version compatibility, staging business review | 24; fresh paired authenticated backups and identity checks; exact-code CI; approved opening balances/cutover. Freeze only affected writers; rollback preserves new postings and evidence. |

## Decisions and activation owners
- Finance owner: legal entity/registration, accounting framework and reporting year, effective accounting policies, rounding/tax-point/recognition/deferred commission cost, control mappings and cutover/opening balances. Consequence: operational posting/cutover and compliance claims remain off until approved.
- Finance/HR/legal: payroll/statutory/proration/withholding/noncash commission eligibility and recovery agreements; employee privacy. Consequence: draft configuration/calculation tests only, no statutory payroll activation.
- Owner/financing parties: new investor amount/share/classification; no inherited previous terms. Consequence: unresolved funding forecast inputs, no accounting classification invented.
- Event owner: approved event month/dates and 2m envelope category split. Consequence: relative month labels stay relative; no dates or allocations invented.
- Tax owner: ETA registration/document version/signing and production authority. Consequence: independent adapter/test work proceeds, live consequential submission disabled.
- Mail administrator/owner: actual certificate-matching SMTP access and approved recipient. Existing array mailer is not delivery; preserve MX, no bulk sends.

Planning provenance: owner master brief dated this audit, not a verified workbook. EGP/m2 6000/7000/8000 excluding VAT are scenarios only; contract prices authoritative. Hall 7,370,000; operations 1,000,000; electricity/venue 500,000; one 2,000,000 shared allowance across final three months through approved event month. No sample actual journal is created by importing these assumptions. Rate 5% is current requested booth eligibility policy, versioned and contingent on confirmed eligible pre-VAT collections. No production VAT percentage inferred from the 14% synthetic acceptance fixture.

## 8 December2026 continuation status
Phase1 now includes append-only exact-decimal tax-code versions, prospective independently approved policy supersession, immutable journal rejection and linked editable corrections, plus stale-snapshot competition tests. Phase2 has a working authorized read/reconciliation API and immutable source-review snapshots, with native screens, but **not** source enrollment, issued invoice AR/deferred/VAT posting, cleared cash/allocations, executed refunds, commission GL bridging or recognition. Those writers require a deliberately versioned extension of existing source semantics; do not claim Phase2 complete from the review bridge. No phase or business workflow is implicitly activated.

## First issued/cleared/allocation posting checkpoint
Phase2 now implements the constrained new EGP/zero-opening stream: independently approved enrollment, one immutable whole-contract accounting invoice, actual manually reviewed clearing, allocation reservations and posted customer-control entries linked to the centralized journal boundary. Native source preparation/review and journal actions are in the existing Sales reconciliation tab. Historical records remain legacy sources. Source write/GL posting gates remain off outside isolated tests.

Next Phase2 work: source-aware credit/debit notes and executed refund/chargeback handling, safe pending-source void/amendment/retry flows, authoritative clearing-to-existing-commission-lot/GL reconciliation, performance recognition, provider fee/FX handling and reviewed historical opening/import fences. Do not activate broad financial operations with unsupported exception paths. ETA-issued document/signing/PDF/email integration and complete reporting/closing remain later phases. Keep the existing PRs Draft and retain old releases; this checkpoint is not a deployment or full accounting completion.

## Credit/refund and existing-commission GL checkpoint
This Phase2 continuation implements original-invoice cumulative credit allocation, separate refund approval and evidence-backed execution, source-aware CRM projections and the reviewed existing-commission GL mirror. It preserves original business rows, Clients/Deals visual primitives and legacy unenrolled workflows. New writes remain off by default; no implicit migration/activation of older deals occurs.

Next dependencies remain source-aware pending-draft void/amendment/recovery, commission-effect reconciliation before close, actual provider/fee/chargeback/FX contracts, approved historical cutover, performance recognition and deferred acquisition-cost lifecycle. Complete remaining master accounting scenarios with isolated fixtures as these capabilities are added. Do not upgrade draft source documents to statutory certification or assume all accounting phases are complete. No merge or deployment is part of this continuation.

## Continuation implementation status
The pending-source reservation-recovery and chargeback paths are implemented for the supported enrolled EGP stream. The treasury-first FX path follows the owner's choice: original bank currencies/rates/units plus EGP functional GL, independently approved mappings/policy and existing journal reviews. Sales FX remains excluded. Native tabs/cards/dialogs reuse the Clients/Deals design system; no new sidebar module or shared visual redesign.

Historical cutover has progressed to repeatable immutable opening previews with current source fingerprints, per-record errors, exact totals and finance-owner acknowledgment. Next work must implement and rehearse source-specific opening conversion and future transaction continuity before any activation. Do not enable an incomplete import by changing a flag. Resolve employee/commission lots, supplier/asset masters, FX openings and duplicate opening/history ownership explicitly; verify paired restore and before/after books. Complete posted FX/source corrections and remaining treasury exceptions before broad operational activation. Current flags remain disabled outside synthetic tests; PRs stay Draft and unmerged.

## Completed next priority: treasury/non-control openings
Implemented a separate opening-posting capability on the existing central journal boundary, native Cutover review workspace, immutable opening/evidence root, independently approved first journal, exact FX initialization, reviewed unposted cancellation and one-opening concurrency/idempotency guards. This follows the owner's foreign-bank-first scope; existing sales remains EGP and original business rows are not adopted or rewritten. Preparation is reversible with retained history; a posted opening has no manual reversal escape.

Next implementation boundary is source-specific historical customer adoption and forward invoice/clearing/allocation/credit/refund continuity, before extending to employee/commission lots or supplier/asset schedules. That requires reviewed source ownership, closing subledger reconciliation, duplicate opening/history fences and full subsequent transaction tests; it cannot be activated through the present treasury scope. Posted FX/opening correction and remaining treasury exceptions also need a separately reviewed path. Keep current PRs Draft/unmerged and operational gates off. No deployment/merge is authorized by this checkpoint.

## Completed next boundary: eligible historical customer sources
The existing Cutover review and sales ledger now support explicit original customer schedules, independent owner review, one-time source adoption with immutable provenance and later collection/allocation/credit/refund/chargeback continuity. No extra sidebar module, duplicate business master, dependency upgrade or operational activation. Adoption shares the existing atomic opening boundary, entity mutex, policy/period review and idempotency checks. The normal sales-event journal uniqueness and zero-history enrollment restrictions remain; historical evidence takes a dedicated opt-in path.

Next work must reconcile existing nonzero commission lots/employee balances and their future payout/recovery effects, then extend customer bases to prior adjustments, recognized revenue/remitted tax and fully settled/advance-only histories before those contracts can be adopted. Supplier/asset schedules, posted opening/FX correction and remaining operational closing/statutory gaps remain separate. Do not relax current blockers or use manual data edits to make an incompatible contract pass. Keep Draft PRs unmerged and current operational gates off.


## Completed next boundary: existing commission reconciliation
The current local change adds an immutable existing-lot opening schedule, exact employee control proofs, atomic future source-effect capture, independent GL bookings, reviewed unposted cancellation and FIFO posting. Native commission requests/reviews remain authoritative; the existing UI is extended inside Cutover review and unsupported actions are hidden only as a convenience, with server-side enforcement authoritative. No new business master, duplicated commission baseline, dependency upgrade, operational data edit, merge or deployment.

Next recommended bounded work: jointly reconcile historical customer invoice/receipt sources and nonzero existing commission lots in one first-opening package, retaining the current customer blockers until exact closing bases and post-cutover source interactions are proven. Start with supported unperformed/unremitted-VAT EGP contracts and original reviewed receipt-lot history; separately review prior adjustments, settled/advance-only balances, recognized revenue/remitted VAT and deferred costs. Do not enable this broader scope by deleting demo data or relaxing reconciliation checks. Current Draft PRs remain unmerged and all operational gates remain off.


## Completed boundary: explicit joint first-opening package
Reuse AccountingCustomerOpening, AccountingHistoricalCommissions, AccountingOpeningPosting, the central source-post hook and existing source/payout/recovery UI. Add only the immutable ownership link and joint source adapter needed to keep original sources and commission lots authoritative. Preserve the original no-commission/standalone paths; new scope is explicitly selected, gated and independently reviewed. Existing Clients/Deals/Payments/Finance/Commissions page layouts, sidebar/shared styles and dependencies remain unchanged.

Next bounded work should address a separately evidenced historical exception basis, starting with zero-positive-employee-control history or prior financial adjustments/fully settled/advance-only contracts as approved. Do not relax current eligibility, fabricate missing lots or edit sample records to force import. Prospective policy/attribution amendments, broader recognized revenue/remitted tax and deferred-cost/closing/statutory work remain separate. No merge, deployment, operational migration or commercial activation is part of this continuation.


## Completed boundary: zero employee controls on joint cutover
Reuse the existing customer schedule, historical profile, atomic joint link, source adapter and native review UI. Add one explicit nested zero-balance evidence alternative with per-lot zero checks, existing mapping validation, independent approval and privacy filtering. Preserve all existing nonzero/standalone paths and avoid fake GL rows or replayed cash. No migration, dependency upgrade, new sidebar module, merge, deployment or operational activation.

Next historical expansion remains a separately reviewed exception basis for prior adjustments or settled/advance-only customer histories, followed by recognized revenue/remitted VAT and deferred-cost cases as approved. Do not relax existing eligibility or edit demo records to force them into the supported basis. Keep current PRs Draft/unmerged and operational gates off.


## Historical customer cutover with prior financial adjustments — 8–9 December 2026

Completed local increment:explicit original correction evidence and permission-scoped lookup; locked/timed complete history planning; immutable correction/source ownership; closing net controls and preserved original installment attribution; joint original-return/credit continuity; native card/dialog evidence and original-kind badges; additive guarded schema and rollback refusal. No new module/sidebar or shared style changes. Use existing preparer/independent owner/journal approval pipeline.

Release prerequisites remain approval of actual original history, verified operational paired restore/private assets/keys, target database/trigger rehearsal, compatible code on every writer, reviewed exact closing TB and independent finance-owner acceptance. Keep the new gate false until separately authorized. PRs stay Draft/unmerged; this increment is not deployed. Next distinct candidates are reviewed original pricing/version evidence and the unsupported historical bases listed in gap-analysis; do not broaden by silently netting or replaying old cash/commissions.


## Historical pricing and commission-rate amendment cutover — 9 December 2026

Completed local increment:scoped original audit-ID suggestions; exact before/after native pricing/rate proof; chronological/complete chain/current-contract and original policy checks; immutable indexed original audit ownership; default-off stream guard; native evidence rendering; isolated financial/privacy/rollback/concurrency/browser/restore checks. No changes to native financial calculation/workflow services or Website.

Keep PRs Draft/unmerged and operational gates off. Deploy schema first under closing-writer pause only after explicit operational authorization and verified paired DB/private-file/key restore. Compatible workers/HTTP code must precede staging amendment-bearing packages. Review actual original price/audit/policy schedules and final TB independently. Do not expand post-invoice pricing by silently rewriting invoices, earned commissions, tax or old bank movements; that needs its own fiscal source/version design.


## Linked post-invoice reductions and prospective commission policies — 9 December 2026

This increment is complete only after the targeted financial suite, real concurrency workers, native browser lifecycle, RTL/mobile checks, default-off read/write checks and isolated dump/restore verification pass. Keep code in the existing Draft accounting branch; no merge/deployment or commercial activation. Review boundaries: (1) additive schema/feature gates and immutable request services; (2) native accounting/commission integration and server permissions; (3) existing-style embedded cards; (4) synthetic fixtures, concurrency/failure tests and evidence documentation.

Subsequent work needs independent authorization and scope: increased-price debit documents and any legal fiscal submission, original policy basis/beneficiary/GL mapping changes, and operational activation. Do not infer activation from local tests.


## Supplementary debit consideration — 9 December 2026

Completed increment boundaries: (1) additive supplementary source schema and immutable evidence; (2) reused source/journal/control and pending-void lifecycle; (3) posted capacity/credit and separately reviewed native future-policy integration; (4) existing-style bilingual card/dialog, privacy and batched read projections; (5) isolated monetary, concurrency, failure/gate, browser and exact dump/restore checks. Keep existing PRs Draft/unmerged and operational flags off.

Continue the accounting master brief through distinct reviewed bases rather than weakening current eligibility: settled/advance-only historical customer ownership; recognized performance/VAT history; supplier/asset schedules and full closing/statutory integrations. No automatic operational enablement follows from local test success.


## Next bounded finance checkpoints — 9 December 2026

Purchasing/supplier source and initial budget code is implemented behind separate default-off gates; final test evidence is in accounting-progress.md. Continue the remaining master brief in isolated, reviewable checkpoints, preserving Clients/Deals design and native authority:

1. Procurement completion: due schedules, profile amendments, private evidence retention, source rounding/partial-price boundaries and legacy expense adoption. Add approval thresholds/delegation without weakening independent owner fallback.
2. Planning: explicit remaining estimate/forecast versions and scenario/cash views; no forecast creates GL. Complete budget pagination and current/superseded-version presentation.
3. Payroll: employee-private contracts/variables/effective reviewed rules, independent run approval and actual payment/reversal allocations; reserve native commission entitlement rather than accrue/pay it twice.
4. Assets/prepayments/accrual/inventory and treasury: immutable source schedules, original-cost bounds, actual bank imports/matching/transfers and funding classification.
5. Performance recognition, reports/closing/exports and legal documents: approved policy mappings, reconciliation-aware close, auditable drilldowns, actual rendered PDF/XLSX validation and separately gated official adapters.
6. Rehearsal: exact-code CI, backward-compatibility and real approved backups/cutover rehearsal before any authorized deployment/activation. Both existing PRs stay Draft; no merge/deploy from this task.

Each checkpoint requires focused money/permissions/replay/concurrency tests, native EN/AR responsive checks, old-source hashes and relevant regression. Never run destructive suites concurrently against the same test schema. Full regression only after meaningful changes, not for documentation edits.


Initial explicit additional-cost estimates and budget server pagination/search are now implemented. Remaining planning work is full scenario and financing/cash-calendar forecasts plus current/superseded presentation. No planning value automatically posts.


## Payroll checkpoint and follow-ups — 9 December 2026

Current implemented scope: original employee mapping, explicit independently approved full-month EGP contracts and salary variables, salary accrual/payment, existing posted commission cash statement links, action/month/cash reference fences, salary confidentiality and native EN/AR views. Preserve existing Commissions request/review/GL workflow; payroll never substitutes an automatic second payout. HR/finance staff require deliberately granted salary and accounting access, not a role-only bypass; beneficiary approval requires an independent designated owner.

Next payroll boundaries: append-only rejected/approved source correction and returned salary payment sources; reviewed effective statutory policy versions and approved proration/leave/termination inputs; employer contributions; private legal payslip PDF/email and actual bank batch/reconciliation; explicit combined-transfer allocation only if separately approved. Continue assets/treasury/reporting/closing gaps independently. No unapproved legal percentages or finance-office decisions are invented. Keep Draft PRs unmerged; do not deploy or activate from this checkpoint.


## Payroll corrections and returned salary payments — 10 December 2026

Completed local PR-sized increment: additive append-only schema/compatibility triggers; adjustment and bank-reference services; permission/route integration; native bilingual Payroll controls; isolated monetary/concurrency/access tests and browser/restore proof. Acceptance: only deltas posted, bounded actual returns, no stale revision forks, no reused native bank references, independent approval, permanent month identity and unchanged original records. All passed locally; flags remain off. Before any separately authorized deployment, verify target backup restoration, trigger privileges, schema identity, compatible complete application release and independent staff grants. Do not merge/deploy as part of this checkpoint.


## Finance completion: dated statements and closing readiness — 10 December 2026

Continues from5c726aa on codex/accounting-foundation. Implemented dated management income statement, cumulative balance sheet with separate unclosed profit, comparative range, opening/movement/closing account balances, deterministic paginated general-ledger drill-down, authenticated formula-safe CSV and separate reports_view/reports_export permissions. Uses actual posted accounting dates and exact decimal arithmetic, including contra assets/income. Full entity/exhibition/record/payroll access is enforced: hidden salary books cannot silently produce incomplete entity statements. Complete closing readiness also requires visibility of pending journals. Entity mutex gives coherent reads alongside existing writers/revocation.

Native bilingual Statements & close tab reuses Clients/Deals cards, controls and tables. Existing Accounts/Periods/Trial balance and original business pages remain intact. Download helper adds a same-origin authenticated blob download without changing existing JSON API behavior. CSV text beginning with spreadsheet formula characters is neutralized; amounts remain exact decimal strings. Ledger drill-down keeps the loaded report range even if form inputs are subsequently edited.

Closing readiness is read-only: pending operating sources, unposted journals, missing posting evidence, unbalanced/empty posted journals, period-date mismatches and outstanding sales/historical commission effects are observable. It does not change a period, claim complete bank/customer/supplier/tax reconciliation, approve disclosures or perform year-end profit transfer. Existing posting-lock semantics are unchanged and explicitly distinct from a certified close. No automatic income recognition, bank statement matching, asset charge or tax rate is inferred.

No migration, operational data change, Website edit, dependency upgrade, provider call, push, merge or deployment. Existing activation settings stay unchanged. Reports follow base accounting activation; the current hosted application was not changed. This read-only extension can be removed as a code rollback without deleting financial data. No hosted recovery test or statutory certification is claimed.

The whole finance brief is STILL IN PROGRESS. Remaining internal implementation: independently reviewed reconciliation-aware close/reopen/year-end and immutable close evidence; complete aging, cash flow, equity rollforward and financial disclosure/mapping exports; event performance/deferred cost recognition; bank imports/matching/transfers/cash forecasts; fixed assets/depreciation/disposal, accrual/prepayment/inventory schedules; supplier/bank/term revisions and historical expense adoption; approval thresholds/delegates and private financial attachments; remaining historical salary recoverables/mixed openings and customer exceptions; permanent supplementary fiscal-document numbering; effective configurable payroll/proration/employer calculations and legal document rendering. Actual fiscal authority/signing, applicable statutory parameters, approved issuer/finance policies, real mail/bank integrations and operational cutover/backup validation require their authentic inputs and remain inactive. Do not represent the reporting increment as completion of these modules or as an operational release.


## Bank statement reconciliation checkpoint — 10 December 2026

Continues fromf441e04 on codex/accounting-foundation. Adds the existing-workspace Bank reconciliation tab with Clients/Deals controls/cards/tables and EN/AR dialogs. Existing Clients/Deals/Finance/Payments/Commissions pages, shared styles and dependency graphs remain. ACCOUNTING_BANK_RECONCILIATION_ENABLED defaults false; no hosted access, deployment, operational migration/record edit, push or merge. Website remains untouched. This is one finance-completion increment, not a claim the entire finance master brief is done.

Working EGP scope: exact UTF-8 CSV (date,reference,debit,credit), at most500 transactions/256KiB, unique per-statement bank references, separate nonnegative debit/inflow and credit/outflow, and independently reconciled opening + signed movements = closing. Zero-activity statements have no fabricated zero row. Signed statement opening/closing supports overdraft evidence; it does not infer borrowing classification. The owner explicitly verifies the selected existing noncontrol asset/debit settlement account is the actual EGP bank. Foreign-currency/control accounts are excluded; no account is automatically classified as a real bank based on demo names or codes. Raw source text is encrypted under the existing app key; SHA-256, original rows, account mapping, original preparer and evidence reference are immutable.

One bank line matches one actual posted GL line in the same entity/account/date window, exact direction/amount, with original outbox evidence. Matching never creates journals, cash, expenses, receipts, fees, commissions or a balancing entry. Missing movement uses its existing authoritative posting workflow. Active uniqueness prevents repeated matching inside a statement. Draft matches can be released with a retained actor/time/reason by the original preparer or finance owner, then rematched; no match deletion. Independent designated owner reviews complete statements, excludes the preparer, rechecks maker access and all bank/GL balances and original bytes/rows, and rejects unmatched work. Rejection retains originals and releases draft claims. Command/match/review retries are idempotent with exact retained requests.

All writes serialize on the existing entity mutex; consequential bank/root/claim/GL reads use current locking reads so pre-existing repeatable-read snapshots cannot admit competing approvals or duplicate matches. Independent processes verified one overlapping approved statement and harmless match/review replay. Cross-statement duplicate GL matching is possible only for unapproved competing drafts; approved current periods cannot overlap. A reviewed same-account/date/reference chain replaces a rejected source or stale approved snapshot with at most one approved child, retaining older statements and matches. No healthy approved snapshot can be silently rewritten.

Approval freezes the full posted bank history/account fingerprint through the statement end, including pre-window opening history. Later backdated activity causes stale state even if it occurs before the statement start. Current approved leaf and pending/stale observed proofs appear in closing readiness. Missing schema/permissions returns unavailable/unknown bank scope; no bank-account completeness is inferred. Readiness still does not close periods or certify all accounts/external statement authenticity. Disabling writes preserves authorized bank history. Server-side bank_view/prepare/match/approve, full entity/organization/record scope, financial reporting and protected payroll/employee/commission visibility are required, including empty-book cases. Client hiding is convenience only.

Additive migration2026_12_10_000021_bank_reconciliation: three retained-source/match tables, original-source foreign keys, generated active uniqueness/approved-parent uniqueness, independent-review and immutable update/delete/insert guards, trigger privilege preflight. No old row rewrite/backfill. Future separately authorized release: verify target engine/generated-column/trigger privileges and actual restorable paired backup; quiesce affected writers; schema first with flag off; deploy complete compatible readers/writers and workers; check role/privacy grants and isolated owner review before activation. Earlier application does not manage these proofs. Empty downgrade is supported; any retained bank source blocks destructive downgrade. Keep populated evidence and compatible readers; use a forward fix rather than deleting source data or overwriting books. The new feature was migrated only into disposable test databases.

Boundaries not claimed: live provider/bank connection; bank authenticity independent of owner evidence; bank-account register/full coverage; automatic fee/interest/FX/chargeback journals; grouped/split settlements, uncleared timing schedules, multi-currency cash matching or automatic transfers; long-history pagination/large-bank support above stated limits; replacing healthy approved source evidence or legal statement certification. Overview deliberately lists latest100; no unsupported import is mass adopted. Original matching sources and all actual financial workflows remain authoritative. Other finance completion gaps remain as the preceding reports checkpoint documents.


## Revenue recognition, accruals and prepayments — 10 December 2026

Delivered source preparation, independent approval, journal lifecycle, original-source reversal/clearing/closure, unposted correction, scoped options and bilingual Recognition & schedules tab using existing Clients/Deals native cards, table, buttons and dialogs. No shared design/dependency changes. Feature remains default off. Remaining reviewed scope: historical opening-only revenue recognition; alternative performance/schedule methods; partial/multiple actual-invoice accrual settlements; already credited invoice deferral reconciliation; posted schedule policy amendments; automatic scheduled jobs and legally certified close. Do not infer completion of the whole finance system from this increment.


## Historical deferred revenue and staged settlements — 10 December 2026

Delivered through the existing Recognition & schedules tab and native Clients/Deals form/table/dialog components: historical opening reference, estimate portion input, retained remaining-after display, sequential multi-invoice clearing and partial cancellation. Full original sources, reviewer notes, journals, claims and void trails are retained. No shared UI/framework/dependency changes. Remaining separate designs: already-performed pre-cutover revenue or previously remitted VAT closing imports, retrospective restatement, one invoice split among multiple accrual roots, grouped/netted cash settlement, foreign-currency recognition and alternative schedule methods. These must not be inferred from this delivered staged workflow.


## Shared actual-invoice accrual allocation — 10 December 2026

Extended the existing bilingual Clients/Deals-style Recognition & schedules dialog: shared allocation basis, original invoice, estimate amount, actual invoice-cost portion, and remaining original invoice expense in source details. Existing exclusive-invoice and estimate cancellation modes retain their contracts. No new sidebar module, shared design changes or dependency upgrade. Required future deployment uses migration23 behind default-off recognition; no merge/deployment authorized.
