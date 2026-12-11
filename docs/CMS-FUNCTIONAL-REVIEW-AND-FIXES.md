# CMS functional review and fixes — 4 December 2026

## Scope and evidence

The existing React editors, Laravel signed delegation gateway, separate databases, public components and employee session system are retained. No migration, account change, business-data cleanup or unrelated feature activation is included. The only dependency correction is the required Website Laravel security release described below; all other locked packages and frontend dependencies are unchanged.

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
- Website full PHP after the security correction: **99/99 passed, 678 assertions**, plus the new exponent regression **1/1 passed, 12 assertions**. The latter checks oversized positive/negative exponents for five numeric rules and normal inputs; no unbounded allocation is attempted.
- Paired real HTTP/Chrome acceptance after the security correction: **31/31 browser checks passed**, **1 PHP test / 57 assertions**. Nine additional ERP CMS gateway tests also passed. Public PNG/WebP and favicon refreshes, actual Design and bilingual Content editor saves, settings/photos/translation/package/partner/location bindings, blog publication/unpublication, missing-image fallback and restricted-role controls were exercised.
- Both isolated production builds, TypeScript checks and all 38 ERP sidebar destinations passed. Desktop, footer and mobile screenshots were inspected; uploaded logos retain their color and keep the language/menu controls usable.

Browser checks wait for actual CMS URL assignment and image decoding. An earlier failure sampled the initial fallback before asynchronous settings loaded; the corrected test requires both header and footer images. That test timing issue is not reported as an application defect.

## Security and preservation

Gateway HMAC body/actor/event/action binding, nonce replay prevention, sessions, CSRF, server-side permissions, optimistic versions, media MIME/dimension/size limits and referenced-file deletion protection are retained. New tests exercise reader, content editor, branding editor, upload-only and unprivileged staff. Existing financial/CRM/B2B/attendance tables are not written by the paired CMS fixture; it asserts their empty synthetic baseline afterward. No operational table reset, broad restoration, migration or seed is performed.

After the owner's explicit publication approval, active releases are ERP `erp-ec1cadb-cms` (source `ec1cadb526b0e7757a5e81580a912ce8f4a93b41`) and Website `website-d2eefba-cms` (source `d2eefba436ecbe0e275d190d50fe9fdbad7a2a58`). All four ERP `/ERP/` source patches and the effective Website branding-request credential patch, shared keys/storage, private-path rules and current login behavior were preserved. External QR remains disabled; document-upload/scanner configuration was not changed.

## Release history and deployed acceptance

