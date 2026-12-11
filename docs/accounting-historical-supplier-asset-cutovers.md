# Historical supplier and fixed-asset cutovers

11 December 2026. Local continuation from `b4d1b5` on `codex/accounting-foundation`. No hosted database, release, financial record, application key or feature flag was changed. Existing Draft PRs remain unmerged.

This supersedes the supplier/fixed-asset opening exclusion in [the preceding review](accounting-historical-acquisition-fiscal-review.md), within the explicit EGP opening-only scope below. It is not a transactional history importer or statutory accounting certification.

## Delivered workflow and ownership

The existing Cutover review / Opening posting dialogs accept `lines[*].operating_opening` alongside the established customer, commission and FX schedules. New fields use the existing shared Cards, Inputs, Selects, Dialogs and Tables in English/Arabic. No navigation, theme, Clients or Deals layout was replaced. Posted historical roots are identified as **Historical opening** in Purchasing and Assets & treasury; they have no fabricated current-source journal.

The original independent closing review, source revalidation, backup/restore attestation, first-books-only check, opening journal approval, entity mutex and one outbox effect remain. The opening journal is the **only GL opening**. Immutable historical adoption/control rows connect it to original supplier instruments and asset masters. Existing `accounting_operations` integer IDs identify enrolled source roots; original external references are retained separately. UUID command keys retain their original idempotency purpose. No separate employee/user/session system or parallel financial ledger is introduced.

Supplier roots reuse the existing legal supplier master and exhibition authorization. A metadata-only supplier setup/scope can be independently reviewed before cutover when the new feature is enabled; this exception cannot prepare a financial transaction or bypass open-period/effective-policy checks. Supplier choices honor existing source visibility. Entity-wide closing evidence still requires organization/all-exhibition authority, and both Purchasing/Lifecycle action permissions. Source APIs and future payments retain record/event/entity permissions.

### Supplier schedules

Every schedule records the owning exhibition, original uppercase external reference/date, existing supplier ID and private evidence reference.

- **Invoice:** original net/VAT, prior credited gross/net, prior settled gross, original due date, original input recoverability and explicitly reviewed future credit/VAT adjustment accounts. Closing payable equals original gross minus prior credits and settlements. Credits use the original proportional tax basis, including prior cumulative credit rounding. They do not silently reverse old-period expense or tax declarations. Adjustment mappings cannot be supplier/asset controls or recognized cash; they are reviewed accounting policy, not guessed national rules.
- **Advance:** original paid amount and already used/refunded amount; only the remaining supplier advance is booked.
- **Deposit:** the same original/used evidence with a distinct supplier deposit control. A deposit cannot be presented as an allocatable advance.

Nonzero components require their own exact closing control rows. A fully settled invoice or fully used advance/deposit can attach to an actual noncontrol closing row without adding a zero-value journal line. Original cash references remain reserved by retained source identity, including the existing execution-identity constraint. No original payment, expense, input VAT or receipt is replayed.

The existing 200-row closing-package limit is retained. Each control component has one exact row owner; this is a reviewed opening workflow, not an unbounded bulk importer.

The normal payment, advance allocation, supplier credit, refund, deposit refund/retention and original due-date aging paths recognize these roots. Prior credits/settlements are subtracted before new reservations. Reported balances combine dated, posted historical control rows with current operating entries; source roots themselves never duplicate the GL. Internal archived source documents show actual opening control lines and `historical_opening` status, not an invented current invoice or the future credit-adjustment capacity. ETA's allowed fiscal-source kinds remain unchanged.

### Fixed-asset schedules

Each asset records a permanent original code, original acquisition/available-for-use dates, original cost, accumulated depreciation, residual, explicitly reviewed remaining useful days, cost/contra/expense mappings and optional original cost center. An optional supplier source key links the asset to the exact same original invoice/event in the package. Aggregate linked asset cost cannot exceed that invoice's remaining original cost after prior credits. Duplicate master/register codes are rejected.

Cost and accumulated depreciation reconcile to distinct exact closing rows. Equal depreciation balances across assets can use explicit `depreciation_source_key` references; the system never guesses which identical row belongs to which asset. Both opening GL components preserve the evidenced original cost center, including event-owned centers through the source-authorized opening path. Ordinary manual journal cost-center restrictions remain unchanged.

