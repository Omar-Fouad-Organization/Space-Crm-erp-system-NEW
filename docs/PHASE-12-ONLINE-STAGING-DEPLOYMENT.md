# Phase 12 — protected online staging: final verification

Verified 1 December 2026; currency/security follow-up verified 2 December 2026, Africa/Cairo. **Protected staging deployment, isolated recovery and the authorized read-only browser acceptance pass are verified. Ready for owner testing with the limitations below; not a commercial release or a claim that every application feature is defect-free.**

## A. Deployed applications and release integrity

| Application | Canonical source | Active private release | Owner URL |
|---|---|---|---|
| SPACE ERP | d09881fbb532f2dc4dea5143f4a3774011248e30 | /home/horizon/greenlife-releases/erp-d09881f-security3 | https://greenlife-expo.com/ERP/ |
| Green Life website | c4a21d166c5db72972561b5554eefc165dff1d58 | /home/horizon/greenlife-releases/website-c4a21d1-security1 | https://greenlife-expo.com/ |

The owner approved /ERP/ instead of the unavailable crm subdomain. This is one HTTPS origin with two mounts, not two configured hostnames. Databases, keys and application authentication remain separate. Reassess origin isolation before commercial use.

ERP Draft PR #6 and website Draft PR #4 remain open, draft and unmerged. The 2 December follow-up adds verified commits and PR reports; new commit-specific CI results are recorded separately from the local/staging evidence. The follow-up source/lock corrections and sanitized evidence are now submitted on the existing Draft PR branches. Deployment-specific mount/auth patches and originals remain preserved in versioned releases. This commit/push action performs no server change.

ERP source archive SHA-256: 7354733970196ef793063c4f7dfc26681b3d11c5dbeb8b82cd9550599bee923c.
Website base archive SHA-256: e5fb52a1c76968f20e91db7e3a94d665f99db8523f7d1ed5a8f0895631692071.

The current private security-current-deployment-manifest.json supplements the retained initial deployment-manifest.json with active releases, new lock hashes and verification evidence; security-final-manifest.json records the exact source patch/archive chain.

## B. Server and deployment architecture

AlmaLinux 8.10; Apache/cPanel; MariaDB 10.11.20; PHP 8.4.28; Node 22.23.5; npm 10.9.9. Initial inventory: four CPUs, approximately 16 GB RAM and 113 GB free disk. Existing PHP extensions and locked Composer platform requirements passed. Existing Docker, mail and other workloads were retained; no global runtime defaults changed.

- ERP database: horizon_space12, dedicated account.
- Website database: horizon_greenlife12, separate dedicated account.
- Recovery databases: horizon_space12_recovery and horizon_greenlife12_recovery, separate accounts.
- Shared private configuration and storage: /home/horizon/greenlife-releases/shared/{erp,website}.
- Separate APP_KEY values; private configuration, keys and access instructions mode 0600.
- Webroot contains compiled public assets and PHP front controllers, not project roots or private storage.
- HTTPS Basic authentication remains the outer staging boundary. Laravel staff and portal authentication remains inside it. ERP session cookie is scoped to /ERP; cookie names/keys are independent. APP_DEBUG=false.
- Exact purpose-specific root internal endpoints dispatch to the correct backend. Only specific service paths from server/loopback IPs bypass the outer boundary; application HMAC, target, audience, event, expiry and nonce checks remain mandatory. TLS verification was never disabled.
- The owner confirmed the previously questioned remote administration tool is known to the administrator and requested it be left untouched. No independent host-forensics claim is made. Root firewall/renewal administration remains outside account-level verification.

The latest HTTPS check of horizonooh.com returned 200. Its application, configuration and data were not modified.

## C. Necessary deployment corrections

### ERP path support

Four release-only BASE_URL corrections support the owner-approved /ERP/ mount:

- src/crm/api.ts
- src/services/laravelClient.ts
- src/b2b/PortalAdministration.tsx
- src/pages/RegistrationWorkspace.tsx

They correct API, attachment and export URLs. They do not change layouts, fields, dialogs, financial rules or backend business logic. Original files and erp-base-path.patch are retained under the ERP release's deployment-patches directory. Candidate TypeScript and the /ERP/ production build passed.

### Website branding authentication — confirmed and fixed

Browser testing found GET /api/cms-public-config returned 401 because src/components/PublicCmsBranding.tsx explicitly used credentials: omit. The outer Basic credentials were therefore omitted, preventing the existing CMS branding gate from activating.

