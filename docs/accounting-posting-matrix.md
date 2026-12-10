# Accounting posting matrix

> Current consolidated completion scope, actual verification and remaining gaps: [Accounting completion review](accounting-completion-review.md). Historical entries below retain their original scope/date; they are not a current whole-system completion claim.


PROPOSED for finance-owner review; not an approved production posting policy. All events require a valid entity, approved effective policy, source snapshot, open accounting date, balance and action/record/exhibition permission. Tax recognition timing requires company-specific approval; examples are not tax advice. Event keys include entity/source/immutable version/event, not just request timestamps. Reversals use originating settings. Never post a budget or duplicate the commission entitlement ledger.

| Event | Prerequisite | Debit | Credit | Reversal / replay boundary |
|---|---|---|---|---|
| Quote/contract/installment reschedule | Commercial approval | None | None | Version schedule; no duplicate invoice/tax. |
| Invoice before performance | Issued approved snapshot; approved tax point | Trade AR gross | Contract liability net; applicable output tax | Linked credit/debit note, original tax snapshot; issued-document event once. |
| Confirmed receipt allocated to AR | Authoritative cleared payment, allocation | Bank/cash/provider clearing gross | AR gross | Receipt confirmation event; failed receipt/chargeback linked execution, no duplicate receipt. |
| Unallocated customer advance | Confirmed funds and customer | Bank/clearing | Customer advance; tax if required by approved tax-point policy | Explicit later allocation; no revenue from cash alone. |
| Performance satisfied | Approved obligation evidence, net remaining liability | Contract liability | Booth/sponsor/service revenue | One obligation/version recognition; sponsorship benefits have own dates. |
| Commission earned | Confirmed eligible booth net allocation, original rate/split | Commission expense OR approved deferred acquisition cost | Commission payable | Link existing lot; no sponsorship/VAT/fees eligibility by default. |
| Approved commission payout | Independently approved actual execution | Commission payable | Bank/cash | Payment reference; payroll settles/transfers same payable, never expense again. |
| Refund approval | Approved obligation and original allocations | Appropriate liability/AR/returns treatment under policy | Refund payable | Not cash execution; no collection-based commission reversal. |
| Executed customer refund | Confirmed original-receipt refund and remaining limit | Refund payable | Bank/clearing | Unique execution reference; commission adjustment uses original eligible net/rate. |
| Unpaid commission reversed | Executed refund/failed receipt eligible original lot | Commission payable | Original expense/deferred acquisition cost | Cumulative adjustment cannot exceed original commission. |
| Paid commission reversed | Same, already-settled lot | Employee recovery receivable | Original expense/deferred acquisition cost | Not fictitious cash; recovery settlement separate and approved. |
| Employee recovery received | Confirmed approved recovery | Bank OR existing employee liability on lawful approved offset | Employee recovery receivable | No cash unless actually received; departed employees retain balance. |
| Provider fee and settlement | Gross receipt + provider statement | Bank net; bank fees | Provider clearing gross | Gross/fee/net reconcile; fee does not reduce eligible customer consideration. |
| Supplier invoice | Accepted service/goods, match/exception, approval | Expense/prepayment/asset/inventory; eligible input tax | AP | Source invoice unique supplier/entity/number; payment not second expense. |
| Supplier advance | Approved execution | Supplier advance | Bank | Apply against AP later; remaining AP only. |
| Advance application | Approved invoice and same supplier/currency | AP | Supplier advance | Unique allocation; no expense again. |
| Expense float | Approved transfer | Employee advance | Bank/petty cash | Settlement evidence recognizes expense separately. |
| Refundable deposit paid/recovered | Approved refundable terms/confirmed funds | Deposit / Bank | Bank / Deposit | No profit; retention is separately reviewed treatment. |
| Accrual / invoice clearing | Approved uninvoiced accepted service | Expense | Accrued liability | Scheduled linked reversal or invoice clearing, never duplicate expense. |
| Payroll earned | Approved versioned calculation | Payroll expense/employer costs; existing commission payable transfer as appropriate | Employee/tax/contribution payables | Commission already recognized must not be expensed again. |
| Payroll actually paid/returned | Confirmed bank outcome | Payroll payable / Bank | Bank / Payroll payable | File generation alone has no settlement effect. |
| Depreciation | Available-for-use asset, approved method/life | Depreciation expense | Accumulated depreciation | Unique asset/period/version; no invented lifetime. |
| Company bank transfer | Actual transfer, both owned accounts | Destination bank/transfer clearing | Source bank | Neither revenue nor expense; omit inflated cash-flow movements. |
| Capital/loan/distribution | Reviewed agreement/classification | Bank / borrowing / distribution-equity | Capital or borrowing / Bank | Never sales revenue or operating expense for principal. |
| Budget/forecast/PO commitment | Approved planning version | None | None | Forecast import/reallocation has no GL effect; invoice reduces commitment. |
| FX revaluation/tax/year-end close | Approved rates/policy/open close-run | Approved mapped accounts | Approved mapped accounts | Versioned idempotent run; no unexplained rounding plug. |

