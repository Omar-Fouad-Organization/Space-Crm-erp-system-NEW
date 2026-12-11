# Historical closing facts, acquisition amendments and fiscal workflow

The later [historical supplier and fixed-asset cutover review](accounting-historical-supplier-asset-cutovers.md) supersedes the supplier/fixed-asset opening exclusion below, within its explicitly tested EGP scope. Other release prerequisites and the ETA activation boundary remain.

11 December 2026. Continuation of `78a42c5` on `codex/accounting-foundation`.
Local implementation and isolated verification only. No deployment, operational migration, merge or actual ETA submission is authorized or claimed by this report.

This report supersedes the ETA *code-gap* and the specifically delivered historical/acquisition entries in [the previous continuation](accounting-continuation-verification.md). It does not certify every requirement of the original accounting brief or the tax authority's acceptance of an issuer or document.

## Historical customer closing facts

The existing Cutover review and Opening posting forms accept two explicit additional bases: `reviewed_earned_remitted_no_commission` and `reviewed_earned_remitted_reconciled_commission`. Their `closing_performance` schedule records original earned net, the retained-equity account, performance date/evidence and itemized actual prior tax remittances. Prior earned net cannot exceed original remaining consideration; tax remittances cannot exceed remaining original invoice VAT. Dates must precede cutover and follow the original invoice. References cannot be duplicated across schedules.

The closing trial balance must reconcile exactly to those facts. Prior earnings belong to reviewed noncontrol retained equity, never current income; remitted tax reduces the closing VAT liability without posting an old bank payment. Original receipts, adjustments, commission history and source hashes remain authoritative. Subsequent recognition starts from the immutable earned baseline and recognizes only the remaining obligation. Credit controls include that baseline even before the first current recognition claim.

An actually settled customer may have zero closing receivable, deferred revenue or tax. Its original schedule can be attached to a real noncontrol bank/equity closing row using nested `deal_id`, `client_id` and `receivable_account_id`; no fabricated zero-value journal row is required. An actual original overpayment may remain an unallocated advance on the explicit new basis. It cannot be allocated above invoice gross. Original historical bases retain their existing validation and snapshots.

The review dialog shows the retained earned amount, equity mapping, dated performance evidence and individual tax remittances. Multiple zero-balance forms have distinct field IDs, and original approval lookup uses the nested actual deal. Native Chrome verified those details and cancelled the extra draft without saving another business record.

`ACCOUNTING_HISTORICAL_PERFORMANCE_ENABLED=false` remains the default. Disabling it after adopting these facts blocks affected continuity writes; it is not permission to reinterpret the retained baseline with older code.

Still excluded: supplier/fixed-asset opening imports and a special prior-period-error reversal of already earned historical revenue. Those require separately reviewed opening schedules/accounting policy; the system rejects unsupported writes rather than fabricating current income, tax refunds or cash.

## Acquisition amendments

The original Assets & treasury and Purchasing workflows now support:

- Explicit reconciliation of every original posted supplier credit when registering the positive remaining original acquisition cost. Original credits and their hashes remain linked; none is silently recreated.
- `acquisition_price`: an actual linked supplier price credit, independently reviewed on both source/journal sides and atomically posted with the existing joint-post command. Physical quantity and earlier movements remain unchanged. For stock, any consumed portion must identify actual posted original expense lines and cannot exceed their unreduced amounts. The remainder reduces remaining inventory. For assets, only remaining carrying cost above residual is adjustable; depreciation must be current through the amendment date.
- `acquisition_increase`: a distinct actual posted supplementary invoice for the same supplier/event. Its unused original noncontrol cost debit is claimed once and reclassified to the original acquisition. It does not create another payable, payment or quantity.

Immutable valuation anchors change only future remaining-stock allocations or remaining-life depreciation. Earlier issues, depreciation and issued documents are not rewritten. Exact cumulative allocation handles fractional quantities and rounding. Closed or exhausted acquisitions, unavailable remaining basis, ambiguous credits and already-owned supplementary costs fail closed. Existing no-amendment plans retain their original structure.

Credits exceeding an asset's available remaining basis are not an automatic depreciation recapture; that unsupported accounting treatment remains blocked.