A new versioned release changes only that request to credentials: same-origin. Original line endings were retained. For that 1 December branding-only correction, TypeScript/build passed, locks matched the base, and CSS was byte-identical. The separately authorized 2 December security follow-up updates targeted locked dependencies; compiled CSS still matches and no migrations occurred.

The owner explicitly approved activating the already-saved CMS colors, including white instead of the previous ivory fallback. No color record or marketing text was edited. Existing layout, fields and dialogs remain. Fresh browser verification observed config HTTP 200 and all six expected root CSS variables. The new bundle was freshly checked against configured backend keys/passwords; none were present.

The publisher preserved the previous entry points and old assets, and the old c4a21d1 release remains available. The outer .htaccess is byte-identical before/after publishing.

## D. Actual deployed-origin tests

### Earlier HTTPS workflow evidence — retained, not relabeled as fresh browser tests

Nineteen deployed terminal test groups passed, covering:

- Staff sessions, exposed ERP resource lists and workspaces.
- All 12 CMS resource groups; temporary EN/AR updates reached the website public API and were safely reverted.
- Exhibitor/sponsor inquiries, buyer applications and independent visitor registration reaching the correct ERP lifecycle; retry deduplication and no automatic commercial conversion.
- Automatic supervised delivery of a fifth general inquiry.
- Synthetic client → booth deal → won/sold → 400/600 schedules → receipts totaling EGP 1000 → invoice → EGP 50 commission approved/paid → completed task.
- Duplicate booth allocation 422, overpayment 422 and immutable receipt deletion 403.
- Sector sponsor fulfillment without a booth, stable retry, stale-version rejection and retained history.
- Portal membership/event isolation, scheduled meeting visibility and readiness submission/change/resubmission/approval/handover.
- Staff scope, CSRF, logout replay, signed request/nonce rejection, recovery rate limit, scanner fail-closed behavior, private paths and secret isolation.

These synthetic records remain available. No real customer data, external payment or operational matchmaking was activated.

### Browser acceptance — actually completed after explicit Playwright authorization

The owner explicitly authorized Playwright from the terminal. Testing used Playwright Core 1.65.2 installed in an isolated outputs tool folder and existing Chrome 158.0.8127.37, with native scoped HTTP credentials and TLS verification enabled. No credential-bearing URLs, authentication proxy, header injection, disabled boundary or saved user Chrome profile was used.

| Browser area | Verified result |
|---|---|
| ERP navigation | All 38 sidebar destinations rendered through normal navigation; CMS overview passed its corrected read-only harness retest |
| Commercial projection | Existing deal #3 showed EGP 400/600 paid schedules, EGP 50 paid commission, completed task, booth and related timeline |
| B2B | Existing event #1 showed qualification/profiles/matches and the scheduled meeting; empty initial event selectors were not counted as populated workflow proof |
| Sponsorship | Existing fulfilled commitment and its seven-version history dialog rendered |
| ERP CMS | Overview plus all 12 editors opened: content, settings, SEO, logo, branding, media, packages, FAQs, translations, blogs, partners, location |
| Public website | Twelve routes inspected in both language modes: home, about, sectors, exhibitors, sponsors, visitors, blog, content, contact, buyer registration, visitor registration, registration status |
| Portals | Twenty focused browser observations across synthetic buyer and exhibitor accounts; correct context, meeting schedule and profile/category editors loaded |
| Readiness | Existing exhibitor showed Operationally ready, 2/2 approved, in English and Arabic |
| Mobile | 390×844: ERP drawer opened through its existing Open navigation control and navigated to Clients; public mobile menu, forms, Arabic readiness and Arabic buyer meetings rendered |
| Runtime | Fresh focused website, portal and ERP-mobile runs had zero HTTP error responses, uncaught JS errors or blocked mutation attempts; no document-level horizontal overflow on tested mobile views |
| Branding fix | Fresh browser request returned 200; existing CMS color variables applied |

The final pass was **read-only**. No CMS save, draft save, registration submission, review, payment, approval, invitation or workflow transition was repeated. The original write-cycle evidence above is separate. A new browser-driven save→reload test was not performed under the owner's latest no-data-change constraint.

Some demo marketing strings fall back to English when Arabic CMS values are absent. Navigation, registration and portal Arabic/RTL behavior was verified; demo copy was not rewritten. Empty blog/media/partner areas were recorded as empty states, not as populated workflows.

Initial capture-timing artifacts and harness-blocked read operations were superseded by settled/corrected focused runs. They are retained as diagnostic artifacts and not reported as application defects.

### Browser access incident

CSF/lfd blocked the client IP after five htpasswd failures; the owner's root output established the block, and the owner removed that specific deny. The origin of each earlier failed attempt was not established.

