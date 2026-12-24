# gouveatech/notifications v0.1.0

First stable release of the GouveaTech notifications library for PHP 8.1–8.5 (MIT). It delivers notifications through email, a persistent in-app inbox, signed webhooks and custom channels, synchronously or through a queue, with per-tenant preferences, localized templates and tenant isolation. The only required dependency is `gouveatech/core`; every channel and integration is optional.

## Highlights

- Immutable `Notification`, `NotificationRecipient`, `NotificationMessage` and `TenantRef`, with deterministic delivery IDs.
- `NotificationDispatcher` (synchronous) and `NotificationDeliverer` with routing, preferences, templates, a delivery ledger, observers and a tenant guard.
- Email (`gouveatech/mailer`), in-app and signed webhook (`gouveatech/webhook`, anti-SSRF destination policy) channels, plus a custom channel contract.
- In-app inbox with keyset pagination, unread count, read, archive, delete, expiry and retention purges, and owner-only access.
- Preferences per tenant, recipient, category and channel, with tenant defaults and preferred locales; transactional notifications bypass them.
- Logic-free placeholder, localized and `gouveatech/i18n` translator templates, with HTML escaping and an action-link allowlist.
- PDO stores for SQLite, MySQL 8.4 and PostgreSQL 17, in-memory stores and an explicit idempotent schema installer.
- Queued delivery through `gouveatech/queues`: one authenticated message per recipient and channel (HMAC-SHA256 envelope version 2), idempotency keys, per-channel retry and dead letter, consumed by `gouveatech/workers` processes.
- PSR-14 and PSR-3 observability adapters and a `gouveatech/core` service provider.

## Guarantees and limits

- Delivery is never exactly once. Accepted deliveries are not repeated, and a send interrupted by a crash is recorded as uncertain and never retried automatically; receivers should deduplicate on the delivery ID.
- An accepted email means the SMTP server accepted it, not that it reached or was read by the recipient.
- There is no transactional outbox: enqueue after your transaction commits.
- Queue producers and workers must share an application-managed HMAC key of at least 32 bytes.

## Verification

- Independent audit GT-FRAMEWORK-050 approved functional commit `3fa39968266782737489a18eb72ac49bc0ff106e` after fixing the queue envelope authentication, payload depth, MySQL `FOUND_ROWS` and in-app duplicate detection findings.
- CI: PHP 8.1–8.5 on Ubuntu and Windows, real-process tests (Workers, SMTP sink, webhook receiver, crash recovery, ledger races), real MySQL 8.4, PostgreSQL 17 and Redis 7.4, PHPStan max, a clean Composer consumer, Code Audit and Git metadata.

## Requirements

`php >=8.1 <8.6` and `gouveatech/core ^0.1.0`. Optional: `gouveatech/mailer ^0.1.1`, `gouveatech/webhook ^0.1.1`, `gouveatech/queues ^0.1.0`, `gouveatech/workers ^0.1.0`, `gouveatech/i18n ^0.1.0`, `gouveatech/multitenant ^0.1.0`, `psr/event-dispatcher`, `psr/log` and `ext-pdo`.