Future daily straight-line depreciation starts from the imported accumulated baseline and applies only remaining cost less residual over the reviewed remaining days. Transfer, disposal, closure checks and prospective valuation anchors include that baseline. Fully depreciated assets can be transferred/disposed without re-expensing their old depreciation. New disposal proceeds still require actual cash execution evidence and normal cash permissions.

Linked historical assets can use existing supplementary actual supplier cost, price-credit and physical-return workflows. The historical original cost basis is the reviewed opening evidence and adjustment mapping, **not a fabricated old journal line**. Historical prior credits enter cumulative credit capacity. Existing independent source/journal reviews and atomic return/credit joint posting remain mandatory. Generic supplier credits cannot bypass a linked asset's cost owner. Unlinked assets retain depreciation/transfer/disposal, but supplier amendments require the actual original invoice relationship to have been reviewed in the opening package; missing links fail with 422 rather than guessing or failing with an internal error.

## Safety and release contract

`ACCOUNTING_HISTORICAL_OPERATING_ENABLED=false` is the default. Actual activation also needs the existing operating, cutover-review, historical-opening and applicable lifecycle/posting dependencies. Retained reports remain readable with writes disabled. Future-source reviews and journal transitions recheck imported parent dependencies, so disabling continuity also blocks an already prepared/approved related payment from posting. It does not disable unrelated current business workflows.

New movements against imported parents require both actual document and accounting dates on/after the opening boundary. A later accounting date cannot be used to replay an earlier settlement/disposal already represented by closing facts. Parent validation handles malformed IDs through the normal typed validation path, and original record scope is enforced at the actual source endpoint.

Migration `2026_12_11_000033_historical_operating_cutovers.php` adds:

1. `accounting_historical_operating_adoptions`: unique original identity, source/opening links and immutable evidence/hash.
2. `accounting_historical_operating_entries`: exact journal-line/component ownership for supplier and asset controls.

Composite FKs retain entity ownership; unique source/line/identity constraints prevent double adoption. Insert triggers bind a source to its independently reviewed opening in `posting` state and bind each control row to its exact snapshot component, party, account, amount and GL line. Update/delete guards retain adoption, control and historical root evidence. The existing journal guard receives only a narrow historical-source exception backed by these rows; ordinary manual controls are still prohibited.

For a future separately authorized release: verify actual schema/release identities, backups/private keys/files and a new isolated restore first. Keep the flag off, quiesce financial writers, preflight the exact existing journal trigger and CREATE/DROP TRIGGER privileges, then apply migration 33 after migrations through 32. Verify both tables, FKs, seven new trigger definitions and the preserved journal guard before installing/enabling dependent writers. The migration checks its anchor before DDL and restores the original journal body if replacement fails. MySQL DDL is not transactional: a partial failure stays closed pending inspection/repair; never blindly drop populated tables to rerun it.

After adoption, older Purchasing/Lifecycle writers do not understand the historical balances/depreciation baseline. A code rollback must stop those writers and retain compatible readers; prefer a forward fix. Populated `down()` refuses to erase history. Back up retained operating/adoption/control/master/claim/journal/outbox rows, issued private documents and application keys together. A whole database restore needs reconciliation of every later financial effect, not an ordinary application rollback.

The scope is EGP, opening-only supplier instruments and daily straight-line remaining asset schedules. FX supplier balances, general inventory opening imports, retrospective transaction/tax replay, unreviewed revaluation/impairment methods and mixed-rate/line-specific tax corrections are not inferred by this path. Existing CRM sales, receipts, commissions, payroll, CMS, B2B and actual business records are not converted or reset.

## Local verification

All demonstrations use identity-guarded disposable loopback MySQL databases and synthetic accounts. Destructive test refreshes run serially on `space_crm_test`. Native browser work uses a separate fresh cohort; SQL restores use new schema names. No operational migration, seeding, deployment, merge or real payment/provider call occurred.