## Implemented sales review boundary
Sales reconciliation and review snapshot capture: **no debit / no credit / no posting event**. Existing invoice references are not issued invoices, recorded cheques/cards/transfers are not proof of cleared funds, and approved legacy refunds are shown separately rather than reclassified as executed refunds. The new bridge therefore refuses implicit GL conversion. This intentionally leaves the issued-document and settlement posting rows in the matrix pending implementation and reviewed source contracts.

## Implemented first source stream
| Authoritative event | Debit | Credit | Boundary |
|---|---|---|---|
| Independently issued accounting invoice | Customer AR gross | Customer contract liability net + approved invoice-point output tax | Immutable negotiated price/tax snapshot; one whole-contract issue; separate journal review/post. No revenue recognition. |
| Independently confirmed actual recorded receipt | Mapped bank/cash/provider asset gross | Customer advance gross | Not automatic from legacy payment status; actual nonfuture clearing date and reviewed evidence reference; separate journal post. No second commission entitlement. |
| Approved receipt allocation | Customer advance gross | Customer AR gross | Same enrollment/client/exhibition/currency, both parents posted; approved pending allocations reserve funds. No bank, revenue or VAT again. |

The initial mapping can use the same customer liability control for deferred consideration and unallocated advances, distinguished by source kind. Neither invoice issue nor cash receipt recognizes performance revenue. Full receipt10260 and allocation5130 leave AR5130, unallocated advances5130 and bank10260; the unchanged deferred net9000 and output tax1260 reconcile. A half receipt5130 fully allocated leaves AR5130 and zero unallocated cash. All amounts here are synthetic assertions, not actual business values.

Not implemented/activated by this source stream: reconciled source credit/debit notes, executed refunds/chargebacks, net provider fees, commission-cost GL bridge, performance recognition, historical enrollment/openings or FX. Legacy financial adjustments for enrolled streams fail closed until a source-aware amendment exists. Never route these through a generic manual customer-control journal.

## Implemented credit/refund/commission extension — 8 December 2026
| Authoritative event | Debit | Credit | Boundary |
|---|---|---|---|
| Issued original-invoice credit | Contract liability net; original output VAT | Unpaid AR, then released paid amount to customer advance | Original cumulative tax proportions; original allocation-release evidence. No cash or earned-commission reversal. |
| Independently approved refund liability | Available original customer advance | Distinct customer refund payable | Reserves original clearing capacity; no bank cash. |
| Confirmed actual refund execution | Refund payable | Original mapped bank/cash | Nonfuture evidence-backed execution, limited to reviewed authorization. Posted execution reverses the original commission lot. |
| Existing cleared-receipt commission accrual mirrored to GL | Reviewed commission expense or acquisition-cost asset | Employee commission payable | Original five-percent net excluding VAT; GL mirror does not create another entitlement. |
| Unpaid commission reversal | Employee payable | Original cost account | Linked to original receipt lot/rate. |
| Already-paid commission reversal | Employee recovery receivable | Original cost account | Recovery is not assumed to have been collected. |
| Existing reviewed actual commission payout | Employee commission payable | Bank/cash | No expense again. |
| Existing reviewed actual employee recovery | Bank/cash | Employee recovery receivable | No income or second expense reversal. |

Source approval creates drafts; the table describes posted effects. Original entitlement events and GL bookings have separate unique identities and reconciliation history. Pending commission effects must be reviewed/booked before any certified period close. This extension does not implement performance-revenue recognition, cost amortization/impairment, debit notes, provider chargebacks/fees, FX, historical cutovers or live ETA submission.

