# Accounting continuation and Chrome downloads — 11 December 2026

Subsequent work and its current verification/activation boundaries are documented in [Historical closing facts, acquisition amendments and fiscal workflow](accounting-historical-acquisition-fiscal-review.md). In particular, the ETA transport-only code gaps listed below are historical findings, superseded by that report; actual authority acceptance remains unverified.

Continues from `8146403` on `codex/accounting-foundation`. This is local implementation and isolated verification, not a deployment or certification that every requirement of the original finance brief is finished. This report supersedes the earlier completion review's unresolved Chrome/PDF, payroll-controls, statement-presentation and physical-acquisition-return entries.

## Delivered behavior

### Authenticated Chrome downloads

The browser-specific failure was reproduced with identical valid PDF bytes: native Chrome fetch returned an empty204 for the `.pdf` URL/Content-Disposition combination while a normal authenticated request received200. The narrow fix adds an extension-free `statement-exports/{format}` route and an explicit same-origin `X-SPACE-Download: fetch` request header. Middleware removes only Content-Disposition from successful PDF fetch responses. Original navigation attachment headers, old statement URLs, authentication, permissions, throttling, no-store/nosniff and the PDF bytes remain. CSV keeps its original route; XLSX uses its existing type/bytes. There is no public download endpoint or browser-security exception.

Native Chrome saved the actual50,284-byte statement PDF and5,456-byte XLSX, and separately downloaded an issued immutable acquisition-return PDF. English/Arabic presentation PDFs were rendered and all10 pages inspected. The independently opened five-sheet XLSX retained numeric receivable10,260, exact debit/credit equality and classification totals10,260/0/1,260/9,000; its current/noncurrent sheet was visually inspected. Native Excel is not claimed.

### Payroll destination, controls and calculations

The original Payroll tab now supports independently reviewed beneficiary revisions, optional BIC, IBAN checksum validation and explicit suspension. A latest suspended destination excludes instructions rather than falling back to an older bank. Checksum validation is not proof of bank ownership or bank-file acceptance.

Monthly control review shows actual posted revisions, prior-month net comparison,20% variance, settlements, returns, pending reservations, missing/suspended beneficiaries and separate previously paid commissions/employer cost. Exports are formula-safe review CSVs, not a bank-specific payment file or executed transfer. Pending salary reservations, future revisions and unavailable destinations fail closed. Controls report current state, not a historical as-of payroll balance. The bounded report rejects over2,000 candidate runs; it does not silently truncate a payroll batch.

Explicit owner-reviewed, per-employee prospective calculation policies support an annual allowance, contiguous marginal annual tax bands, employee/employer contribution rates and min/max bases, explicit taxable exclusions/insurable salary, and separate liability/expense accounts. The calculation model is `annualized_monthly`, with exact decimal arithmetic and documented cent rounding. No country rate or legal exemption is preloaded. Once a policy is effective, a matching new salary run cannot omit it. Legacy manual payroll plans retain their structure and behavior.

An optional policy may include selected authoritative, already settled same-event/month commission cash in the tax reference; it never posts the commission expense or cash again. The original native commission eligibility, GL posting, uniqueness and claim checks remain authoritative. This is not automatic cross-event or full-year commission tax consolidation. Deductions cannot exceed available salary; no automatic employee receivable is invented.

Corrections use the original immutable policy and selected commission reference, not newer rates. Employee tax/contributions reduce salary net; employer contribution remains a separate expense/liability. External remittance prevents unsupported liability reduction; no tax refund or bank reversal is invented. Retained original tax/contribution facts appear in newly issued private payroll PDFs. Previously issued PDFs are not regenerated.

Synthetic native policy proof: salary1,000/manual deduction25, explicit annual allowance2,400, bands6,000@10%/unbounded20%, employee100/employer150 produce tax90 and salary net785. The reviewed instruction exports785, not gross plus employer cost. An actual synthetic salary leg785 is posted through the existing workflow. These are test values, not applicable national law.

Additional native correction passed: corrected gross1,200 gives tax130/net945, retains the actual785 salary payment and leaves160 payable under the original policy. The browser exposed an existing empty-zero-earning description validation defect; the form now permits the ignored zero row and waits for the current revision before enabling corrected inputs. Nonzero variables still require labels. The shared layout is unchanged. Original English/Arabic salary PDFs downloaded through Chrome and all four rendered pages were visually inspected; their original785 snapshot is not rewritten as corrected945.

### Versioned statement presentation

Complete entity-wide current/noncurrent asset/liability mappings and bilingual disclosure notes use an original nonposting lifecycle source, with independent finance-owner approval and prospective explicit supersession. All posting asset/liability accounts must be mapped. Later unmapped posted accounts mark the report incomplete; totals are never silently represented as fully classified. Original GL ownership, balances, income and tax calculations are unchanged. Historical reports select the effective version; archived approved versions remain readable with writes off. PDF/XLSX include the presentation only when configured. This is management presentation, not statutory certification.

### Physical acquisition returns and linked supplier credits