Afterward, offline credential matching and one external HTTPS login succeeded. During the authorized browser verification, server access logs recorded four ERP sign-ins and three portal sign-ins, **all HTTP 200**. No passwords were changed or guessed.

The TinyFish saved-session attempt completed blocked: its requests received 401 in server logs, whereas authenticated HTTPS returned 200. Its blank browser page did not establish a domain/application outage. No further TinyFish run was started. Playwright resolved the tool-access limitation without altering server protection.

## E. Data preservation and recovery

### Preservation during the final browser pass

The original before-snapshot was retained. Exact per-table row/hash comparisons found **94 business/content tables unchanged** out of 97 non-runtime tables compared. This includes financial/commercial, booth, registration, participant, readiness, sponsor and CMS content records.

The three changed tables were expected read-side metadata, verified separately:

- ERP audit_logs: 25 cms_list / website_cms audit entries.
- Website cms_gateway_audits: 25 list operations, all status 200.
- Website portal_notifications: five derived projection rows inserted by the existing activity-read implementation; zero marked read.

Session, cache, nonce and other authentication/runtime tables were excluded explicitly. Do not claim every database byte stayed unchanged: normal authentication/auditing and notification projection occurred. No authoritative business or CMS content record changed.

Evidence retains both the strict raw comparison and the classified result; nothing was reset or deleted to obtain a pass.

### Encrypted backup and isolated restoration

Recovery completed at /home/horizon/deploy-backups/phase12-recovery-20261201T185654Z:

| Result | ERP | Website |
|---|---:|---:|
| Tables / rows at backup time | 85 / 363 | 36 / 273 |
| Foreign-key constraints checked | 181 | 1 |
| Orphans | 0 | 0 |
| Exact restored contents / application decryption / private file hashes | Passed | Passed |
| Source snapshot unchanged during drill | Passed | Passed |

The SQL relationship check covers actual declared FKs; cross-application identities were separately verified through HTTPS workflows. Targets were positively identified and empty before import. They are now populated recovery copies and must not be overwritten.

Backups use authenticated XChaCha20-Poly1305. Keys are outside archives under shared/recovery-keys. Temporary plaintext SQL/options/compressed archives were removed after verification. The old website archive checksum and separately extracted previous index matched.

This is a tested same-server point-in-time recovery, not a host-loss/offsite recovery test. It predates later authentication/audit/projection writes. Shared APP_KEYs, service keys, any delivery keys, access configuration and archive keys need separate protected owner escrow; never commit them or embed keys in the backup archives.

## F. Feature matrix and remaining findings

| Capability | Staging state / dependencies |
|---|---|
| Granular authorization | Enabled; authorization schema and server-side role/action/event/record permissions |
| ERP CMS + public bindings | Enabled; CMS schemas, signed delegation, view/edit/publish permissions |
| Intake and outbox | Enabled for synthetic input; intake schemas, reviewed synthetic dates/privacy controls and independent key |
| Buyer/exhibitor portal | Enabled for approved synthetic accounts and memberships; portal schemas and purpose/media keys |
| B2B, hosted/on-site and CRM follow-up | Explicitly enabled for isolated synthetic verification; operations/task-link schemas and narrow permissions |
| Readiness and sponsor delivery | Enabled for eligible synthetic deals and dedicated permissions; document completion remains unavailable |
| Email onboarding/recovery delivery | Disabled/unverified; approved provider, authenticated sender and allowlisted real receipt test required; array mailer is not delivery proof |
| Evidence scanning | Disabled and fails closed; approved TLS scanner, CA and validated security contract required |
| External payments/commercial operations | Not activated |

Resolved 2 December: the booth summary now totals each actual currency independently instead of using the default USD formatter. Protected browser evidence shows EGP 3,000.00; a narrowly scoped value-text adjustment keeps the amount readable inside the existing summary card. Mixed currencies, redacted values and original classes are tested. See PHASE-12-CURRENCY-SECURITY-REMEDIATION.md.

Resolved 2 December: fresh Composer and full/runtime npm audits report zero advisories/vulnerabilities for both applications after targeted patch dependency updates. The earlier six PHP advisories, cross-spawn warning and newly detected minimatch advisory were remediated, not suppressed. See the follow-up report and exact lock/patch manifests.

Historical CI remains separate: ERP 253 Laravel tests / 3190 assertions, 42 frontend tests / 38 navigation checks; website 92 Laravel tests / 595 assertions and 25 frontend tests. Full prior suites were not rerun against staging. Independent key escrow and root-managed certificate renewal also remain production-reliance prerequisites.

## G. Owner access, evidence and updates