## Implemented source exceptions and treasury FX
| Authoritative event | Debit | Credit | Guard |
|---|---|---|---|
| Reviewed pending-source void/replacement | None | None | Original unposted journal/source retained; reservation releases; linked replacement starts as a new draft. No posted void. |
| Actual provider chargeback | Original unallocated advance and/or reopened AR | Original mapped bank | Original clearing/released allocations and shared return caps. Commercial sale/VAT stay unchanged. |
| Separate evidenced provider fee | Reviewed fee expense | Bank | Separate from customer amount and commission reversal basis. |
| Approved treasury currency purchase | FX bank at evidenced EGP cost | EGP settlement bank | Original units, EGP-per-unit rate/date and statement evidence; fx control reconciles to GL. |
| Remaining foreign-bank revaluation | FX bank for gain, or named unrealized net FX for loss | Named unrealized net FX for gain, or FX bank for loss | Approved date/rate and current remaining units; no unit/cost change. |
| Weighted-average FX settlement | EGP bank proceeds; recycle unrealized gain or recognize realized loss as applicable | FX bank carrying portion; recycle unrealized loss or recognize realized gain as applicable | Original foreign units, weighted cost and current carrying basis retained. |
| Historical opening review/acknowledgment | None | None | Immutable preview only. No import, cutover-date update or posting endpoint. |

For a treasury settlement with EGP proceeds P, historical weighted cost H and carrying amount C: bank DrP, foreign bank CrC, net unrealized Dr(C-H), net realized Cr(P-H), reversing debit/credit for negative signed differences. Thus both total GL and remaining foreign-unit/cost/carrying balances reconcile without a balancing plug. Net FX presentation is explicit owner-approved policy, not an inferred accounting framework. Last settlement consumes all residual cost/carrying and recycles unrealized balance. Posting replays produce one FX/control/outbox effect.

Provider reversals do not cancel the underlying contract. A later commercial credit uses the original invoice tax snapshot. Historical figures, bank openings and FX sales are not silently converted into this new treasury stream.

## Reviewed historical opening posting (restricted current path)
| Event | Debit / credit | Source and continuity guard |
|---|---|---|
| Stage/acknowledge closing review | None | Original review and source SHA retained; never itself activates books. |
| Prepare/submit/independently approve opening journal | None | Existing Clients/Deals-style workspace; current finance owner separately approves exact journal and closing evidence. |
| First EGP non-control opening | Exact reviewed balanced closing TB lines | No posted entity books; approved policy/open nonfuture boundary; native customer/employee/receipt adoption prohibited. |
| First FX bank opening | FX bank Dr evidenced EGP carrying amount; named unrealized net balance equals cost minus carrying; other reviewed closing TB lines balance | Original foreign units, historical EGP cost, rate/date and profile retained in an internal opening source and FX position. It is not a currency purchase or replayed cash transfer. Multiple banks share one reviewed EGP opening journal. |
| New FX purchase after opening | Existing evidenced purchase rules | Adds units and cost to the imported weighted basis; no repeat opening transaction. |
| Post-opening revaluation/settlement | Existing C/H/P formula above | Uses original opening cost/carrying plus subsequent events; final settlement leaves zero units/cost/carrying and recycled unrealized balance. |
| Cancel independently reviewed unposted opening | None | Owner reason, retained root/review/voided journal; no boundary or native record change. |

The previous no-posting opening-review row still applies to review alone. Customer/employee/supplier/asset opening posting, historical transaction replay and generic reversal of a posted opening remain rejected. EGP functional ledger and EGP sales constraints are unchanged.

## Original customer invoice and receipt opening continuity
| Event | EGP posting | Authoritative guard |
|---|---|---|
| Stage/review original invoice and all receipt allocations | None | Native client/deal/invoice/payment IDs, original document/tax/bank evidence and immutable fingerprints; eligible declared basis only. |
| One approved customer opening | Exact closing AR debit; unperformed net plus unallocated cash to customer liability; original unremitted VAT and authoritative non-control closing TB lines | Existing root is the sole opening; original invoice/receipt/allocation snapshots bind to it through separate immutable provenance. No sales-event replay. |
| Collect remaining invoice balance | Existing new-clearing Dr bank / Cr customer liability, followed by allocation Dr customer liability / Cr AR | Original historical confirmed cash counts toward total collection caps. Recorded pending receipts alone add no new GL. |
| Allocate originally unallocated receipt | Existing allocation Dr customer liability / Cr AR | Uses the original imported clearing's remaining capacity; no bank/tax entry. |
| Credit original invoice and return money | Existing cumulative original net/VAT credit plan, independent refund liability, then actual execution | Original tax basis and original allocation/cash lots; approval never implies executed cash. |
| Provider return of original historical cash | Existing unallocated-liability/reopened-AR Dr / original bank Cr | Original clearing ID, shared refund/chargeback caps, evidence and source review; sale/VAT remain until a commercial credit. |

