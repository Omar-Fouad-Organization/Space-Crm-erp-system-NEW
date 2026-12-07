# Visitor registration counts and ticket delivery follow-up

## Confirmed defect and correction

Expos displayed the manual `expected_visitors` forecast as its visitor total; ExpoDetail read legacy `total_visitors` / `attendees` attributes. Neither was derived from accepted registrations.

The exhibition DTO now includes server-owned `visitor_metrics`, computed by `ExhibitionVisitors` through existing `IntakeAccess` scope and permission checks. Current registrations require visitor type, registered status, registration version 1, non-historical, non-redacted and non-withdrawn state. Accepted admission history is separate: distinct recorded check-ins and total entry events, not registration or a claim of complete venue attendance. Attendance counts require their own permission. Unauthorized/unavailable registration metrics are null, never a fabricated zero. Aggregates are batched once per user per request; no stored counters or migrations are introduced.

The existing Expos/ExpoDetail layouts, classes, dialogs, forecast inputs and records are preserved. Registered totals use the authoritative DTO. Forecasts remain separately labelled. Counts reflect the last successful page load and update after the website outbox has been acknowledged by ERP; this does not introduce live polling.

## Actual isolated verification, 2026-12-07

- Laravel MySQL `VisitorAttendanceTest`: 14 passed, 87 assertions. Includes registration versus attendance, preserved entry history after withdrawal, ignored legacy/historical/redacted/cancelled records, cross-event isolation, assigned-record scope, denied visitor permission and independent attendance permission.
- Paired Laravel HTTP `FirstPartyVisitorHttpTest`: 1 passed, 50 assertions. Synthetic Website registration -> signed outbox acceptance -> real exhibition API registered count 1; replay stays 1; real first-party admission -> registered 1 / recorded check-ins 1; withdrawal acknowledged -> registered 0 / preserved recorded check-ins 1.
- ERP frontend source/contract tests: 50 passed; original exhibition class attributes remain identical.
- TypeScript check passed; Vite build passed.
- These are local isolated results, not GitHub Actions or deployed-origin verification. No operational data, configuration, schema or feature flags were changed. No deployment or merge performed in this follow-up.

## Email and WhatsApp prerequisites

The existing website outbox already invokes `VisitorTicketDelivery::enqueue` after an acknowledged visitor submission. It deliberately refuses an unverified mailer or unapproved event; enabling SMTP later is not permission to send a historical bulk campaign. SMTP acceptance is not recipient delivery. Real receipt cannot be certified until the owner supplies access to the separate mail server and an approved test destination.

WhatsApp currently has no configured provider integration. The owner confirmed no business sending number is ready. No account/number belonging to an assistant is used and no paid service has been provisioned. Activation requires a business-owned number, verified WhatsApp Business Platform ownership and sender, private API credentials, an approved transactional template and channel preference, authenticated delivery status callbacks and an owner-controlled test recipient. Registration must continue independently of delivery failures. Provider acceptance must be distinguished from actual delivered/read callbacks; uncertain sends must not be blindly retried. These are prerequisites/design requirements, not claims of implemented or verified WhatsApp delivery.

All real delivery flags remain disabled pending verification. Existing Draft PRs remain unmerged.

Additional focused website verification: VisitorTicketTest passed 8 tests / 47 assertions using the isolated cached Laravel 13.40 vendor set (repository lock targets 13.44.1). This proves the tested synthetic mail path only; exact-lock CI and real SMTP receipt remain release prerequisites. No real email or WhatsApp message was sent.

## Authorized release follow-up

Owner authorized protected deployment, commit/push and Draft PR updates after isolated tests. Public website audience figures are independently hidden until a further owner instruction. No schema changes are needed; deployment must preserve both databases, shared keys/config/assets and authentication, retain old releases, and verify paired encrypted backups. Email and WhatsApp remain disabled. Post-publication evidence is recorded in the Draft PR handover.