- First focused supplier/asset run reached the new opening writes; three failures were a test helper treating the trial-balance object as an array. The corrected broader opening/lifecycle regression passed **31 tests / 204 assertions**.
- Expanded regression exposed a real partial-select lookup integration defect: the new historical status lookup needed `entity_id` in approved source choices. It was corrected without changing the original lookup contract. Subsequent supplier/history/concurrency regression passed **27 tests / 151 assertions**.
- Broad financial, commission, CRM and granular authorization regression: **441 tests / 4,819 assertions**, 464.66 seconds, no warning/risky failures. This checkpoint precedes the final historical document/cash identity and linked-amendment refinements; their focused results are recorded separately. It is not a second full ERP or GitHub Actions claim.
- Two real PHP-worker races prove competing independently reviewed openings yield one authoritative opening/adoption set, replaying the winning post has one effect, and competing supplier settlement reviews cannot reserve the same original payable twice.
- Native Chrome used separate normal maker/reviewer sessions to fill four schedules, review the closing evidence and submit/approve/post the opening journal. Initial balances: supplier AP60, advance20, deposit10, asset cost100 and accumulated depreciation40 EGP, with no new cash or expense. It then prepared/reviewed/posted an actual synthetic supplier payment30 and new depreciation40 through the existing native dialogs. Ending cash -30, AP -30, advance20, deposit10, asset100, accumulation -80, new depreciation expense40. Original business-table hashes remained unchanged. Arabic 390px view had no body overflow or JavaScript errors. Screens were visually inspected.
- Native harness corrections used the observed source-row ancestor and existing **Posted supplier invoice** label; no product permission, authentication or record was weakened/reset. Retained synthetic attempts were reused rather than reseeded.
- Frontend: **53 checks**, TypeScript and Vite passed after the bilingual form/status/guidance changes. Clients/Deals/shared design and dependency files are preserved.
- Preopening backup/restore: **183 tables / 225 trigger definitions**, exact row and trigger hashes, source unchanged. The opening form used this actual isolated proof; it was not represented as hosted backup certification.

Final linked-amendment/internal-document regression passed **42 tests / 254 assertions**, 194.18 seconds. It includes historical asset price credits and physical returns with exact prior credit/depreciation continuity, atomic paired posting and replay protection. A test initially tried to inspect an operating document through the intentionally sales-only fiscal-source adapter; the test was corrected to issue an authorized private internal document. The fiscal-source restriction was not relaxed.

Final boundary/continuity/opening regression passed **54 tests / 322 assertions**, 185.14 seconds. The exact source-endpoint/malformed-ID/record-scope case then passed separately: **1 test / 6 assertions**, 53.09 seconds. All **18 changed/new PHP files** were byte-identical to that final isolated runtime. These final targeted runs cover subsequent guards; the earlier 441-test checkpoint is not represented as a complete current-head rerun.

The positive linked historical supplementary-cost case also passed **1 test / 6 assertions**, 62.49 seconds: original cost90/prior depreciation40 plus an actual supplementary20 produces cost110, final accumulated depreciation110 and only70 of new expense, with no duplicated payable or cash. Original invoice reference validation matches the existing supplier contract (1–100 characters); a separate **1 test / 17 assertions**, 60.41 seconds, retained and aged the actual short reference `A1` while proving one opening and no old cash/cost replay. No application code changed after these final checks.

Post-cycle isolated restore passed: **183 tables / 236 synthetic rows / 225 trigger definitions**, exact row/body hashes and unchanged source. Migration 33's populated rollback refusal was exercised against the restored copy; roots, control rows, GL and trigger hashes remained unchanged. An encrypted backup of the synthetic private configuration was recovered and its application key verified with an encryption/decryption round trip. Original private configuration, cohorts, files and dumps were retained. No hosted/offsite recovery certification is claimed.

The final native recheck also verified explicit original VAT recoverability in the review summary and retained the same posted source/journal records. No repeated payment, depreciation, reset or reseed was used to obtain the pass.

Read-only GitHub verification confirmed ERP PR6 and Website PR4 open, Draft and unmerged. Website checkout remained clean; Clients/Deals/shared design files and dependency manifests/locks were unchanged. This is a local checkpoint on `codex/accounting-foundation`; no push, merge, deployment or operational migration occurred, and no GitHub Actions result is claimed. The local commit ID is supplied in the handover.
