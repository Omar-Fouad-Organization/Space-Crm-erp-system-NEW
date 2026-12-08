# Accounting acceptance evidence

Status legend: PLANNED, PARTIAL (verified component; combined case incomplete), IMPLEMENTED, PASS (named run/commit/environment), BLOCKED (exact dependency). Baseline Stage4 tests do not prove the new master requirements. All data below synthetic. Test VAT14% is configurable and not production policy.

| ID | Required combined source/subledger/GL/UI assertion | Current status |
|---|---|---|
| A01 | 100k net +14k tax, 34.2k receipt ->30k eligible ->1.5k commission | PLANNED: new allocation/GL bridge; reuse decimal lot math |
| A02 | Eight installments earn from first confirmed collection | PLANNED integrated GL; existing commission test is reusable |
| A03 | Executed11.4k refund ->500 reversal; approval/credit alone no cash effect | PLANNED: legacy semantics require versioned execution boundary |
| A04 | Paid commission refund creates500 employee recovery, no fictitious cash/double expense | PLANNED integrated GL/payroll settlement |
| A05 | 1m contract,300k collected; cancellation cancels700k future scope, refunds/credits/booth reconcile | PLANNED |
| A06 | Ten replayed confirmations and parallel refunds ->one effect, bounded liability | PARTIAL: source replay/enrollment/issue/clearing/allocation/post races verified; executed refund race pending |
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
| A17 | Advance deferred until evidenced performance; recognition once per obligation | PARTIAL: invoice/advance remain liabilities; performance recognition pending |
| A18 | Close blocks backdating/edit; linked correction and idempotent retained earnings close | PARTIAL: posting lock/immutability/linked correction verified; certified/year-end close pending |
| A19 | AR/AP/employee controls, balanced TB/BS/cash/equity and source drilldown reconcile | PARTIAL: sales AR/customer controls reconcile to GL; other controls/statements pending |
| A20 | Bank/import replay deduplicated; partial/many-to-many allocations and visible unapplied cash | PARTIAL: enrolled partial allocations/unapplied cash verified; bank import/cross-stream matching pending |
| A21 | API/private file/exhibition/entity/payroll denial including direct URL bypass | PARTIAL: source/API/entity/exhibition/record and existing attachment denials verified; payroll-specific controls pending |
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

## Governance/source integration evidence — 8 December2026
- Local focused AccountingFoundationTest + AccountingConcurrencyTest:20 tests/248 assertions PASS (outputs/stage5-validation/erp-accounting-governance-races-fixed.log). Covers tax independent approval, exact string rate/treatment validation, historical effectivity, immutable approved versions, explicit prospective policy and stale policy posting rejection, rejection replay, immutable history, no draft relinking, linked independently posted correction, old snapshot compatibility, source reconciliation/hash replay/stale source conflict, scoped denial, and independent-process posting/period/access/policy/tax races.
- One earlier ordered-race failure exposed an unlabelled worker/barrier connection-order assumption. Workers now transmit and validate their identity before ordered release. The final result exercises the intended order. A first run also recorded test trigger-prerequisite failures and an incomplete synthetic contact fixture; these were corrected, not presented as application passes.
- Real local Laravel/MySQL + Chromium:7 checks PASS (outputs/accounting/browser-governance-result.json): native initial/successor tax approval, prospective policy, reject/correct/review/post, real CRM source reconciliation and unposted capture, Arabic RTL390px/no overflow, zero JS errors and all source hashes unchanged. Isolated fixture has one rejected and one posted correction, one posting outbox and one unposted sales snapshot. No real exhibitor or business records used.
- Frontend52 tests/typecheck/build PASS;40 sidebar destinations validated. Original Clients/Deals/shared UI and CSS byte-preservation test remains green.
- Broader accounting + commission/invoice/workflow/attachment regression result is recorded in accounting-progress.md after completion. No result in this section represents all24 master acceptance scenarios or operational sales-ledger activation.

Final hardening verification:20/262 PASS including explicitly ordered policy approval before an already-started old-policy post; the current locked-chain resolver blocks it without an outbox event. Final recoverability-policy test1/13 PASS after removing an inferred restriction; this setting remains explicit and independently approved. Broader sequential local financial/security regression72/671 PASS predates that resolver-only hardening. All outputs are isolated local results, not new GitHub Actions results.

