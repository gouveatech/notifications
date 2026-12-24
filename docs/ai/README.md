# Guidance for AI agents

Read [../ARCHITECTURE.md](../ARCHITECTURE.md) and [../THREAT-MODEL.md](../THREAT-MODEL.md) before changing code.

## Invariants you must keep

1. Required dependency: `gouveatech/core` only. Mailer, Webhook, Queues, Workers, i18n, Multitenant, PSR-3 and PSR-14 stay optional; use their public APIs, never reimplement SMTP, signing, SSRF checks, queue leases or worker loops.
2. A delivery is notification × recipient × channel with a deterministic ID (`DeliveryId::for()`). Its ledger row moves only through single conditional statements (insert-if-absent, compare-and-set on the claim token).
3. Never resend an accepted delivery; never resend an interrupted one (`INTERRUPTED` → `uncertain`). Only confirmed retryable failures are retried. Never claim exactly-once or email read confirmation.
4. Queue payloads are authenticated `NotificationEnvelope` version 2 arrays: notification data, recipient, channel, delivery ID and an HMAC-SHA256 signature. No rendered content, credentials, closures or objects are queued. Producers and workers need the same application-managed key (at least 32 bytes); the handler verifies the complete payload before parsing and checks the tenant before sending.
5. Transactional notifications bypass preferences; optional ones honour them at queue time and again at delivery time.
6. Templates are logic-free and single-pass; HTML values escaped, link values URL-encoded, subjects without CR/LF, action links through `ActionLinkPolicy`. In-app items are plain text.
7. Webhook URLs come only from `WebhookEndpointResolverInterface` per tenant, and the `DestinationPolicy` decides what may be reached.
8. The tenant comes from application code or the validated scope (`ScopeTenantGuard`, `TenantRefs::fromScope()`), never from request data. Every stored row is keyed by tenant.
9. Events, logs, exceptions and ledger rows hold identifiers and reason codes only.
10. No DDL outside `PdoNotificationSchema`; stores fail with `StoreException` when tables are missing.

## Working on the code

- `composer run check` must pass; PHPStan max without baseline or ignore comments.
- Unit tests use `FixedClock`, `ScriptedChannel`, in-memory and SQLite stores. Real-process proofs (`tests/Process`, shared scenarios in `tests/Support/ProcessScenarios.php`) start a local SMTP sink, a `php -S` webhook receiver and Workers processes; `tests/Integration` runs the same proofs and the store contract on MySQL 8.4, PostgreSQL 17 and Redis 7.4 in CI.
- Use synthetic data only (example.test addresses, 127.0.0.1 endpoints). Never add a skip for a mandatory proof.
- Out of scope for 0.1.x: marketing or bulk sending, SMS, WhatsApp, third-party push, admin panel, visual editor, transactional outbox, distributed orchestration, Scheduler integration.