The existing Assets & treasury and Purchasing tabs support a reviewed physical asset/stock return bound to its actual original supplier invoice and exact supplier credit reference. Asset return closes the original asset only after depreciation through the actual return date. Partial stock return consumes remaining original quantity/cost using cumulative exact allocation. Original recoverable/nonrecoverable tax treatment, cost account/center, actual credit amount and explicit gain/loss ownership are retained.

Both sources and both journals must be independently reviewed before one atomic joint-post command. Neither side can post alone. Request-scoped pair context is not a static/global bypass; original domain, journal, policy, period, entity/event/record and feature checks still run. Failure of the second post rolls back the first and its outbox. Replays do not duplicate postings. Pending earlier pairs block conflicting invoice credits. Open over-quantity and closed-root attempts are rejected. No cash, supplier refund, replacement acquisition or automatic pro-rata credit is invented.

Native Chrome verified maker/reviewer preparation, both journal approvals, joint post and issued PDF download. Cash balances and hashes of original CRM, commission ledger and employee records remained unchanged.

### ETA transport, deliberately inactive

`AccountingEtaTransport` implements the distinct official taxpayer/POS authentication contracts, encrypted bounded token cache, fixed approved hosts, certificate verification, redirects disabled, bounded payload/response sizes, single-attempt submit, acknowledgement/status distinction, sanitized errors and explicit unknown-outcome reconciliation. A202 acknowledgement is never reported as tax-valid. Timeout/5xx/duplicate ambiguity does not automatically repost. Both channels default off and require private verified configuration. No actual ETA call occurred.

This is transport code only. Original-source-to-ETA schema mapping, canonicalization/signing-provider integration, immutable submission intents, queue/status lifecycle and employee submission UI remain code gaps. Do not enable transport flags as a substitute for those controls. Actual issuer applicability, approved document/product/tax codes, signing identity and POS registration are authentic external prerequisites; sample signatures in unit tests are not a fiscal proof.

