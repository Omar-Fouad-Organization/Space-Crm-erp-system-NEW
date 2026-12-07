# Execution Stage 4 — receipt-linked commissions

## Release state

Initial protected staging is published: ERP code `635d6b608481c52b2cec51ac8ed868213264d8cf`, release `erp-635d6b6-stage4`. A final deal-card projection correction is under verification before a code-only roll-forward: the old React adapter independently calculated base × rate, which disagreed with the new discounted net ceiling. The backend now supplies the stored/ledger-authoritative potential and protects its approved compensation owner even after CRM reassignment. The additive migration ran on 6 December 2026 after authenticated fresh backups, independent restoration exercises and exact-code CI. Only the statement workspace is enabled: new-deal recognition, payouts and historical recognition remain disabled. All four new tables are empty; no existing commission was enrolled or recalculated. Both application PRs remain Draft and unmerged. No commercial launch.

## Calculation policy

Amounts are integer minor units using Brick decimal conversion, never binary floating point. Rounding is HALF_UP to the nearest minor unit. For a new deal with a base price:

1. Discount = round(base × discount percentage / 100).
2. Net sale = base − discount; VAT = round(net sale × VAT percentage / 100).
3. Gross contract must equal net sale + VAT.
4. Original commission ceiling = round(net sale × commission percentage / 100).

Without a separate base price, the negotiated gross is authoritative: net = round(gross / (1 + VAT rate)); VAT is the remainder. An unpaid approved credit reduces unearned potential proportionally; it never becomes a cash refund or reverses already earned cash commission.

Each immutable policy version freezes an attribution, ceiling and prospective allocation pool. Initially the pool is the ceiling and the cash denominator is the gross contract. A receipt earns round(pool × receipt / denominator), capped by the remaining ceiling. The final qualifying receipt absorbs the rounding remainder exactly. Approved changes preserve existing earned amounts: the new prospective pool is revised ceiling − already earned; its denominator is the remaining net customer obligation. A reduction below earned commission or an increase requiring earnings without future cash is refused. No automatic retroactive reallocation is performed.

For the required zero-VAT example, gross 800,000 EGP and 5% commission produce a 40,000 EGP ceiling. Receipts of 100,000 and 200,000 earn 5,000 and 10,000. An 80,000 refund against the first receipt reverses 4,000, leaving 11,000 earned. Eight monthly receipts of 100,000 earn 5,000 each. With a small 100.00 contract, eight 12.50 installments at 5% earn seven lots of 0.63 and a final 0.59, totaling exactly 5.00.

## Immutable sources and identities

Four additive tables: `commission_accounts`, `commission_policy_versions`, `commission_actions`, `commission_ledger_entries`. Existing deals, commissions, receipts, invoices, users and financial adjustments are not rebuilt or backfilled.

Entries carry the account, deal, employee, immutable policy version, currency, receipt, original accrual lot, relevant approved adjustment or reviewed command, actor, effective date, creation/review/settlement timestamps, reason and a unique event key. Composite foreign keys enforce account/deal/version/employee consistency. MySQL/MariaDB triggers refuse UPDATE and DELETE of entries and policy versions. The migration's down method refuses populated new tables; preserving the ledger requires a roll-forward, not dropping history.

Receipt and adjustment posting occurs synchronously inside the owning business transaction under the deal/account locks. Current locking reads avoid stale REPEATABLE READ balances after a wait. Receipt IDs, approved adjustment IDs and command identities cannot post the same event twice. Existing globally unique receipt references also reject a repeated receipt creation request; that retry returns validation failure rather than creating another receipt.

## Refunds, approvals and recovery

Refunds and receipt reversals reduce the original receipt lot, using its original version and employee. Cumulative reversal = round(original earned lot × cumulative eligible refund / original lot cash basis); the last full refund reverses the original earned amount exactly. Only the incremental difference is appended. Original receipts, invoices, accruals, approvals and payouts remain present.

For each lot let E = net earned, A = net approved, P = cash paid + explicit offset settlement, R = cash recovered + explicit offset recovery. Net settled S = P − R:

- Awaiting approval = max(E − A, 0).
- Payable = max(A − S, 0).
- Outstanding = max(E − S, 0).
- Clawback = max(S − E, 0).

A refund reduces excess approval as well as earnings. It never deletes a payout. For example, earning/approving/paying 50 followed by a 200 refund on a 1,000 receipt reverses 10 and records 10 recoverable. A subsequent full refund leaves 50 recoverable. Recording a verified 50 recovery clears that debt while keeping the original 50 cash payout visible.

All approval, payout, recovery, offset, future attribution, activation and historical recognition commands require an explicit request and independent review. The requester, compensation subject and future attribution recipient cannot approve their own command, including when IDs arrive as numeric strings. Review rechecks version and lot balances under lock. Actual payout/recovery recording requires method, verified settlement date and unique reference; the API does not transfer money. References are deduplicated per currency/method after trimming and case normalization. Offsets require an explicitly reviewed transfer between the same employee's accounts in the same currency. Cash and offsets remain separate. Disabling the ledger freezes writes on already enrolled deals instead of silently omitting the next receipt/refund/commission event. No service reads or changes base salary.

Cancellation without receipts earns nothing. Once receipts exist, cancellation requires zero net cash and an approved final credit settlement. A cancelled commission policy cannot be silently reopened. Ordinary salesperson reassignment changes CRM responsibility only; future compensation reattribution needs a separate managerial command, and old lots keep their approved owner.

## Employee statement and existing UI