## ETA/eReceipt workflow implemented without external secrets

`AccountingFiscalWorkflow`, `AccountingEtaMapping`, `AccountingEtaCanonical` and `AccountingEtaSignature` extend the existing transport and private document source authorization. Seven append-only tables retain encrypted profiles, intents and signatures, independent reviews/blocks and delivery events. IDs are internal integer references to original sources; the provider UUID is a separate field. Fiscal activity never posts GL, cash, VAT, receivables or commissions.

The employee workflow uses the existing Financial documents card and shared form/dialog/table components, including Arabic. Action permissions are `accounting.fiscal_view`, `fiscal_prepare`, `fiscal_approve`, `fiscal_sign` and `fiscal_submit`; existing entity, event, deal/client, financial-field and original-document restrictions remain server-side. A profile requires current independent finance-owner approval. A fiscal source requires independent review. Actor status/version and current authority are checked again for writes and before sending.

Profiles explicitly identify reviewed issuer/branch/address/activity, original approved tax-code version, item/unit/tax mapping and signer certificate pin. POS profiles also require the actual registered serial and reviewed chain-head evidence. No real legal, service-item or tax code is invented or activated by fixtures.

Current supported mapping is EGP original posted contract consideration, invoice 1.0 and receipt 1.2, with exact decimal JSON. Credit/debit documents reference the actual validated original invoice in the same channel. A sales receipt requires original fully allocated posted payment; it cannot turn an unpaid invoice into a cash sale. Receipt UUIDs and POS chains are retained and outstanding chain links must be reconciled before reserving another. Historical internal invoice references cannot be reissued as current tax documents.

Canonicalization preserves numeric lexical precision, handles the ETA array convention and rejects ambiguous/case-colliding keys. The downloadable private signing request supplies exact canonical UTF-8 and hashes. An external signer returns detached CADES-BES. The application verifies actual CMS content, ESS certificate binding, certificate validity/approved CA trust and reviewed SHA-256 pin using OpenSSL; no `NOVERIFY`, private signing key in frontend or disabled TLS verification is used. Synthetic local CA signatures prove the cryptographic path, not legal eSeal ownership or ETA acceptance.

The append-only lifecycle distinguishes preparation/rejection/correction, verified signature, queued, sending, acknowledgment, unknown, throttled, authentication rejection and authenticated validation. A 202 acknowledgment is **not** tax-valid. Status reconciliation binds document UUID, original internal ID, issuer and gross amount before recording validation. Retired original reviewers do not prevent an authorized current employee from reconciling an already attempted delivery.

The sending fence commits before the single HTTP submission. Delivery refuses an outer caller transaction that could defer that commit. Entity serialization and current locking fiscal reads avoid stale repeatable-read decisions; duplicate jobs stop without another submission. Unknown/interrupted or ambiguous outcomes are never automatically reposted. Explicit throttle retries respect the retained boundary and a three-attempt ceiling. Only rejected/invalid/withdrawn revisions can be explicitly corrected; the original remains immutable. Withdrawal is limited to pre-attempt intents. A blocked profile needs a new independently reviewed prospective version.

Current finance-owner checks also use locking reads: an earlier transaction snapshot cannot retain a replaced owner's approval. Retained corrections, validated original references and POS chain heads cannot cross ETA environments. Use isolated synthetic sources for preproduction, rather than trying to reissue the same operational source in another environment.

### Private API and queue contract

All routes are under authenticated `/api/accounting/{entity}/fiscal`, retaining session, CSRF and throttling controls:

- `GET /`; `POST /profiles`; `POST /profiles/{id}/review` and `/block`.
- `POST /intents`; `POST /intents/{id}/review`, `/signature`, `/queue`, `/status`, `/withdraw`.
- `GET /intents/{id}/signing-request`: private no-store attachment.

Commands use UUID idempotency keys where a new profile/intent is created; a retained command cannot be reused with changed input. Profile/intent revisions are explicit, not updates. The overview exposes latest 100 profiles/intents and candidate source choices are bounded per source kind; it is not an exhaustive fiscal archive/export.

