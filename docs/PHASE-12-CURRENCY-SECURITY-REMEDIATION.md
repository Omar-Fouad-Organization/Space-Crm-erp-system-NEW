# Phase 12: booth currency and security dependency verification

Date: 2026-12-02. Scope: owner-authorized protected staging remediation, not commercial activation.

## Change boundaries

The booth overview now uses the existing moneyGroups/totalsLabel helpers with total_price. Each recorded currency is totaled independently with cent rounding. Missing or permission-redacted monetary fields remain unavailable; an empty collection has no invented revenue. No currency conversion, pricing, reservation, commission, receipt, finance, API or database rule changed. Original component classes and layout remain covered by source-preservation checks.

Five locked PHP dependencies changed per application: Laravel 12.70.2 to 12.71.0 in ERP and 13.39.0 to 13.40.0 in website; affected Symfony components advance to 7.4.24 and 8.1.12 respectively. Composer manifests and framework majors are unchanged. npm overrides resolve cross-spawn 7.1.0 and affected minimatch 11.0.8; no frontend framework upgrade. Both lockfiles are retained for reproducible installs.

Fresh audits on both privately built server candidates report zero Composer advisories and zero full/runtime npm vulnerabilities. Audits are time-specific, not a guarantee against undisclosed vulnerabilities. Existing Vite chunk-size and mixed import warnings are non-security build notices; no unrelated bundle refactor was made.

## Validation environment and evidence

Local synthetic tests use a fresh loopback-only MySQL 8.4.13 instance at port 33197 and freshly generated credentials. ERP uses space_crm_test; website uses green_life_expo_test. Existing test boundary guards remain enforced. No operational or populated recovery database is used. Full suites execute sequentially, without parallel destructive suites sharing a database. Relaxed flush durability applies only to this disposable local test instance for Windows test performance; deployed database configuration is unchanged.

Frontend: ERP 43/43, website 25/25, ERP navigation 38/38, both TypeScript checks and production builds passed. Mixed EGP/USD totals, fractional rounding, unavailable/redacted amounts, empty results, and original class preservation are covered. Final backend results: ERP 253 passed / 3190 assertions; website 92 passed / 595 assertions; no errors, failures or skips. These are actual local results, not GitHub Actions.

Evidence: outputs/security-validation/{frontend,backend}-results.json, per-check logs and JUnit storage/security-tests.xml; outputs/security-release-manifest.json and exact source patches. Candidate builds preserve the previous /ERP base-path and website Basic-auth CMS branding corrections. Publisher schema/configuration/storage/mount checks pass without migrations.

## Safe release and rollback

Candidates erp-d09881f-security3 and website-c4a21d1-security1 derive from the previously active releases, retaining existing shared private configuration, APP_KEYs and storage. Source base identities and the complete additional patch/hash manifest are recorded separately; no claim that the candidates are pristine base commits.

Only after isolated validation passes: retain business/private asset/protection baselines, stop only account-owned staging workers, publish checked candidates through the existing guarded publisher, then restart those same workers. No migration, seed, truncate, password change, protection removal or feature activation is involved. Roll back code using retained erp-d09881f and website-c4a21d1-authfix releases through the same publisher; preserve shared data and keys. No schema rollback is needed or authorized.

Draft PRs remain unmerged. No GitHub Actions run or result is implied by local verification. No commercial release, real email delivery, customer invitations, external payment, or operational matchmaking activation is authorized here.

## Advisory scope

Initial fresh audits reproduced the Laravel/Symfony advisories and cross-spawn warning, and additionally found an affected nested minimatch release. The remediation updates only the affected package resolutions and their exact lock metadata; it does not suppress advisories or lower severity thresholds.

Primary references: [cross-spawn](https://github.com/advisories/GHSA-ghv9-86vm-4v8m), [Laravel](https://github.com/advisories/GHSA-63hm-g96r-2m2q), [Symfony](https://symfony.com/cve-2026-133743). The final zero-advisory result is based on actual fresh Composer and npm scans, not only version comparisons.

## Final protected staging verification

The actual browser pass completed 15 read-only observations, including the existing financial cycle, CMS signed overview, website branding/language controls and both participant portals. Four focused follow-up observations include dashboard and booth values at 1440, 1280 and 390px. API/JavaScript errors and attempted blocked writes: zero. A visual check caught the corrected longer currency value overflowing the existing card; only its text presentation was constrained. The final check also requires the numeric amount to remain on one line. Original component classes, fields, dialogs and compiled CSS are retained. 20 focused currency/CMS/source-preservation tests, ERP TypeScript and build were rerun successfully for that presentation-only correction; full PHP regression was not repeated without a backend change.

Preservation: 95 non-runtime business/content tables are byte-equivalent at row-hash level. The two changed audit tables retain all original rows and append only one successful CMS overview list record per application. Runtime sessions/authentication/cache/nonces are excluded and expected to change. All private asset hashes and Apache protection hashes match. Three account-owned staging workers are RUNNING; Horizon HTTPS is 200. No migrations or business writes occurred on staging.

The Windows sandbox initially returned false for PHP file readability/writability in the workspace despite successful direct writes. Website tests used an identical temporary backend copy and generated cache paths, retaining the exact source, vendor dependencies, test guards and disposable MySQL identity. Failed environment bootstrap attempts are retained in evidence; the completed suite has zero failures/skips. No application or vendor authorization/check was bypassed. The disposable local MySQL instance was shut down after both suites.

Final evidence: outputs/security-verification.json, outputs/security-release-manifest.json, outputs/security-validation/backend-final-results.json, both JUnit XML files, and outputs/security-browser{,-fit}/results.json. The exact source patches and manifest are retained with the server candidates. These verified corrections and sanitized evidence are submitted to the existing Draft PR branches; commit IDs and new CI results are recorded in the PR updates. No merge, commercial launch, mail activation or operational matchmaking activation occurred.

## Repository review evidence

[Sanitized verification summary](phase12-evidence/verification-summary.json), [actual dependency audit results](phase12-evidence/dependency-audits.json), and [local test summaries](phase12-evidence/test-results.txt) are committed for review. Detailed local logs and screenshots remain in the authorized workspace. These local/staging results must not be represented as new GitHub Actions results; commit-specific CI is reported in the PR.
