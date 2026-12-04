# CMS functional review and fixes — 4 December 2026

## Scope and evidence

The existing React editors, Laravel signed delegation gateway, separate databases, public components and employee session system are retained. No migration, account change, dependency upgrade, business-data cleanup or unrelated feature activation is included.

**Verified on the deployed origin, read-only:** all 13 ERP Website Management sections loaded with HTTP 200 and no page errors: Overview, Logo, Design, Photos, Content, Settings, SEO, Packages, FAQs, Language, Blogs, Partners and Location. The saved original logo decoded as a 1024×1024 WebP; `/favicon.ico` returned 200 and decoded. The latter historical file contains PNG bytes despite its filename; it was retained, not rewritten. Successful loading alone does not prove editing works.

**Verified in isolation:** real Laravel servers, independent application keys and session cookies, disposable loopback MySQL databases `space_crm_test` and `green_life_expo_test`, actual ERP session/CSRF login, signed gateway requests, real uploads and public API/image reads. Chrome runs against both actual built applications through a local path-mount proxy. Only synthetic records/accounts/images are used. PHP test suites run sequentially, never concurrently against a shared database.

## Confirmed defects and corrections

| Section / reproduction | Root cause | Correction / exact paths |
|---|---|---|
| Save receives an empty/malformed confirmation, or the connection fails after dispatch | ERP client could report success without a confirmed record or permit blind replay | `src/cms/client.ts`: require one versioned record; block further writes after uncertain outcomes until reload; validate upload URL. Regression cases in `scripts/cms-ui.test.mjs` failed before the correction. |
| Upload-only staff opens Logo; upload and setting save need different authorities | Combined operation did not check the entire permission chain before upload | `src/cms/editors/Logo.tsx`: require media upload plus the relevant branding create/edit and publish authority; server permissions remain unchanged. Show actual stages, test public image decoding, save, then fresh readback before success. Preserve existing metadata and old preview on failure. |
| A colored logo is viewed in the dark ERP preview | CSS brightness/inversion changed arbitrary image colors | Same Logo editor: remove that filter; retain the original cards, inputs and preview areas. |
| HSL color contains legitimate repeated whitespace | Preview parser split on a single space and generated invalid values | `src/cms/editors/Design.tsx`: bounded HSL parsing and existing HEX support; no global style changes. |
| PNG/WebP replaces favicon | Public link retained its original ICO MIME declaration | Website `src/components/FaviconLoader.tsx`, `src/lib/brandAssets.ts`: MIME follows the saved asset; retain the real fallback. |
| Saved homepage SEO is changed | Homepage's hardcoded `usePageSEO` props overwrote CMS values | Website `src/pages/PremiumIndex.tsx`: consume the existing SEO context, including OG, Twitter and canonical fields. No visible layout changes. |
| Saved logo points to a missing image, or an uploaded filename resembles the bundled sprite | No image-error recovery; substring-based sprite detection | Website `src/components/BrandLogo.tsx`, `src/lib/brandAssets.ts`: use the genuine bundled fallback; crop only the exact bundled sprite path. Original header/footer classes and layout are unchanged. |
| Horizontal uploaded logo covers the mobile language control | Image fits the viewport but overlaps a neighboring control | Website `src/components/BrandLogo.tsx`: constrain uploaded images on small screens; bundled sprite unchanged. Chrome hit testing reproduced `IMG` intercepting the language button; after correction the button receives clicks and the rectangles no longer overlap. |

No evidence supported replacing the upload backend, adding another CMS, changing header layout, disabling caching, or rebuilding storage. Existing UUID asset names already invalidate changed uploads safely. The real Laravel `/storage/` route serves validated assets without requiring a filesystem symlink.

## CMS binding matrix

