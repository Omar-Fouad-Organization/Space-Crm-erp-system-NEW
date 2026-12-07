# Execution Stage 2 — domain mail inspection and gated handover

Status on 2026-12-05: infrastructure/application inspection started; **real delivery is not configured or verified**. No mailbox, DNS, application secret or feature flag was changed. Stage 1 application remains ERP `267b92b4b297fe453efd9ce635021a5f524c3f80`; Website `d2eefba436ecbe0e275d190d50fe9fdbad7a2a58`. Both PRs remain Draft/unmerged.

## Verified infrastructure

- SSH account: Horizon on the authorized server. Hostname: `159-223-14-230.cprapid.com`.
- Public MX: priority 0 `mail.greenlife-expo.com`; that hostname resolves to **162.254.39.135**, a different server. Nameservers: `dns1.namecheaphosting.com`, `dns2.namecheaphosting.com`.
- Public SPF: `v=spf1 +a +mx +ip4:162.254.39.130 include:spf.web-hosting.com ~all`. A DKIM public record exists at `default._domainkey`; DMARC is `v=DMARC1; p=none;`. This is DNS inspection, not proof of actual sender alignment or received-message authentication.
- SMTP 465 at the current MX hostname refused the connection. STARTTLS on 587 failed strict hostname verification (OpenSSL code 62). No credentials were attempted and TLS verification was not bypassed. A provider-documented, certificate-matching submission hostname may exist but has not been verified.
- The Horizon server hostname passed strict TLS chain/hostname verification on **465 and 587** using its Let's Encrypt certificate. This proves TLS availability, not authorization to send as this domain, mailbox existence, DKIM signing, reputation, or delivery.
- `/usr/local/cpanel/bin/uapi --output=json Email list_pops domain=greenlife-expo.com` failed: `/usr/local/cpanel/uapi exited with status 1 (EPERM) at bin/apitool.pl line 278`. A readable domain mailbox inventory was unavailable. Therefore **notifications@ / info@ existence is unknown**, not absent.
- `exim -bpc` returned `permission denied; not admin`; root mail-queue status is unverified. All three application stage12 workers were RUNNING.
- No readable token was found at the specifically checked account-private cPanel token locations. No broad credential search or root escalation was attempted.

## Verified application behavior and actual tests

- Both deployed private environments explicitly use **MAIL_MAILER=array**, overriding the source default `log`. Invitation/recovery live authorization and delivery feature switches remain false. Portal access itself remains enabled. No previously disabled feature was activated.
- ERP `backend/config/mail.php` has a dedicated `participant_onboarding` SMTP mailer; Website has `participant_recovery`. Both require TLS, certificate verification, authenticated credentials and bounded timeout.
- ERP `backend/app/Services/ParticipantOnboardingGate.php` and Website `backend/app/Services/PortalOnboardingGate.php` enforce independent sender/live-mail/transport/queue approvals. Durable invitation and recovery outboxes encrypt proofs; they do not treat a queue success as mailbox delivery.
- ERP `ParticipantInvitationDelivery` and Website `PortalRecoveryOutbox` lock claims, bound retries to five, defer definitive temporary failures, and retain ambiguous outcomes as delivery_unknown to avoid automatic duplicate sends. One-attempt queue jobs are complemented by bounded scheduled sweeps; no retry refactor is needed on the evidence inspected.
- Existing signed ERP-to-Website invitation activation and password broker flow are reused; no duplicate identity or invitation engine is proposed. The existing isolated suites cover expired/single-use links, replay, invalid proof, SMTP rejection classification and recovery retry behavior. Those source suites passed in the previously recorded CI; they were not falsely presented as a fresh Stage 2 real-mail test.
- **Executed Stage 2 synthetic MIME tests on both deployed runtimes** (ERP Laravel 12.74.0; Website 13.44.1): four cases passed, invitation and recovery in English and Arabic. Verified HTML plus plain text, UTF-8, rtl/ltr, synthetic nonfunctional links, escaped input, no image tracking elements and sender `notifications@greenlife-expo.com` / `Green Life Expo`. Transport was an explicitly selected, in-memory array mailer; no network message was sent. Sender configuration existed only inside the test process. Compiled views used a unique temporary directory, cleaned after the test.
- Final Stage 1 preservation guard passed again after these checks: schema, business records, assets, keys/configuration/access and prior audits unchanged.

## Exact outstanding prerequisites

1. A working **account-scoped** cPanel API/session permitted to inventory and manage this domain's mailboxes, or correction of the account's UAPI EPERM by its administrator. Minimum relevant actions: Email list_pops, add_pop, passwd_pop and domain mail-routing/deliverability inspection. Broad sudo/root access is not requested. If mail remains with Namecheap, use that existing mail-hosting account's authorized management access rather than silently creating a second unrelated mailbox on Horizon.
2. Confirmed existing-provider submission hostname/port with a valid matching certificate, plus secure authorized credentials or permission to provision the requested new mailbox there. Do not overwrite an existing mailbox or reset its password without assessing impact.
3. Approved owner-controlled recipient address; requested in chat and pending. No actual visitor, buyer, exhibitor or sponsor is an approved substitute.
4. DNS management access only if inspection of the chosen sending service proves a change necessary. Existing MX/reception is preserved. SPF/DKIM updates must align with the actual sending service; do not replace records blindly or enforce DMARC before testing.

After prerequisites: retain private configuration backups; provision or safely reuse the sender; store its random credential only in private server configuration; configure existing dedicated mailers; keep nonapproved features disabled; inspect pending outbox intents before enabling any worker/gate to avoid releasing old mail. Exercise narrowly selected synthetic owner-approved invitation/recovery workflows; correlate message IDs with provider acceptance and recipient receipt/raw headers. Validate SPF/DKIM/DMARC alignment and reply routing. Inspect real failure/retry behavior without creating repeated sends, then record operational acceptance. Do not claim delivery from enqueue/provider acceptance alone.

## Credential rotation and rollback procedure (not yet executed)

Use the actual mailbox provider's account-scoped password/API management. Generate a new strong random secret privately, preserve an encrypted configuration backup, update ERP and Website shared private environment values together, refresh only necessary configuration caches and dedicated workers, then perform one owner-approved receipt test. Never put credentials in Git, shell arguments/history, reports or frontend builds. Coordinate any existing clients before invalidating their secret. Restore prior private mail configuration and keep delivery gates disabled if validation fails; do not reset business data or replay ambiguous deliveries. DNS rollback, if a future approved change is required, must restore captured records and account for TTLs.

No SMTP authentication, mailbox creation, real invitation/recovery send, received-header/reputation verification or email configuration deployment is claimed. No paid provider/subscription was purchased. Current blockers are specific hosting access/transport/recipient prerequisites, not a request to rebuild the applications.
