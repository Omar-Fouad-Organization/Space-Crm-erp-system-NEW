# Execution Stage 3 — real evidence-scanning integration

2026-12-05. Existing Phase 13 document revisions, ERP association authority and original UI are preserved. No ERP business logic or schema change. Publication/activation remains pending final CI and release checks.

The companion Website hardening commit is `cf8bb36c058a281f330c1157a2fd687d81f5ce38`. Detailed architecture/host settings and acceptance evidence: companion `docs/EXECUTION-STAGE-3-SCANNING.md`. This PR pins that exact companion in the existing sequential disposable MySQL CI job.

Actual infrastructure: official ClamAV **1.4.7 LTS**, verified official payload SHA-256, account-private prefix; no root escalation, RPM installation/scripts, global mail integration or public scanner port. Real signatures downloaded/tested: daily **28202**, main63, bytecode339. VERSION signature date **2026-12-05 06:24:21 UTC**. clamd Unix socket is mode0600; stunnel binds127.0.0.1:13310 and requires private mutual TLS with chain/IP verification. Supervised engine/updater/TLS/certificate renewal and dedicated gated evidence queue/sweep reuse the account's existing supervisor/watchdog. 2MiB PDF limit retained; CPU/scan/thread/expanded-content/memory budgets are bounded. Hourly 90-day leaf certificate renewal is supervised; private CA rotation remains an administrator obligation before its two-year expiry.

Confirmed Website defects fixed: pre-scan tampering could previously replace the upload digest and become clean; original byte count/hash are now immutable. PING alone could accept stale signatures; VERSION age now must be <=48h, with strict format/future checks. Post-handshake TLS errors now produce sanitized unavailability. Optional private client-certificate/key configuration enables the server's mandatory mTLS. No frontend code, PHP dependency or migration change.

## Actual isolated results

- Website focused final suite: **17 passed / 101 assertions**, including actual real-engine restart/recovery and original-hash preservation.
- Baseline tamper reproduction failed as expected (`clean` instead of rejected); corrected regression passes.
- Real Laravel client: **8 checks passed** against actual ClamAV: verified mTLS/current VERSION, clean scan, harmless EICAR rejection, >2MiB rejection, bad server trust rejection, missing-client-cert rejection, unavailable-engine fail-closed and stale-version policy. The stale timestamp is an explicit synthetic policy input; no operational signature database was altered.
- Genuine job stop/restart test: **1 passed / 15 assertions**. Pending synthetic upload remained unavailable/quarantined while clamd stopped; actual health was awaited after restart, then bounded retry released it; duplicate execution did not add approval/release.
- Paired genuine ERP/Website HTTP + Chrome cycle with this real engine: **1 passed / 54 assertions, six browser steps**. Upload→quarantine→scan→signed association→review/download→changes requested→replacement→approval→authoritative readiness. Arabic/mobile preserved. Independent disposable databases/accounts, no operational business writes. Native attachment event limitation is unchanged; authenticated attachment response and SHA-256 match were actually verified.
- A prior acceptance repeat returned pending during negative scanner probes, preserving fail-closed semantics. The subsequent sequential real-engine cycle passed with no API/JS errors. Final activation must again check stable health.
- Earlier default TLS protocol fixture cycle: **1 passed / 46 assertions**. This remains CI's explicitly labeled scanner double; it is not a real engine claim. An optional ignored private test config enables only loopback real-engine acceptance after existing disposable DB checks. CI never contacts the server or receives its credentials.

Existing deployed ERP/Website source manifests and additive Phase13 schemas were checked. ERP had zero document revisions; Website had zero evidence rows. Existing exhibitor participant associations were read only. Expected nonpublic shared quarantine directory was missing and was safely created empty mode0700. Application encryption keys, business data, original assets, CMS, finance and B2B remain unchanged per preservation guard. Fresh paired encrypted Stage3 preconfiguration backups were authenticated; no operational/recovery database was reset.

## Remaining release gates

Record exact final green CI runs; publish compatible Website code through the existing protected versioned publisher; back up private scanner config/CA material; set only required scanner/document private settings; verify effective flags, scanner health, dedicated workers, deployed-origin read-only browser and final preservation. Both PRs stay Draft/unmerged. No commercial launch, unrelated email/QR activation or real exhibitor test writes.

Rollback: disable document/scanner release gates and stop dedicated evidence processing first, retaining all stored revisions/files/keys. Once any submission exists, do not restore an older readiness implementation that counts approval without evidence; freeze readiness/private delivery or roll forward compatibly. Existing populated schema guards must never be bypassed.

Final deployment identities/CI/activation status will be appended after successful completion.

The initial Website CI passed 111 Laravel tests / 709 assertions (one opt-in test skipped), but newly indexed development-tool advisories blocked frontend audits. Only cross-spawn 7.1.0→7.1.1 and minimatch 11.0.8→11.0.10 were patched through the existing overrides, in both repositories. Exactly two lock records and their bounds changed; no React/Vite/runtime/framework upgrade. Clean npm ci, zero-advisory full/runtime audits, 48 ERP / 28 Website frontend tests, 39 routes, both TypeScript checks and protected-mount builds passed locally. Final CI is awaited on the corrected immutable pair.