Website CMS/layout corrections were first pushed at `3c79736a8f589e9da53e0fd5a0cfbacfdbd6c213`. Its [CI run 47327653685](https://github.com/Omar-Fouad-Organization/Premium-website/actions/runs/47327653685) passed frontend tests, TypeScript, build and JavaScript audits, but PHP stopped at `composer audit --locked`, before PHPUnit. It reported high-severity `PKSA-7567-ypy7-f3yn` / `CVE-2026-142610` on Laravel 13.43.0. The [reviewed Laravel advisory](https://github.com/advisories/GHSA-c25c-x5r7-2v5m), added to the advisory database on 4 December, identifies 13.44.1 as the fixed 13.x boundary for numeric validation resource exhaustion.

The compatible correction updates **only** the Website `laravel/framework` lock entry from 13.43.0 to **13.44.1**. Composer verified every other runtime/development package and the root content hash unchanged; no scripts or installation were run during lock resolution. Installation/testing first occurred in isolation; the authorized server candidate later installed the same lock without migration or seed commands. Composer audits reported no vulnerability advisories locally, in CI and on the server candidates. No security gate or advisory was suppressed. `CmsGatewayTest.php` adds safe bounded extreme-exponent and normal-number regression coverage. ERP already locks fixed Laravel 12.74.0 and needs no framework change. Final commit/CI identities are recorded below.

The security-corrected Website commit is `d2eefba436ecbe0e275d190d50fe9fdbad7a2a58`. ERP's first CMS [CI run 47328114885](https://github.com/Omar-Fouad-Organization/Space-Crm-erp-system-NEW/actions/runs/47328114885), code `9a0080f31165f567102497fd51e8cdcbb2749914`, passed both jobs. CI's paired fixture performs actual signed HTTP; it does not claim Chrome coverage, which is separately local.

### Final code CI — both successful

| Application / exact tested code | Actual final result |
|---|---|
| ERP `ec1cadb526b0e7757a5e81580a912ce8f4a93b41` — [run 47329637717](https://github.com/Omar-Fouad-Organization/Space-Crm-erp-system-NEW/actions/runs/47329637717) | Both jobs passed: 280 PHP tests, 3516 assertions; 46 frontend tests; all 38 sidebar routes; TypeScript; production build; PHP/JS dependency audits. Companion pinned to the final Website security commit. |
| Website `d2eefba436ecbe0e275d190d50fe9fdbad7a2a58` — [run 47329526172](https://github.com/Omar-Fouad-Organization/Premium-website/actions/runs/47329526172) | Both jobs passed: 100 PHP tests, 690 assertions; 28 frontend tests; TypeScript; production build; PHP/JS dependency audits. |

This results-only report follow-up changes no application, test, dependency or workflow file and skips redundant CI. Both PRs remain Draft/unmerged. Isolated browser acceptance remains 31/31 checks on the security-corrected paired runtime. Original headers, footers and global design files are unchanged; only the uploaded-logo component's responsive containment changed.

### Authorized server publication — verified 4 December 2026

The owner approved the proposed publication and scoped temporary logo/favicon test with “انشر”. Both applications were published through the existing versioned publisher at approximately **12:30 UTC / 14:30 Cairo**. Original active source files and server patches were checked against canonical manifests before preparing separate candidate directories. Publisher schema-inventory checks passed; **no migrations, reset, truncate, seed, account edits or broad restoration were executed**. Public entry files match the reviewed compiled artifacts. Server runtimes verified Laravel 12.74.0 and 13.44.1.

**Actual deployed-origin browser acceptance passed:**

- Existing credentials were verified offline against the current active user/hash/MFA state before each normal login. There were **zero failed login attempts**, no credential guessing, resets or removal of protection.
- The actual ERP Logo editor uploaded two new synthetic PNGs (400×100 logo and 32×32 favicon), verified public availability, saved and read back the versioned values.
- Public header and footer rendered the new logo after normal refresh; favicon used the confirmed URL and PNG MIME. Direct image reads returned 200. Mobile hit testing verified that the uploaded logo no longer covers the language control. ERP dark preview preserved image colors.
- Both original setting records were restored using the last confirmed optimistic versions, including original values/IDs/category/type/descriptions. Public images and favicon then rendered their original URLs again. Original assets were never deleted or replaced.
- The two new unreferenced test assets were deleted through the existing authenticated, permission-checked and reference-checked CMS service. Exact original storage inventory/hash comparison passed afterward.
- **All 13 deployed CMS sections** completed actual read requests with HTTP 200 and no destructive alerts or page exceptions. Location's two original instructional alerts are informational, not failures. Other live content editors were read-only; their save/publication coverage remains the synthetic isolated acceptance described above.

The first combined browser harness stopped after the successful write/restore cycle because its generic heading selector also matched the sidebar heading. A subsequent read-only harness incorrectly counted Location's two existing help alerts as errors. These test selectors were corrected; the final scoped read-only check passed all 13 sections. Neither issue was an application defect, and neither caused a repeated branding mutation or failed login.

**Final preservation at 12:37 UTC / 14:37 Cairo:** table inventory/columns and business-record hashes match the pre-publication baseline; original assets, application keys, private configuration, access files and existing audit history match. Expected exceptions are normal owner `remember_token` rotation during login/logout, the two restored branding rows' `updated_at` timestamps, runtime session/nonce/cache/queue activity, and append-only successful CMS audit events (100 per application at that check). No CRM/finance/B2B/registration record changes were found. All three `stage12-*` services are RUNNING. Website, `/ERP/` and `horizonooh.com` return **HTTPS 200**; unauthenticated ERP attendance remains **401**, with external QR unavailable.

Fresh authenticated encrypted database/configuration/private-asset backups were created before and after publication in `/home/horizon/deploy-backups/cms-release-20261204T122836Z/{erp,website}` and `cms-release-post-20261204T123726Z/{erp,website}`. Encrypted hashes and authenticated decryption were verified, with keys retained separately. This is backup-integrity verification, not a claim that these new snapshots were imported/restored into a database.

Both previous releases and both sets of public entry files remain available for code fallback under the private release directory; old hashed public assets were retained. Never restore an entire database to undo a CMS edit. Prefer an HTML/frontend fallback retaining the fixed backend when appropriate: the old Website backend contains Laravel 13.43.0 and a full backend rollback would reintroduce the documented advisory. Keep both PRs Draft/unmerged. No commercial launch or unrelated feature activation occurred. There are no remaining CMS release blockers from this verification; future content edits remain subject to normal staff permissions.