The original invoice retains its number/date and historical-reference status; no new fiscal issuance or old bank transfer is generated. Imported sources cannot be amended or manually voided, even with a legacy null-journal correction proof. Opening customer control entries plus ordinary forward customer entries must equal posted GL. Commission history is not inferred or regenerated by this path; incompatible contracts are blocked before adoption.


## Existing historical commission lots: explicit first-opening and subsequent events

| Authoritative event | Debit | Credit | Fence |
| --- | --- | --- | --- |
| Reviewed original employee closing schedule | Original recovery asset, if positive; other owner-reviewed TB balances | Original outstanding employee payable, if positive; other owner-reviewed TB balances | Separate employee/account amounts, no cash replay, exact balanced closing TB |
| Future receipt-lot earning | Commission expense | Employee payable | Original receipt recognition mode and approved policy retained |
| Receipt refund/reversal: unpaid part | Employee payable | Commission expense | Original earning lot and original employee/rate |
| Receipt refund/reversal: already paid part | Employee recovery asset | Commission expense | Exact new recoverable portion, no netting against other lots |
| Independently approved actual commission payout | Employee payable | Mapped EGP bank | Existing unique settlement reference and lot allocations |
| Independently approved actual commission recovery | Mapped EGP bank | Employee recovery asset | Existing recoverable lot and unique settlement reference |
| Commission approval or potential/terms-only entry | None | None | Does not create cash, expense or a second entitlement |

Source effects are immutable and queued for separate GL preparation/review/posting in per-account order; they are not automatically posted. The first opening carries already represented history; it does not replay old cash/tax entries. The existing customer opening path still prohibits nonzero commission histories on that same contract. A mixed reviewed_financial_openings package can contain independently eligible customer and employee schedules, not bypass that customer eligibility check.


## Joint original customer and employee schedules
One historical_opening journal contains the original customer AR/deferred consideration/unremitted VAT balances and exact existing employee payable/recovery balances. Original held cash and commission cost/paid cash are owner-reviewed closing TB balances, not replayed transactions. Customer original invoice/clearing/allocation provenance and employee original receipt lots share one immutable root/link. A held but unallocated original receipt remains explicitly unallocated; never fabricate an allocation or relax refund availability to make a test pass.

Future native receipt recording: no commission entry or employee GL. Posted clearing: existing bank/customer source journal plus original prospective commission accrual and one separately reviewable historical employee GL effect. Posted invoice credit: customer net/VAT treatment plus a terms-only commission ceiling event; no cash return/earning reversal assumed. Posted actual refund or principal chargeback: existing customer/bank journal plus reversal of the exact corresponding original/new commission lot. Already-paid reversal becomes recoverable employee cash; unpaid reversal reduces payable. Native payout/recovery journals remain independently prepared from existing source command effects. Original paid cash never replays; original basis/rates never silently switch to the zero-history fixed-five-percent profile.


## Zero employee closing schedule
An explicitly reviewed settled receipt-lot account adds provenance and mappings to the customer opening, with **no employee opening journal line and no zero-value control proof**. Each lot’s outstanding and recoverable cash must both be zero. Closing bank/expense balances already represent prior paid/recovered commission; never credit bank again for that history. Example: original earned/paid150 EGP, customer cash3,420, commission expense150 and closing bank3,270; employee payable/recovery both0.

Future posted earning, payout, original/new receipt return and recovery use the same source and GL entries documented above. A later return of the fully paid original lot debits recovery and credits commission expense, not a nonexistent opening payable. New earning can credit payable despite no opening employee entries. Permission checks, original rates/versions, rounding and independent review are unchanged.


## Historical customer cutover with prior financial adjustments — 8–9 December 2026

| Historical fact | Closing treatment | Forward continuity |
|---|---|---|
| Original unpaid commercial credit | Reduce closing AR, unperformed net liability and unremitted VAT; original approved source ownership | Counts against original invoice credit cap; no second issuance/tax journal |
| Original refund or full remaining receipt reversal | Reduce closing bank; consume held unallocated cash first, otherwise release exact original allocation and reopen AR | Counts against original receipt return cap; sale/VAT stay intact absent a credit |
| Original due-date approval | Preserve native current schedule and original approval/evidence, no GL source/entry | Existing schedule remains authoritative |
| Prior refunded original commission receipt | Reconcile original baseline return membership/remaining lot basis; retain gross payable/recovery closing schedule, or existing zero-lot basis | New return reverses remaining original basis once; prospective earning requires posted new clearing |

