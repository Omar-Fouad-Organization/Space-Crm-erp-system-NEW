# Accounting acceptance evidence

Status legend: PLANNED, IMPLEMENTED, PASS (named run/commit/environment), BLOCKED (exact dependency). Baseline Stage4 tests do not prove the new master requirements. All data below synthetic. Test VAT14% is configurable and not production policy.

| ID | Required combined source/subledger/GL/UI assertion | Current status |
|---|---|---|
| A01 | 100k net +14k tax, 34.2k receipt ->30k eligible ->1.5k commission | PLANNED: new allocation/GL bridge; reuse decimal lot math |
| A02 | Eight installments earn from first confirmed collection | PLANNED integrated GL; existing commission test is reusable |
| A03 | Executed11.4k refund ->500 reversal; approval/credit alone no cash effect | PLANNED: legacy semantics require versioned execution boundary |
| A04 | Paid commission refund creates500 employee recovery, no fictitious cash/double expense | PLANNED integrated GL/payroll settlement |
| A05 | 1m contract,300k collected; cancellation cancels700k future scope, refunds/credits/booth reconcile | PLANNED |
| A06 | Ten replayed confirmations and parallel refunds ->one effect, bounded liability | PLANNED |
| A07 | Mixed space/sponsor/fee/tax allocations and approved reallocation | PLANNED |
| A08 | Later rates/owners/tax do not rewrite original entitlements or reversal snapshots | PLANNED integrated GL; existing lots reusable |
| A09 | Gross receipts/fees/clearing/net bank reconcile; fee not net commission basis | PLANNED |
| A10 | 100k supplier advance,150k service invoice ->50k payable,150k expense | PLANNED |
| A11 | Invoiced PO scope leaves commitment without double counting | PLANNED |
| A12 | Refundable deposit out/back changes no profit; retention independently approved | PLANNED |
| A13 | Payroll clears existing commission payable; returned salary restores liability | PLANNED |
| A14 | Capital/loan/distribution/principal classified outside sales/operating expenses | PLANNED; agreement activation pending |
| A15 | Shared2m allowance,600k allocated ->1.4m unallocated; visible overrun; zero journals | PLANNED |
| A16 | Forecast import leaves TB/bank unchanged | PLANNED |
| A17 | Advance deferred until evidenced performance; recognition once per obligation | PLANNED |
| A18 | Close blocks backdating/edit; linked correction and idempotent retained earnings close | PLANNED |
| A19 | AR/AP/employee controls, balanced TB/BS/cash/equity and source drilldown reconcile | PLANNED |
| A20 | Bank/import replay deduplicated; partial/many-to-many allocations and visible unapplied cash | PLANNED |
| A21 | API/private file/exhibition/entity/payroll denial including direct URL bypass | PLANNED |
| A22 | ETA/email/provider failure visible; financial commit retained, no second payment on timeout | PLANNED |
| A23 | Actually download/open Arabic/English PDF/XLSX, numeric cells/formula-safe text/filter basis | PLANNED |
| A24 | Approved dataset reconciles before/after cutover; independent authenticated restoration | PLANNED; opening approval pending |

Foundation acceptance must additionally cover invalid/nonposting/cross-entity account, non-balanced/zero-sided lines, Decimal range/rounding, stale approval, maker/checker, effective policy, overlapping/closed periods, duplicate event payload conflict, simultaneous post/close, database-level immutable posted history, explicit reversals, audit/outbox atomicity, and previous release compatibility. Only mark PASS with actual evidence; a successful build or a mocked external response is not an accounting cycle or delivery confirmation.

## Foundation-only evidence (not completion of A01-A24)

7 December 2026: final focused AccountingFoundationTest **13 passed / 94 assertions**; AccountingConcurrencyTest **1 passed / 24 assertions** (independent PHP processes with pre-established stale snapshots). Relevant broader accounting/commission/invoice/workflow/attachment subset **65 passed / 534 assertions**, then the final new ownership-scope test passed in the focused run. **52 frontend tests**, **40 navigation destinations**, TypeScript and production build pass. These are local isolated results; full Linux CI must be reported separately on the exact committed head.

Real Laravel/MySQL/Chromium: **7 initial + 4 extended checks passed**, using separate acct_ui_* synthetic records. Native create/submit/independent review/post/TB, full linked GL reversal, period lock/owner reopening, legal entity/proposed-chart preview and English desktop/Arabic390px RTL were exercised. Original synthetic CRM source hashes unchanged; 2 posted GL journals, 2 immutable outbox events and one reversal; no actual refund/payment executed. Settled dialogs and original Clients/Deals references were visually inspected. Fixture settings and harness selectors were corrected before final passes; no product-design mutation was required. No operational records, policies, flags or schemas changed.

The mandatory sales allocation, executed customer-refund/commission bridge, procurement/payroll/bank/assets/budgets/tax/financial-statement/export/cutover journeys remain PLANNED. A manual-journal trial balance is not proof of an integrated accounting cycle or framework compliance.

## Access follow-up actual evidence
7 December2026: local AccountingFoundationTest + AccountingConcurrencyTest sequentially passed15 tests/157 assertions, including replay-safe membership grant/revoke, hidden membership list, protected finance owner, inactive user, field injection and stale-snapshot revoke/post race. Native Chromium access workflow passed4 checks. Frontend52/typecheck/build passed. Evidence: outputs/stage5-validation/erp-accounting-access-deterministic.log and outputs/accounting/browser-access-result.json outside source control. This is partial foundation evidence, not completion of the24 master acceptance scenarios. No hosted or production execution.