| Editor | Actual fields and active consumer | Verification / limitations |
|---|---|---|
| Overview | Signed resource summaries | Live read only; no save operation. |
| Logo | `logo_url` → `PremiumHeader`, `PremiumFooter` / `BrandLogo`; `favicon_url` → `FaviconLoader` | Actual UI upload, storage bytes, versioned save, readback, normal refresh, PNG/WebP rendering; desktop/mobile and missing-image fallback. Backend also tests true ICO. |
| Design | `color_primary` and existing color keys → opted-in `PublicCmsBranding` | HSL preview and HEX save/public CSS variable; invalid CSS rejected. Binding enabled only in the synthetic environment, not toggled on the server. |
| Photos | `photo_url`, `photo_alt`, `page_location`, `section_name`, active/order → `usePhotos`; home hero/features, about hero, exhibitors hero/gallery | Synthetic active home hero and alt rendered. Other editor slots without active consumers remain stored/inactive; no new decorative sections added. |
| Content | `page_name`, `section_name`, `content_key`, EN/AR values → `usePageContent`; existing Premium pages | Home `hero_title` saved from the actual bilingual editor and reloaded, then rendered EN/AR/RTL. Qualified-key contract retained. Existing setting-level hero overrides retain precedence. |
| Settings | Existing `hero_*` settings, including `hero_cta_secondary` → `PremiumIndex`; contact settings → contact/footer | Synthetic secondary CTA rendered. Internal/allowlisted server values remain private. Not every stored setting is an active public binding. |
| SEO | `meta_*`, `og_*`, `twitter_*`, `canonical_url` and language fallbacks → `SEOContext` / homepage | Synthetic saved homepage title rendered. Blog-specific metadata remains separate. |
| Packages | Active sponsor name, price, features, order/popular → `PremiumSponsors` | Synthetic sponsor card rendered. Exhibitor package records have no confirmed active public consumer; retained without inventing one. |
| FAQs | Question, answer, category, order, active | Signed CRUD and exact-field readback; no active Premium public FAQ consumer found. Stored/inactive, not presented as a working public page. |
| Language | Translation key, English/Arabic text → `LanguageContext` | Synthetic navigation translation rendered; language switch and RTL verified. |
| Blogs | Existing bilingual title/body/excerpt, cover, slug, publication fields → `PremiumBlog`, `BlogDetail` | Draft hidden, publish rendered in listing, unpublish removed public visibility; sanitizer/publication tests retained. |
| Partners | Name/Arabic name, logo, URL, active/order → `PremiumFooter` | Synthetic partner image rendered. Name is image alt/link labeling, not promised visible text. |
| Location | Address, contact and existing map/location settings → `PremiumContact`, footer | Synthetic contact address rendered; map projection tests retained. No event-date or attendance figures rewritten. |

All resource families are also covered by the Website's signed-gateway field/UUID round-trip tests. This does **not** mean every field/dialog received a live write test. Shared `logo_url`/`favicon_url` are active; legacy `*_ar` logo fields and unused labels are not advertised as active bindings.

## Test results

- ERP frontend: **46/46 passed**, including preservation and uncertain-save regressions.
- Website frontend: **28/28 passed**, including branding helper and original design preservation checks.
- Website focused CMS PHP: **26/26 passed, 205 assertions**, including true WebP/ICO, excessive size/dimensions, nonexistent assets and referenced-file deletion protection.
- Final paired browser/PHP and full Website results: pending final execution below.
- Both isolated production builds passed; final TypeScript checks and GitHub CI are recorded below when complete.

Browser checks wait for actual CMS URL assignment and image decoding. An earlier failure sampled the initial fallback before asynchronous settings loaded; the corrected test requires both header and footer images. That test timing issue is not reported as an application defect.

## Security and preservation

Gateway HMAC body/actor/event/action binding, nonce replay prevention, sessions, CSRF, server-side permissions, optimistic versions, media MIME/dimension/size limits and referenced-file deletion protection are retained. New tests exercise reader, content editor, branding editor, upload-only and unprivileged staff. Existing financial/CRM/B2B/attendance tables are not written by the paired CMS fixture; it asserts their empty synthetic baseline afterward. No operational table reset, broad restoration, migration or seed is performed.

The active server releases remain ERP `erp-fd50bcf-phase14` (source `fd50bcf983534f1e170d636208eff8d07c221403`) and Website `website-d05dc4b-phase13` (source `d05dc4b54f2fa3098a7f83f0a86252782c42347d`) until separately authorized publication. Preserve all ERP `/ERP/` source patches and the effective Website branding-request credential patch, shared keys/storage, private-path rules and current login behavior. External QR and unapproved document uploads remain disabled.

## Release boundary / remaining acceptance

Website CMS code is pushed at `3c79736a8f589e9da53e0fd5a0cfbacfdbd6c213`. The first CMS CI [run 47326701813](https://github.com/Omar-Fouad-Organization/Premium-website/actions/runs/47326701813) passed frontend tests, TypeScript, build and JavaScript audits, but its PHP job stopped at `composer audit --locked`, before executing PHPUnit. It reports high-severity `PKSA-7567-ypy7-f3yn` / `CVE-2026-142610` on locked Laravel 13.43.0 (numeric validation resource exhaustion; reported 4 December 2026; audit identifies 13.44.1 as the fixed 13.x boundary). This pre-existing dependency is unchanged by the CMS patch. Do not ignore the advisory or call CI green. A separately reviewed minimal security dependency correction is required before release; final-code CI results will be recorded below.

No CMS corrections have yet been deployed. The task prompt §14 requires explicit approval for the exact scope of any deployed-origin write test. Thus live replacement-logo/favicon acceptance is **blocked on that approval**, not passed based on localhost results. A proposed reversible test must capture current versions/values/assets, upload only new synthetic assets, temporarily update only `logo_url`/`favicon_url`, verify public desktop/mobile rendering, and restore the exact captured values using current versions. Remove only newly uploaded unreferenced test files, never original assets. Abort restoration on an intervening edit; never restore the whole database.

For an authorized code release, use the existing versioned publisher, retain the previous release and entry files, verify backup integrity, unchanged database identities/keys and required deployment patches. No schema change is required. Roll back application entry points/assets by version; retain all existing CMS/business records. Keep both PRs Draft and unmerged; no commercial launch.