No supplier/asset, foreign-currency sale, recognized-revenue, remitted-tax, historical pricing/rate/employee recovery/offset or fully settled/advance-only customer opening is implied by this path. An original cash-only return is not automatically a commercial credit or a new provider chargeback. Opening bank remains independently owner-attested; the customer reconciliation validates subledger/tax controls, not an entire bank closing statement.


## Historical pricing and commission-rate amendment cutover — 9 December 2026

| Original history | Opening treatment | Forward treatment |
|---|---|---|
| Material approved discount before original invoice | Original issued invoice uses final negotiated price, deferred consideration and unremitted VAT; retain both original audit IDs; no credit or replay | Original invoice/source caps use the final original amount |
| Approved commission-rate revision | Retain original earned receipt lots, policy versions/terms entries or original baseline membership; opening employee balances unchanged | Current original remainder pool/basis earns only on posted actual clearing; original lots remain on original policies |
| Pricing on/after issued invoice | Blocked:requires original fiscal correction/version evidence | No silent repricing, debit/credit issuance or tax backfill |
| Unsupported/nonmaterial/incomplete/misattributed audit history | Blocked before source adoption | Never substitute sample values or synthesize approval/version history |

Example synthetic price:original quote10,260 at10% discount; approved20% discount before invoice produces gross9,120/net8,000/VAT1,120. Original cleared3,420 yields AR5,700. Opening records only closing balances; subsequent actual collection5,700 brings bank9,120/AR0, deferred8,000/VAT1,120. Rate example:original earned150 stays intact;6% prospective ceiling540 yields future pool390, not a repricing of old earned cash or a naive percentage of each gross receipt.


## Linked post-invoice reductions and prospective commission policies — 9 December 2026

| Trigger | Accounting behavior | Commission behavior |
| --- | --- | --- |
| Price-reduction request/review | Request then ordinary linked credit draft/journal; no posted balance until existing journal approval/post | No automatic commission payment or refund |
| Posted price credit | Existing net/VAT correction and customer control entries; original invoice retained | Only original unearned budget changes; earned lots preserved |
| Future policy approval | No GL posting or cash transaction | Append native terms; preserve earned, approved, paid and original mappings |
| New cleared cash | Existing explicit clearing and allocation | Frozen future pool divided by remaining eligible cash; final receipt absorbs rounding remainder |
| Original receipt chargeback/refund | Existing separately reviewed return controls | Reverse original lot/version, never reprice old cash at the new rate |
| Payout / recovery | Existing independent native commands plus explicit GL booking | Original allocation/FIFO and recovery continuity retained |

Unposted linked credits can be voided only through the existing independently approved pending-source amendment workflow, which cancels the linked price request. Posted credits are never deleted or silently reversed. A new financial correction requires its own reviewed source. Whole-sale cancellation remains the existing full-credit workflow; this new targeted price form requires positive reduced consideration.


## Supplementary debit consideration — 9 December 2026

| Event | Debit | Credit | Recognition/continuity |
| --- | --- | --- | --- |
| Supplementary source preparation/issue | None posted | None posted | Immutable agreement, original invoice link and effective same-rate VAT; independent owner issues a bound journal draft |
| Supplementary debit journal post | Customer receivable: added gross | Original deferred consideration: added net; VAT payable: added VAT | Enlarges source consideration only; no bank movement, revenue performance or commission accrual |
| Separately approved future policy | No GL | No GL | Enlarged net less credits sets reviewed ceiling; original earned entitlement is subtracted to freeze the future-only pool |
| Later original/supplementary clearing and allocation | Existing bank/customer advance controls | Existing customer advance/AR controls | Existing native pending receipt, actual clearing and allocation remain distinct; only clearing earns the reviewed future pool |
| Original receipt return | Existing explicit chargeback/refund controls | Original bank/control source | Reverses the original receipt lot/rate, never reprices historical cash |