`ACCOUNTING_ETA_WORKFLOW_ENABLED=false`, transport channel flags off and empty `ACCOUNTING_ETA_SIGNING_CA` remain defaults. No worker or provider identity was configured operationally. Future activation requires a durable queue connection and supervised `accounting-fiscal` worker with timeout 60 seconds, retry_after strictly greater than 60, bounded three attempts/backoff 30/120/600, failed-job monitoring and restart verification. The job contains IDs, not credentials or private payloads. Queue success is not provider delivery proof.

### External prerequisites that remain

Owner/tax-adviser approval of issuer applicability, original issuance/tax dates, actual codes and supported active schema versions; verified real eSeal/signing mechanism and approved trust chain/pin; separate taxpayer/POS credentials in private server configuration; registered POS and verified chain head where receipts apply; authenticated ETA preproduction acceptance/rejection/status tests; reviewed worker/secrets/recovery/monitoring setup. No production fiscal activation is implied. There were no real ETA calls or credentials in these tests.

Reference contracts: [invoice 1.0](https://sdk.invoicing.eta.gov.eg/documents/invoice-v1-0/), [receipt 1.2](https://sdk.invoicing.eta.gov.eg/documents/receipt-v1-2/), [serialization](https://sdk.invoicing.eta.gov.eg/document-serialization-approach/), [signature creation](https://sdk.invoicing.eta.gov.eg/signature-creation/), [invoice details](https://sdk.invoicing.eta.gov.eg/einvoicingapi/11-get-document-details/), [receipt details](https://sdk.invoicing.eta.gov.eg/ereceiptapi/03-get-receipt-details/). These links are implementation references, not certification of the synthetic issuer/codes.

## Schema-first release and rollback precautions

Nothing in this section was run against hosted or operational databases.

1. Inventory the actual deployed code, schema, queue connection and all effective feature flags. Back up both databases, private files and retained application encryption keys. Restore to new isolated schemas and prove decryption and row/trigger integrity before scheduling changes.
2. Keep new feature/transport flags off. Quiesce financial/fiscal writers and workers during trigger changes. Confirm the existing trigger bodies/anchors and CREATE/DROP TRIGGER privileges. Migration `2026_12_11_000031_historical_performance_continuity` preflights all expected guards, probes privileges and restores captured guards on a replacement failure. MySQL DDL is not transactionally rolled back; a partially applied deployment must remain closed pending verification/repair.
3. Apply migration `2026_12_11_000032_fiscal_document_workflow` only after the established accounting schema and migration 31. It adds seven tables and append-only/insertion guards; it does not alter original business records. Verify every table, FK, unique key and trigger, not just the migrations table. A failed partial MySQL create must be investigated; do not blindly drop populated tables or rerun destructive setup.
4. Install application code with defaults off; verify normal authentication, original finance and scoped document reads. Schema additions tolerate older code while unused, but once new historical performance or valuation anchors are adopted, older financial writers do not understand them. Do not roll application code back across retained new facts while allowing writes.
5. Independently approve actual accounting/issuer mappings before enabling only their applicable internal feature. Provider transport remains off until all external prerequisites and actual acceptance tests pass. Do not enable an unavailable dependency to make a button appear usable.
6. On a fault, disable affected writes and drain/stop workers. Preserve sending/unknown attempts, original releases, keys, files and fiscal evidence. Prefer a forward fix. Populated fiscal-table rollback and adopted historical-performance guard rollback refuse to erase evidence. A database restore requires an explicitly reviewed recovery window and reconciliation of all subsequent financial/provider effects; it is not an ordinary code rollback.

## Verification evidence

All results below are local against identity-checked disposable MySQL 8.4 on loopback, synthetic accounts/data and normal browser sessions. Destructive Laravel refreshes are serial on `space_crm_test`; browser cohorts and restores use distinct databases. No operational record, hosted flag, website code, dependency lock or existing application key was changed.

- Historical targeted regression: 23 tests / 210 assertions; expanded settled/overpayment cases: 6 / 29. Original and joint historical adoption compatibility is included.
- Acquisition amendments plus initial fiscal tests: 15 / 85. Final fiscal/security plus transport tests: 12 / 73, before the additional concurrency hardening.
- Native historical cycle: independent reviewed opening retained prior earned 4,000 and prior remitted tax 500, with bank 2,920, AR 6,840, deferred liability 5,000, VAT payable 760 and retained equity 4,000 EGP. No old income/tax payment or original business row was replayed.
- Native acquisition cycle: original cost 100.01, actual price credit 20 allocated consumed expense 5 / remaining stock 15, supplementary cost 20 and final remaining issue. Inventory zero, expense/AP 100.01, original temporary cost zero; cash/original-record hashes unchanged.
- Native fiscal cycle: independent profile/source review, actual signing-request download, real synthetic CADES verification and disabled real submission. Arabic 390px dialog/table layout and absence of page JavaScript errors checked. Signature proof is not an authority delivery test.
- The first two-process delivery check retained exactly one sending event and one simulated provider call, but the second worker errored on stale state. This prompted current-read hardening and committed parallel/stale-snapshot/outer-transaction regression coverage; final results are recorded below when completed. No uncertain intent was reset or resent.
- Frontend: 53 checks, TypeScript and Vite build passed with the new shared-style forms. No frontend dependency or global design change.

The full snapshot run `historical-acquisition-fiscal-full` completed with **665 passed, one visitor HTTP timeout, 7,215 assertions**, 2,384.63 seconds. The exact failing test then passed alone: **1 test / 50 assertions**, 167.61 seconds, including registration, signed ERP delivery, ticket/gate checks and withdrawal. No product patch or increased timeout was used to obtain that rerun. The original full run remains a failed run; it is not relabeled all-green.

After the submission-fence hardening, the first fiscal-focused run exposed six rollback-fixture incompatibilities: delivery correctly refused the tests' outer transactions. Fiscal workflow tests now use identity-guarded committed disposable migrations, with no production bypass. The subsequent combined historical/acquisition/fiscal run `fiscal-committed-final` passed **26 tests / 179 assertions**, 425.97 seconds, including genuine parallel workers, stale withdrawal, committed-fence protection, linked credit/debit and signed return-receipt mapping. Later current-owner/environment hardening is tracked separately below; this result is not reused as a complete regression for that later patch.

Final native checks passed with normal sessions, including loaded acquisition screens, retained fiscal post-attempt controls, Arabic mobile dialog and historical review/unsaved multiple-zero forms. The initial browser recheck assumed a queue button on the already simulated submitted intent; the harness was corrected to check its retained state, without resetting or sending it again. The extra historical dialog check used the specific footer Close button rather than the shared header close icon. Neither harness correction required weakening authentication or changing product controls.

Final isolated ERP restore: **181 tables / 553 rows / 218 trigger definitions**, exact source/restored hashes and unchanged source. Encrypted profiles, intent document/source snapshots and signature bytes decrypted and matched their stored hashes using the key recovered from the encrypted synthetic private bundle. The synthetic certificate/encrypted private key were also recovered and their public keys matched. Retained source files, application keys, browser cohorts and backups were preserved. This is not hosted, offsite or operational recovery certification.

Both new migrations' populated `down()` guards were exercised against that separately restored synthetic copy. Both refused rollback before changing retained rows, table counts or trigger bodies. No operational migration or rollback was run.

ERP PR6 and Website PR4 were verified open, Draft and unmerged. Their remote heads do not include this local accounting branch. No GitHub Actions result is asserted for unpushed local changes. Website source and dependency locks were not changed.

Final current-owner/environment regression `fiscal-owner-environment-final` passed **18 tests / 143 assertions**, 268.34 seconds, with warnings/risky tests treated as failures. It includes four real committed concurrency cases and nine fiscal workflow cases plus the five transport cases. All **29 changed/new PHP files** were byte-identical to the isolated test runtime after the run. Final frontend verification passed all **53 checks**, TypeScript and Vite after the historical review/field corrections. No further application code changed after these checks.

The reviewed 39-file local checkpoint follows `78a42c5` on `codex/accounting-foundation`; its commit ID is supplied in the handover. No push, merge, hosted migration, deployment or commercial/provider activation occurred. The full run, successful isolated timeout rerun and final targeted runs are separate results, not a claim that a second complete current-head suite or GitHub Actions ran.
