# Execution Stage 1 — invoices, exhibitor readiness and recovery

## Verified starting point

- ERP PR #6 HEAD: `7cf643e352d6946942ba7a281326be86d60e17f6`; active CMS release `erp-ec1cadb-cms`, application source `ec1cadb526b0e7757a5e81580a912ce8f4a93b41`.
- Website PR #4 and active Website application source: `d2eefba436ecbe0e275d190d50fe9fdbad7a2a58`, release `website-d2eefba-cms`. Both PRs were open Drafts. Website source/dependencies are unchanged by Stage 1.
- Verified SSH as Horizon before editing. Existing owner is active `super_admin`; credentials, MFA, roles and permissions were not edited.

## Readiness: actual diagnosis and correction

The current live missing-tab report **could not be reproduced as a permission or activation failure**. Actual private configuration and Laravel runtime both had granular authorization, B2B and exhibitor readiness enabled. Configuration was not cached. The owner's `b2b.readiness.view` decision was protected/allowed, and event access was allowed. In a fresh normal session, the existing tab was visible, readiness returned **HTTP 200**, and the Add requirement control was present. The requirement editor is an **inline form**, not a dialog.

The verified navigation gap was that Operational readiness had no direct entry on exhibition cards; the existing path was the exhibition's menu → View Details → conditional tab below the overview content. Stage 1 adds a permission-gated visible action on each exhibition card and a persistent deep link that selects and reveals the existing tab. Original layouts/classes remain intact. No general B2B, on-site, portal, document or scanning flag was enabled or changed. Historical browser/session state cannot be verified and is not presented as a proven cause.

- Exhibition list: `https://greenlife-expo.com/ERP/#/expos`.
- Existing CMS-bound event's readiness: `https://greenlife-expo.com/ERP/#/expos/1?tab=readiness`.
- The only current event is still named **SYNTHETIC B2B event** in the demo records. This was reported as stored, not renamed or represented as a confirmed Green Life business record. Existing two requirements and three eligible records were retained.
- Existing sold-booth/closed-won eligibility, exhibition/record access, separate review/handover permissions and scanner-backed document completion remain enforced by the original backend.

## Invoices: existing authority, newly accessible workspace

The `invoices` CRM resource and `/api/records/invoices` endpoints already existed; the Sidebar, page permission map and router had no invoice destination. The new **Financial → Invoices** workspace uses those same records and financial projections.

- List: `https://greenlife-expo.com/ERP/#/invoices`; detail: `#/invoices/{id}`.
- Search, status/currency/exhibition filters, authorized linked client/deal/exhibition, reference, due date, deal amount/currency, net paid, approved credits, outstanding balance and current financial status are displayed. Filters apply to all authorized loaded pages, not just one page.
- Creation uses only existing invoice fields and a permitted existing deal. Amount/currency/payment status cannot be entered as a parallel financial authority. Duplicate references and deletion restrictions remain enforced server-side.
- The existing deal projection supplies client/exhibition links only when those related records are visible. A synthetic regression reproduced stale legacy JSON attributes bypassing relation redaction; the invoice projection now discards these cached link attributes before deriving permitted links.
- Approved refunds/reversals and credits continue to use `WorkflowService`/`FinancialSnapshot`; no financial formulas, receipt, payment, commission, tax or payment engines were replaced. No printable tax invoice or Egyptian tax-authority integration is claimed.

## Exact impact map

| Paths | Purpose |
|---|---|
| `src/pages/Invoices.tsx` | Native ERP invoice list, filters, detail and creation dialog. |
| `src/App.tsx`, `src/components/layout/Sidebar.tsx`, `src/auth/access.ts`, `src/contexts/AuthContext.tsx` | Invoice route/navigation and existing action permission integration. |
| `backend/app/Services/CrmService.php` | Authorized derived invoice relation links/credits; discard stale legacy link attributes. Existing financial calculations retained. |
| `src/pages/Expos.tsx`, `src/pages/ExpoDetail.tsx` | Visible readiness entry and scoped tab deep link. |
| `scripts/stage1-navigation.test.mjs`, `scripts/preserved-erp-source.mjs`, `scripts/verify-navigation.mjs` | Navigation/route guards and explicit preservation checks for the limited exhibition navigation additions. |
| `backend/tests/Feature/InvoiceWorkspaceTest.php` | Authoritative amounts, reviewed adjustments, duplicate/deletion rules, cross-event access and related-field redaction. |
| `backend/tests/Feature/Stage1FunctionalHttpTest.php`, `backend/tests/Support/stage1-browser.cjs` | Actual isolated sessions/API checks and optional real built-UI acceptance with synthetic fixtures. |
| `.github/workflows/erp-tests.yml` | Include focused frontend regressions in existing disposable MySQL CI. |

No migration, framework/frontend dependency upgrade or Website code change is required.

## Backups and independent recovery — actual results

Paired fresh encrypted backups were created in `/home/horizon/deploy-backups/stage1-release-20261204T125758Z/{erp,website}`. Database dumps, private assets and private configuration were authenticated/decrypted using separately retained keys; credentials and keys were not printed or embedded in frontend code.

The database and asset backups were independently restored **off the server** into newly created, uniquely named local MySQL schemas at verified loopback port 33198:

| Backup | Fresh isolated target | Actual verification |
|---|---|---|
| ERP | `stage1_erp_restore_mx8zs68b` | 90 schema tables restored; 78 business tables / 208 rows matched original hashes; 4 private files restored and matched. |
| Website | `stage1_website_restore_mx8zsbxs` | 36 schema tables restored; 20 business tables / 222 rows matched original hashes; 6 private files restored and matched. |

No existing operational or populated recovery database was reset, imported into or modified. Audit tables were restored from the dumps but excluded from comparison to concurrently appended read audits. Private configuration authenticity was verified on the server; service keys remained there. This proves the tested SQL/assets restoration and configuration-backup integrity, not a full infrastructure disaster-recovery certification.

**Offsite blocker:** no approved Green Life external destination, account-level rclone/AWS credentials/configuration or Green Life offsite configuration was found; rclone/restic/borg/aws tooling was absent. A storage bucket/repository/endpoint and path, retention policy, approved Green Life scope and least-privilege write/read/restore credentials are needed for an ongoing encrypted offsite schedule. No other site's destination was reused, service purchased, or offsite/disaster recovery falsely certified. This does not block the reversible staging code release.

## Acceptance and release evidence

Focused invoice API tests: **2 passed / 35 assertions**, including a genuine independently reviewed refund/credit cycle. Final relevant PHP regression: **84 passed / 1437 assertions** (CRM, accounting workflows, granular permissions, readiness, document verification and invoice tests). Frontend regressions: **48 passed**; all **39** Sidebar destinations resolve. TypeScript and the `/ERP/` production build passed with the four existing deployment patches. Final isolated actual HTTP/Chrome acceptance passed **8 checks / 15 PHP assertions**: invoice empty state/create/detail/filter, desktop/mobile, readiness empty state/editor/review/separate handover, and restricted employee controls. The deep link selected/revealed the permitted tab; the mobile readiness tab was in bounds with no horizontal document scroll. Screenshots were visually inspected after the original sidebar's resize transition completed. Independent paired recovery passed as above.

Final browser, relevant regression, CI, deployed commit, live screenshots/checks and preservation results are recorded here after completion. No live invoice or readiness requirement is created for acceptance; all mutation scenarios are confined to disposable synthetic fixtures. Existing owner credentials and operational records must remain unchanged. Both PRs remain Draft/unmerged; no commercial launch or unrelated activation.