Multiple posted supplements accumulate only once through their bound posted journals. A separately reviewed credit can reduce the combined same-rate invoice consideration, with existing cumulative net/VAT rounding and original allocation-release rules. Unposted supplementary documents can be independently voided and replaced; originals remain. Posted sources cannot be voided or manually reversed through a generic journal.


## Purchasing, supplier settlement and budget sources — 9 December 2026

| Source | Debit | Credit | Boundary |
| --- | --- | --- | --- |
| Supplier/request/quotation/PO/acceptance/cancellation/discrepancy/budget approval | No GL | No GL | Retained independent review; accepted quantity is not an invoice/payment |
| Supplier invoice | Reviewed expense/prepayment/asset/consumable account; approved recoverable input VAT separately | Supplier AP | Original accepted item quantities/prices or separate approved discrepancy; recoverability explicitly reviewed |
| Supplier advance | Supplier advance control | Actual bank/cash | Unique independently evidenced execution, no expense |
| Advance allocation | Supplier AP | Original supplier advance | Same supplier/event, bounded original posted capacities; no cash/second expense |
| Supplier payment | Supplier AP | Actual bank/cash | Remaining invoice after approved reservations; no second expense |
| Supplier credit | Unpaid AP first, excess supplier advance | Original cost/input VAT | Original tax treatment; bounded per-original-cost-line reversal; no invented refund |
| Executed supplier refund | Actual bank/cash | Original advance/paid-credit | Separate actual return reference, no automatic revenue |
| Direct paid expense | Expense and eligible input VAT | Actual bank/cash | Distinct from AP invoice; one supplier invoice/execution identity |
| Refundable deposit | Supplier deposit asset | Actual bank/cash | Never rent expense on payment |
| Actual deposit return | Actual bank/cash | Original deposit asset | Separate execution reference |
| Approved deposit retention | Reviewed expense | Original deposit asset | Only retained amount is cost |

Shared 2,000,000 budget / 600,000 allocation leaves 1,400,000 unallocated and creates zero GL. These figures are synthetic acceptance inputs, not operational obligations. An original 150,000 PO with 50,000 posted invoice leaves 100,000 open commitment; actual plus commitment remains 150,000. Approved overruns remain visible, never silently capped.


Reviewed additional line forecasts are nonposting planning values. Synthetic current actual100,000 + open commitment0 + additional forecast12,500 = EAC112,500, against allocated200,000 leaves variance87,500. Another isolated test includes all three components: actual50,000 + commitment100,000 + additional25,000 =175,000, variance25,000. The additional estimate must exclude costs already actual/committed; negative values are rejected rather than masking overruns.


## Salary versus commission cash — 9 December 2026

| Source | Debit | Credit | Existing authority |
| --- | --- | --- | --- |
| Employee mapping / salary contract approval | None | None | Reviewed sidecar, original HR salary unchanged |
| Monthly salary run | Salary expense: base + explicit earnings | Salary payable: net; withholding liability: reviewed deductions | One entity/employee/month; no estimated/statutory rate invented |
| Actual partial salary payment | Salary payable | Separately evidenced salary bank leg | Bounded original net, independent source and journal approval |
| Existing commission payout/recovery included in statement | No payroll GL | No payroll GL | Original approved action, receipt lots and original posted GL only |

Synthetic native cycle: salary base1,000 + earnings100 - withholding50 = net1,050, paid600 +450. Existing already posted commission payout100 is shown separately. Final salary cost1,100, salary payable0, withholding payable50; original commission cost150 and remaining commission payable50 unchanged. Initial original bank1,000 less original commission100 less salary1,050 gives-150 (zero-funding synthetic test context, not an operational liquidity statement).

Permanent bank-transfer reference claims serialize native EGP bank commissions versus salary sources, including concurrent requests. Rejected commands retain reference evidence; no implicit retry under a new identity. Cash/card/cheque and other native currency behavior is preserved. Statement inclusion never establishes money movement or earns commission; only original independently reviewed actual cash and its GL can be included.


## Payroll corrections and returned salary payments — 10 December 2026

| Source | Debit | Credit | Authority |
|---|---|---|---|
| Salary correction | Positive salary-expense delta and negative liability deltas | Negative salary-expense delta and positive salary/withholding liability deltas | Complete reviewed target minus current posted revision; balanced delta only |
| Actual salary return | Original bank | Original salary payable | Actual returned amount bounded by original posted payment less earlier returns |
| Void unposted source | None | None | Independent approval; original source/journal retained voided |
| Replacement after void | Existing salary/correction/return posting rules | Existing corresponding accounts | Original bank claim retained through unique linked alias |

