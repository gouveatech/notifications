# Changelog

## 0.2.0 — 2026-12-28

- The license is now source-available under MIT + Commons Clause 1.0 + GouveaTech Commercial Integration and
  Attribution Addendum 1.0. Earlier releases (`v0.1.0`) remain under their original MIT terms.
- Composer requirements now accept the source-available releases of: `gouveatech/core` ^0.1.0 || ^0.2.1.
- PHP code, APIs and behavior are unchanged.

## 0.1.0 — 2026-12-24

First stable release. Implementation GT-FRAMEWORK-047; independent audit GT-FRAMEWORK-050 approved functional commit `3fa3996`. See [docs/RELEASE-NOTES-v0.1.0.md](docs/RELEASE-NOTES-v0.1.0.md).

- Added immutable `Notification`, `NotificationRecipient`, `NotificationMessage`, `TenantRef`, outcomes, results and reports, with deterministic delivery IDs.
- Added `NotificationDispatcher` (synchronous) and `NotificationDeliverer` with routing, preferences, templates, a delivery ledger, observers and a tenant guard.
- Added the email (`gouveatech/mailer`), in-app and signed webhook (`gouveatech/webhook`, anti-SSRF policy) channels and the custom channel contract.
- Added the in-app inbox: keyset pagination, unread count, read, mark all read, archive, unarchive, delete, expiry and retention purges, owner-only access policy.
- Added preferences per tenant, recipient, category and channel with tenant defaults and preferred locales; transactional notifications bypass them.
- Added logic-free placeholder templates, localized templates and `gouveatech/i18n` translator templates, with HTML escaping and an action-link policy.
- Added the PDO stores (SQLite, MySQL 8.4, PostgreSQL 17) and in-memory stores, with an explicit idempotent schema installer.
- Added queued delivery through `gouveatech/queues` (one message per recipient × channel, idempotency keys, per-channel retry, dead letter, uncertain outcomes not retried) and its handler for `gouveatech/workers` processes.
- Added observability events with PSR-14 and PSR-3 adapters and a `gouveatech/core` service provider.
- Added unit, real-process (Workers, SMTP sink, webhook receiver, crash recovery, ledger races) and real-service tests (MySQL 8.4, PostgreSQL 17, Redis 7.4) on PHP 8.1–8.5, Ubuntu and Windows.