Access instructions and credentials remain private on the authorized host. No credential contents or retrieval instructions are published in this repository.

Secret-free workspace evidence:

- outputs/phase12-browser-acceptance.json — aggregated assertions and exact screenshot paths.
- outputs/phase12-browser-{final,supplement,website,portals-final,mobile-final,website-final}/results.json — rendered observations.
- outputs/phase12-browser-business-verification.json and phase12-browser-preservation-raw.json — preservation, including explicit metadata differences.
- outputs/phase12-recovery-verification.json — exact recovery evidence.
- outputs/phase12-deployment-manifest.json — source, release, lock, migration and patch identity.
- outputs/phase12-{erp-base-path,website-basic-auth}.patch — deployment-only source changes.

Browser summaries and the report are also retained privately under /home/horizon/greenlife-releases; screenshots remain in the local workspace.

The controlled release sequence is approved exact SHA → focused tests and CI → new immutable/versioned private candidate → locked builds → reviewed schema-first compatibility → protected staging publish → HTTPS/browser smoke → owner review.

Server publisher: /home/horizon/greenlife-releases/phase12-publish.php. It validates the verified source marker, mount, shared configuration/storage, debug/database identity and exact applied migration inventory. It never applies or reverses migrations. Its publish mode successfully switched the website fix, preserved previous entries/assets, and left .htaccess unchanged.

~~~bash
base=/home/horizon/greenlife-releases
php=/opt/cpanel/ea-php84/root/usr/bin/php
"$php" "$base/phase12-publish.php" check website website-c4a21d1-authfix c4a21d166c5db72972561b5554eefc165dff1d58
# For the next approved NEW candidate: verify its archive/SHA, source marker,
# shared .env/storage links, lockfiles, build and schema compatibility first.
# Then run the same command with publish instead of check and restart only:
# stage12-intake and stage12-portal for a website release.
~~~

Keep old releases, source patches and APP_KEYs. Review new migrations on a fresh recovery target before any approved additive staging migration. Never use migrate:fresh/reset/truncate/down or overwrite a populated recovery database.

Rollback only to a reviewed schema-compatible code release; check for the retained c4a21d1 release passed after the fix. Then publish that exact release and restart only its stage12 workers. A live rollback switch was not performed merely for coverage. If data/schema compatibility is uncertain, keep protection, use controlled maintenance and roll forward or recover into a new database for reviewed cutover. Do not restore the old complete webroot/.htaccess: it contained Git/internal paths excluded by the current layout.

The recovery driver intentionally refuses the populated recovery targets. Repeat recovery only with new dedicated empty targets and reviewed explicit guards.

## H. Handover status

The browser-access blocker is resolved using owner-authorized Playwright. Protected online staging and recoverability are verified, with the documented read-only scope, resolved currency/security follow-up and the remaining disabled/unverified services. The owner can now test the retained synthetic cycle and portals online.

No merge, commercial activation, real customer invitations, operational data import, external payment, unrelated website change or Phase 13 implementation occurred.

## I. Currency/security follow-up — 2 December 2026

Actual local isolated Laravel results: ERP 253 passed / 3190 assertions, website 92 passed / 595 assertions, no skips or failures. Frontend ERP 43 and website 25 passed; navigation 38 passed; both TypeScript checks and builds passed. After the visual value-fit correction, 20 focused currency/CMS/source-preservation tests and ERP TypeScript/build passed again. Backend code/locks did not change after the full backend run, so it was not repeated. No new GitHub Actions result is claimed.

Protected Playwright smoke covered currency, the existing EGP 400/600 paid schedules and EGP 50 paid commission, finance, CMS, public language navigation/branding, buyer/exhibitor meetings and exhibitor readiness. Value containment and an unbroken numeric amount are checked at 1440, 1280 and 390px. Existing component classes and compiled CSS remain unchanged; only the summary value receives wrapping/font sizing to fit.

95 business/content tables have identical row hashes. The remaining two audited tables retain every original row and append exactly one CMS list audit each. Authentication/session/cache/nonce bookkeeping is explicitly excluded; it is not described as unchanged. Private asset SHA256 and both Apache protection hashes match. All three account staging workers run; horizonooh.com returns HTTPS 200. No staging migration or business-record mutation was performed.

Evidence: outputs/security-verification.json, security-release-manifest.json, security-validation/backend-final-results.json, security-browser/results.json and security-browser-fit/results.json. Current private releases are erp-d09881f-security3 and website-c4a21d1-security1. Retained original releases remain available for guarded code rollback; rollback was not switched merely for coverage. Draft PRs remain unmerged, no commercial activation occurred, and the temporary MySQL test instance was stopped.