Returns never reduce salary expense or native commissions. Corrections cannot alter employee, month, contract or commission actions. Posted original sources remain immutable.


## Historical salary enrollment — 10 December 2026

| Event | Debit | Credit | No replay |
|---|---|---|---|
| Reviewed historical unpaid salary enrollment | Original dedicated salary opening liability | Employee salary payable | Prior salary expense, withholding, paid cash and commissions remain untouched |
| Actual later salary payment | Employee salary payable | Existing bank | Only the remaining enrolled unpaid amount, using original payment controls |

Month authority and opening-line capacity are claimed at independent source approval. Original opening evidence is revalidated before posting. Zero/negative unpaid and mixed opening histories are rejected pending separately reviewed continuity.


## Zero-closing historical salary — 10 December 2026

Independently approved historical_zero: **no debit, no credit, no journal/outbox**. Retain the actual posted opening and employee/month schedule evidence; claim the month once. Prior gross/deductions/paid salary are nonposting facts. Exact zero payable and zero recoverable are checked separately; no overpayment netting. Do not fabricate a zero employee-control line or recreate commission/cash evidence.


## Bank reconciliation — 10 December 2026

Import, match, release, independent approval and retained revision are **nonposting**: no debit/credit/journal/cash/commission effect. Exact existing posted bank lines and outbox evidence are referenced. A signed overdraft closing is statement evidence, not an inferred borrowing reclassification. Missing bank movements must originate in their existing reviewed source workflow, never a reconciliation balancing plug.


## Revenue recognition, accruals and prepayments — 10 December 2026

| Source | Debit | Credit | Authority / exclusion |
|---|---|---|---|
| Performed revenue | Original enrolled deferred customer liability | Approved noncontrol income | Evidenced completed performance, remaining net issued consideration; no VAT, AR, cash or commission repost |
| Revenue reversal | Original income | Original deferred liability | Remaining original posted recognition; no cash refund |
| Uninvoiced expense accrual | Approved expense | Noncontrol accrued liability | Completed service and unique obligation; no inferred VAT or AP |
| Actual-invoice accrual clearing / estimate cancellation | Original accrued liability | Original accrued expense | Whole original estimate; actual posted invoice remains actual cost/AP authority |
| Original invoice prepayment | Prepaid noncontrol asset | Original invoice expense and cost center | Original positive expense debit, no already credited invoice; no AP/cash/VAT repost |
| Elapsed daily amortization | Original expense and cost center | Original prepaid asset | Cumulative HALF_UP target minus prior recognized expense; final day exhausts pennies |
| Deferral closure | Original expense and cost center | Original prepaid asset | Remaining deferral only, zero balance retains a decision without a zero journal; supplier credit then follows original workflow |
| Unposted source void | None | None | Independent retained void releases economic claim; posted sources cannot be erased |


## Historical deferred revenue and staged settlements — 10 December 2026

Historical recognition: Dr original deferred customer consideration / Cr approved income, limited to original issued net plus approved supplements less credits and previous recognition. Unallocated historical advances remain deferred; AR, tax, original cash, allocations and commissions are not posted again. Only performance dated on/after the original cutover is supported by the existing unperformed opening.

Partial accrual clearing: Dr original accrued liability / Cr original expense for the reviewed estimate portion only. Actual supplier invoice cost/AP/VAT remain independently authoritative, so variances are preserved. Example: estimate100, actual invoices70+45, clear60+40 => final actual expense/AP115 and accrued0. After first60 while both actual invoices are present, expense155 includes the remaining estimated40; readiness remains open. Explicit cancellation releases only the stated remaining estimate portion and never creates a supplier payment/refund.


## Shared actual-invoice accrual allocation — 10 December 2026

Two completed-service estimates60+40, one original posted supplier invoice115, actual cost portions70+45: the existing invoice alone books actual expense/AP115. Shared settlement1 reverses original estimated60 and attributes actual invoice70, leaving unallocated invoice45; shared settlement2 reverses original estimated40 and attributes45. Final expense/AP115, accrued0. Actual allocation amounts are evidence, never extra GL expense/AP/cash. Total active attributed invoice cost cannot exceed original matching expense debits (excluding VAT/control accounts), while total cleared estimate cannot exceed each original accrual. Finance owner attests which actual cost portion corresponds to each obligation; estimate-to-actual variance remains in the original actual expense.