Official contracts reviewed: [taxpayer authentication](https://sdk.invoicing.eta.gov.eg/api/01-login-as-taxpayer-system/), [invoice submission](https://sdk.invoicing.eta.gov.eg/einvoicingapi/01-submit-documents/), [invoice details](https://sdk.invoicing.eta.gov.eg/einvoicingapi/11-get-document-details/), [POS authentication](https://sdk.invoicing.eta.gov.eg/ereceiptapi/01-authenticate-pos/), [receipt submission](https://sdk.invoicing.eta.gov.eg/ereceiptapi/02-submit-receipt/), [receipt details](https://sdk.invoicing.eta.gov.eg/ereceiptapi/03-get-receipt-details/).

## File and API impact

- `backend/app/Http/Middleware/FetchAccountingPdf.php`, `backend/routes/web.php`, `src/crm/api.ts`, `src/components/accounting/FinancialReportsPanel.tsx`: targeted fetch download behavior and extension-free exports. Original API compatibility retained.
- `backend/app/Services/AccountingPayrollControls.php`, `AccountingPayrollStatutory.php`, `AccountingPayroll.php`, `AccountingPayrollAdjustments.php`: original payroll source review, calculation, corrections and read-only control report. `GET /api/accounting/{entity}/payroll-controls` and `/payroll-instructions` require `month` and `execution_on`; instructions additionally require payroll pay/report export. Existing payroll prepare/review endpoints handle `bank_beneficiary` and `statutory_policy`.
- `src/components/accounting/PayrollControlsPanel.tsx`, `PayrollTaxBandsEditor.tsx`, `PayrollStatutorySummary.tsx`, `PayrollPanel.tsx`: shared native controls/cards/dialogs/tables inside Payroll, no replacement Clients/Deals page or new theme.
- `backend/app/Services/AccountingPresentation.php`, `AccountingReports.php`, `AccountingStatementExports.php`, `AccountingLifecycle.php`, `AccountingOperations.php`, `src/components/accounting/StatementPresentationPanel.tsx`: original lifecycle `statement_policy`, `GET .../presentation-versions`, original Statements tab and optional exports.
- `backend/app/Services/AccountingAcquisitionReturns.php`, `AccountingPurchases.php`, `AccountingInventoryCounts.php`, `AccountingLifecycle.php`, `AccountingOperations.php`, `backend/app/Providers/AppServiceProvider.php`: original lifecycle `acquisition_return`, optional supplier-credit association, `GET .../acquisition-return-options`, `POST .../acquisition-returns/{operation}/post`, scoped atomic pair and original cost/quantity loops. Review replan now retains the immutable common reference needed to verify exact linked credit ownership.
- `src/components/accounting/LifecyclePanel.tsx`, `PurchasesPanel.tsx`: native source pickers, exact pair review/post actions; inappropriate standalone post actions suppressed and refused server-side.
- `backend/app/Services/AccountingDocumentContent.php`: human-readable retained payroll/return facts, no recalculation or existing archive rewrite.
- `backend/config/accounting_eta.php`, `backend/app/Services/AccountingEtaTransport.php`, `backend/.env.example`: disabled private fiscal transport. No controller or automatic job invokes submission.
- New focused feature tests: `AccountingPayrollControlsTest.php`, `AccountingPayrollStatutoryTest.php`, `AccountingPresentationTest.php`, `AccountingAcquisitionReturnsTest.php`, `AccountingEtaTransportTest.php`; existing `AccountingStatementExportsTest.php` extended for authenticated fetch semantics.

## Actual local checks

All database suites run serially on owned loopback MySQL8.4.13:33198 with guarded synthetic schemas, not operational databases. Browser cohorts are separately isolated; normal application sessions/CSRF and independent maker/reviewer identities are used. No protection is disabled. The initial PDF test run failed because test-only trigger privileges reset after lab restart; those exact lab privileges were restored before the passing run. Return tests exposed missing reference replan/context/cumulative cost handling; the code defects were corrected before the final passing focused run. A stronger closed-root409 expectation replaced an incorrect422 expectation.

| Check | Actual result |
| --- | --- |
| Authenticated PDF/export regression |9 passed /76 assertions|
| Payroll controls + original payroll/adjustment/proration |27 passed /128 assertions|
| Presentation + reports/exports |16 passed /95 assertions|
| ETA synthetic transport contract |5 passed /28 assertions; no provider call|
| Final acquisition returns + beneficiary suspension |7 passed /55 assertions|
| Configurable payroll + original payroll/controls |30 passed /153 assertions, before optional commission-tax extension|
| Final payroll statutory/authoritative commission-tax reference |4 passed /32 assertions|
| Frontend contract/design checks |53 passed; TypeScript and Vite production build passed|
| Native Chrome |Statement PDF/XLSX, payroll beneficiary/control CSV, presentation version/exports, joint asset return and issued PDF, configurable payroll/net-only instructions/salary leg passed|
| Full current ERP regression |649 passed /7,141 assertions,715.49 seconds; no warning/risky failures|

The full current backend suite used an immutable isolated snapshot; all25 changed backend files were verified byte-identical to that snapshot. The later frontend-only zero-variable correction was separately retested through all53 frontend checks, TypeScript/build and native Chrome. The full suite result from the earlier checkpoint is not reused as a pass for this changed financial code. GitHub Actions has not run these local unpushed changes. Website code/dependencies were not edited in this continuation.

Current locked Composer audits for ERP and Website both returned zero advisories. The npm registry bulk advisory API checked365 locked package versions with zero applicable advisories; this is not an `npm audit` CLI claim. No dependency changed. Changed PHP syntax checks passed25 files. GitHub read-only verification confirmed ERP PR6 and Website PR4 are open, Draft and unmerged; their remote heads do not include this local accounting work.

The separate synthetic payroll browser database restored into a fresh schema with174 tables,270 rows and198 exact trigger definitions; original source hashes remained unchanged. All three issued private PDFs across the completion/payroll cohorts restored into a fresh directory with exact database SHA-256 matches and unchanged source files. No hosted/offsite recovery certification is claimed.

Final paired SQL restore after the regression suite: ERP174 tables/566 rows/198 trigger definitions and Website37 tables/57 rows/0 triggers restored into new separately named schemas. Exact per-table row hashes and trigger bodies matched; both source databases remained unchanged. The retained synthetic browser cohorts/dumps/private files were not deleted.

## Preservation and release precautions

No new migration is added in this continuation: source plans use the existing retained operations/journal/claims authorities. No hosted feature flag, database, app key, business row, dependency, private file or deployment was changed. Clients/Deals and shared design files remain byte-identical under frontend checks. All private credentials, synthetic SQL backups, browser profiles and local publication plans stay outside Git.

Code rollback requires care even without new DDL. Older stock readers/writers do not include acquisition-return movements and older payroll writers do not understand the new source kinds/calculation policies. After retaining these sources, quiesce affected writers and preserve compatible readers/history; use a forward fix or a verified whole recovery. Do not revert to older enabled writers, delete approved sources, reuse numbers or reset financial records. Existing migrations24–30 retain their documented schema-first/backup/trigger preflight requirements for any future separately authorized release.

## Remaining real gaps

- Complete ETA/eReceipt source mapping, signing and retained submission/status workflow, followed by authentic provider validation; the current adapter is not the finished fiscal system.
- Company-approved payroll applicability/parameters and any required full-year/YTD credits/reconciliation or cross-event commission consolidation outside the explicit monthly model. A reviewed country model change must be implemented and tested if actual rules do not fit this model.
- Explicit historical already-earned/remitted-tax customer/revenue cutovers, price-only acquisition cost amendments and specialist already-credited/historical acquisitions not supported by the current reviewed physical-return path. Unsupported cases remain rejected rather than imported with invented ownership.
- Real mail/WhatsApp provider setup and delivery; actual financial-evidence scanner/worker activation; bank-specific accepted execution contracts; hosted recovery and production-policy validation. These remain off/unverified, not simulated as real integrations.

Draft PRs must remain unmerged. No merge, deployment, commercial launch or operational migration is authorized by these local checks.