## First sales posting actual evidence — 8 December2026
- Initial source suite4/39 PASS after correcting canonical JSON hashing. Initial storage-order comparison falsely detected a changed receipt; recursively canonical object hashing preserves list order and now compares content, not MySQL JSON key order.
- Expanded source tests9/98 PASS, then security suite11/108 PASS. Independent PHP processes establish stale snapshots before competing enrollment approvals, invoice issues, clearing confirmations, allocations and duplicate posting. Exactly one authority/issue/clearing/allocation wins, and duplicate post creates one outbox and customer-entry set.
- Broader sequential local financial/security/booth regression: **104 tests/981 assertions PASS**,674.95s (outputs/stage5-validation/erp-accounting-sales-financial-regression.log). This precedes final read-only-history/transition-gate refinements and final calendar-specific targeted tests; their exact results are in accounting-progress.md. No full new GitHub Actions result is claimed.
- Final source/date suite: **11 tests/75 assertions PASS**,29.34s (erp-accounting-sales-gate-calendar-final.log), including disabled transitions, preserved read-only source history and future actual-clearing/issue rejection. Manual customer-control bypass still fails at both API and DB posting boundaries; failed posts leave no customer entries/outbox. Source tampering, closed periods, duplicate issues, source scopes, history rewriting and legacy refund bypass are rejected.
- Original Clients/Deals/shared primitives/styles stay byte-identical. The old Payments page has only the explicitly enumerated Cairo import and two civil-date substitutions; the preservation test still checks every other byte. The original service keeps supplied-date truncation and changes only its date fallback. Winter/summer midnight tests verify the new helper.
- Browser evidence distinguishes the first cycle (four stages passed before a modal-background selector timeout; resumed safely without reset) from the final fresh same-day Cairo cycle. See progress for final counts. All records are synthetic; no production capacities, bank delivery, fiscal certification or actual business balance claims.

Final fresh same-day Cairo browser: **7/7 PASS** uninterrupted, plus final write-disabled read-only invoice/history check PASS. Actual receipt_date matches the8 December enrollment, source/GL hashes unchanged by review/allocation, no JS errors or mobile overflow. Earlier resumed cycle remains separately recorded; no failed stage is counted as a passed full run. Final frontend53/typecheck/build PASS. Explicit finance-role cycle1/6 PASS; reusable fixture refusal test1/3 PASS before record creation under an untrusted connection override. No full A01-A24 case is promoted to PASS by these partial source results.

## Credit/refund/commission actual verification — 8 December 2026
Focused source cases cover unpaid and paid original-tax credits, refund approval versus actual execution, original-lot commission reversal before/after payout, employee recovery without double expense, overcredit/refund/execution caps, independent review, disabled dependencies, original record hashes, replay and read-only history. Additional final checks cover pending-receipt enrollment, compensation/entity/record/exhibition scope, cumulative rounding, immutable populated history and fixed cost/rate policy. Exact final results are recorded in accounting-progress.md; no planned case is promoted to PASS merely by listing it here.

Real independent PHP workers establish stale snapshots before competing refund approvals, executions, credits and duplicate posts: 2 tests /116 assertions PASS,243.79s, erp-accounting-adjustments-races.log (also retains the original enrollment/issue/clearing/allocation races). Existing generic control-account bypass and legacy workflow tests remain part of the relevant regression.

Real Chromium/Laravel/MySQL synthetic cycle:12 checks PASS, browser-adjustments-result.json. Native source enrollment and commission mapping, original Payments receipt, issue/clearing/partial allocation, credit, separate refund approval, actual execution and two existing commission-event GL bookings. English desktop and Arabic390px/no body overflow/no JS errors. After invoice10260 and refund2280, bank7980; eight posted journals/outbox events. All tracked original source row hashes remain unchanged after the one intentionally created synthetic receipt. A write-disabled read-only recheck also PASS with every tracked source/GL hash unchanged. No hosted-origin, provider delivery or actual bank execution is claimed.