The existing [Commissions page](https://greenlife-expo.com/ERP/#/commissions) and [Finance commission tab](https://greenlife-expo.com/ERP/#/finance) receive a native Card/Dialog statement, date-filtered transaction history, receipt references and reviewed command forms. Original page layouts, classes, fields and dialogs remain; the original register is explicitly labeled historical and excludes accounts already represented in the new statement. Legacy one-click approve/paid transitions are blocked while the new ledger is enabled.

Statements separate potential, collected/net collected, earned, awaiting, approved, physical cash paid/recovered, offsets, payable, outstanding and clawback. Server totals cover all matching accounts and group currencies without conversion; pagination totals are separately labeled. Date filters apply to movements, not current balances. Finance's existing commission metrics use the ledger for enrolled accounts and legacy records for unenrolled accounts, avoiding double counting. Customer cash-movement charts retain their existing receipt/refund meaning.

Server authorization combines `financial.fields.view`, commission action permissions, record access and exhibition membership. Ordinary sales see only their own compensation even with a broad CRM record scope. Former earners retain their own historical lots after reassignment, within their permitted exhibition. Other employees' future terms, commands and compensation are not exposed by own-only history. Deal projections redact another employee's commission fields when the ledger is enabled. Profitability requires permission to see all relevant compensation.

## Historical recognition and cutover

Final review correction: historical approval stores the exact set of already-approved workflow IDs in the reviewed opening command and links that command to its resolved account. A maximum request ID alone is not proof that a refund was recognized: a lower-ID request may still have been pending at cutover. Such a request accrues its reversal when approved later; replay of an adjustment explicitly present in the opening set is ignored. Missing opening membership fails closed instead of silently skipping or double reversing. No historical baselines have been activated on staging.

The read-only server reconciliation ran before any schema/state write and used a read-only REPEATABLE READ transaction. It classified 3 unpaid deals, 0 partially paid, 1 fully paid, 0 pending commission rows, 0 approved and 1 paid; no approved refunds or reversals. Its report digest was `e9d7e039268b3f64868fdea7520dff177884fa7325a13f8490f1b84822c4e21a`. The financial report itself stays private outside Git.

Historical entitlements retain the stored ceiling and their original rule: base price before discount where stored, otherwise original gross amount. They are never silently recalculated under the new net-of-VAT policy. Explicit historical recognition requires a current source digest, original attribution and a per-receipt allocation of earned/approved/paid/recovered opening balances. These must reconcile original cash, paid commission and recovery records. The original full-payment rule tested the obligation after approved credits: a fully settled historical commission therefore retains its original ceiling even if an unpaid credit reduced the customer obligation. The opening validation must not manufacture clawback from that credit. Independent approval sets payment/adjustment cutover fences. Opening rows are historical state, not new cash payouts. Later refunds apply only the remaining original receipt cash basis and exclude pre-cutover refunds. Automatic activation refuses accounts with existing receipts.

All four switches default false: `COMMISSION_LEDGER_ENABLED`, `COMMISSION_NEW_DEALS_ENABLED`, `COMMISSION_PAYOUTS_ENABLED`, `COMMISSION_HISTORICAL_BASELINES_ENABLED`. Proposed initial staging configuration exposes the workspace only; new-deal accrual, payouts and historical recognition stay false. Synthetic isolated fixtures explicitly enable them to test the complete cycle. No operational commission recognition or live payout activation is authorized by passing tests alone.

## Measured verification to date

- Final local financial/security subset against the deployed code, locked Laravel 12.74.0 / PHP 8.4 / disposable MySQL 8.4.13: **43 passed, 304 assertions**. This covers the receipt plans, eight separate monthly installments, rounding, refund/reversal/credit, cancellation, currency/VAT/discount, attribution/rate changes, reviewed payout/recovery/offset, historical pending/paid openings, pre-cutover refund fences, historical credits, own-only/exhibition permissions, numeric-string reviewer identity, immutable history and disabled-ledger write freeze.
- Independent two-process test: **1 passed, 22 assertions**; concurrent 400/600 receipts earned exactly 50 on a 1,000 contract, and duplicate workers did not create additional accruals despite pre-established stale snapshots.
- Existing UI/source-preservation subset: **33 passed**. Final TypeScript, standard build and the mounted `/ERP/` staging build passed. The existing bundle-size/dynamic-import advisories remain; no dependency/framework upgrade was introduced by Stage 4.
- Real isolated Chromium cycle passed: owner requests approval and payout, a different manager reviews, existing refund workflow reverses 4,000 after an 80,000 customer refund, and reviewed recovery clears the 4,000 clawback while preserving the original 5,000 cash payout. Earned remains 11,000; original receipts are retained. Finance loads the same ledger; sales has a read-only own statement; mobile scrolling remains inside the card. No operational account/file was used for the synthetic cycle.
- Initial lab trigger-creation failure (binary log privilege) and incomplete synthetic fixture failures were corrected and rerun. A subsequent statement aggregation reference bug was caught and fixed by the privacy/total test. These failures are not reported as successful financial runs.
- Fresh paired encrypted backup and independent-host restoration passed: ERP **90 tables, 78 business tables / 210 rows, 4 private assets**; Website **36 tables, 20 business tables / 222 rows, 6 assets**. Configuration decryption authenticated. Targets were uniquely named new local databases; existing operational/recovery databases were untouched. Audit tables were restored but excluded from comparisons to concurrent read-audit activity. This is a measured recovery exercise, not an ongoing off-site backup service.
- Read-only hosted preflight: MariaDB **10.11.20**, binary logging off, database-local trigger privilege present, new commission tables absent. No global hosted database setting was changed.
- Synthetic populated-ledger dump/restore passed independently: **94 tables**, **7 ledger entries**, **1 policy version**, **4 immutable triggers**, matching hashes for every table. An UPDATE on the restored ledger was rejected. The initial restoration exposed a trigger-definer privilege requirement; only the synthetic restore schema received the necessary TRIGGER privilege. A real future restore must explicitly rebind/authorize trigger definers for its isolated restore account, never blindly reuse operational privileges. No existing restore database was overwritten.
- GitHub Actions on the exact deployed code: [run 47651475691](https://github.com/Omar-Fouad-Organization/Space-Crm-erp-system-NEW/actions/runs/47651475691) **312 passed, 3,702 assertions**, 310.41 seconds. Frontend tests/navigation/typecheck/build and all PHP/JavaScript dependency audits passed. The three previous-release compatibility cases passed on Linux. CI allows trigger creation **inside its disposable MySQL container only**; suites remain sequential, with synthetic fixtures and no operational credentials/data.
- The earlier Windows full run was **303 passed, 6 failed, 3,581 assertions**, 1,418.59 seconds, on the preliminary snapshot before the final credit/reviewer/write-freeze additions. Failures were the three Website-companion migration subprocess cases and three previous-application subprocess JSON cases. They are retained in the local log and are not represented as a green local full run. The same cases passed in Linux CI; no suites were skipped or weakened to hide these results.

## Measured staging rollout

- Read-only reconciliation immediately before cutover matched the original report digest and source classifications exactly. Five application workers were paused and ERP financial writers held in maintenance during the additive migration and atomic entry-point switch. No Website release or operational record was edited.
- Fresh pre-migration paired encrypted backups authenticated. The migration took 533.47 ms on hosted MariaDB 10.11.20. The existing publisher correctly refused publication before schema compatibility existed; after migration its complete schema inventory check passed.
- Preservation checks passed before unfreezing and again after deployed browser checks: original business rows/columns, original application keys/configuration, private assets and access rules unchanged; exactly four additive tables and four triggers; zero operational ledger entries/accounts/actions/versions. Normal session activity and remember-token rotation during owner login/logout are excluded from business-record comparisons.
- Deployed-origin read-only Chromium checks passed after offline verification of the existing owner's credentials: protected Commissions statement, Finance tab, mobile layout, and deals/payments/invoices/commissions APIs. No failed password login, business write or protection bypass. The statement correctly reports no enrolled accounts and all three financial activation switches false.
- Public Website, ERP entry and Horizon each returned verified **HTTPS 200**. Anonymous ledger API returned **401**. All **9 supervised programs RUNNING**; real scanner feature-readiness check passed. Scanner, document, intake, portal and mail activation settings were preserved.
- A post-release paired encrypted backup was created and authenticated as well. Old releases, old hashed assets and private fallback entries/config were retained. Independent recovery exercises are measured above; an ongoing off-site backup service is not claimed.

## Deployment and rollback prerequisites

1. Complete remaining financial/security, full regression, build, browser and GitHub CI checks on the reviewed commit. Preserve the exact Website companion source and independent application keys.
2. Verify current hosted release/database identity, private authenticated backups and the isolated restoration result. Repeat read-only reconciliation immediately before cutover and stop if financial sources changed unexpectedly.
3. Quiesce financial writers before schema/code cutover. Confirm trigger support/privilege without changing global hosted settings. Apply only the additive Stage 4 migration; never `fresh`, seed, reset or import into the hosted database.
4. Publish the versioned ERP release using the existing verified mechanism and retain old release/config backups. Existing application schema and records remain readable by the previous app because the migration adds separate tables only. Keep financial writes quiesced until the new version's flags and preservation checks are verified.
5. Initial staging: ledger workspace enabled, all recognition/settlement switches off. Verify old financial records/private files/keys and receipts remain unchanged. Activate synthetic deals only in isolated fixtures first.
6. Before any live recognition: owner/financial management approve net/VAT/discount/credit/rounding policy, reassignment and rate-change behavior, the historical reconciliation, explicit opening allocations, independent reviewer assignments and reference verification process. Live payout and historical switches remain off until that review.
7. Before any new ledger entries exist, disabling all switches and returning to the retained previous application is possible under a financial-write freeze. Once ledger activity exists, **do not return to the previous writer**: it neither posts new accruals/refunds nor understands recovery balances. Freeze financial writes, preserve populated schema and roll forward to a reviewed correction. Never run down on populated history or restore a whole old database over newer receipts.

## Remaining financial activation requirements

No confirmed code blocker remains for this protected staging rollout. Live recognition/settlement remains deliberately unavailable until the owner and financial management approve the calculation/credit/rounding policy, review the private reconciliation and any explicit opening allocations, designate independent reviewers, and approve payout evidence, recovery and future-offset procedures. Existing paid entitlements must not be re-enrolled or paid twice. Activation requires a fresh backup and a separately authorized configuration change. Do not merge, enable operational payouts or launch commercially on the strength of this technical verification alone.
