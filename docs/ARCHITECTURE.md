# Architecture

GouveaTech Notifications turns one notification into deliveries (recipient × channel), renders each one with a template, asks the channel to send it and reports exactly what happened. It is a library: the application owns its database, its queue, its worker processes and its tenants.

## Layers

```text
NotificationDispatcher (sync)        NotificationQueue (async, gouveatech/queues)
            \                          /
             NotificationDeliverer  ── routing, preferences, templates, ledger, observers, tenant guard
                       |
                 ChannelRegistry  ── MailChannel · InAppChannel · WebhookChannel · custom channels
```

- `Notification`, `NotificationRecipient`, `NotificationMessage`, `TenantRef`, `ChannelOutcome`, `NotificationResult` and `NotificationReport` are immutable values. `Notification` and `NotificationRecipient` round-trip through plain arrays (`toArray()` / `fromArray()`), which is what the queue carries.
- `NotificationRouter` decides, per recipient, which requested channels apply: registered channel, route present, preferences (`RecipientPreferences::allows()`, transactional kinds bypass them). Each decision is either a delivery or a skip with a reason (`channel_not_registered`, `no_route`, `disabled_by_preference`).
- `NotificationDeliverer::deliver()` runs one delivery: claim it in the ledger, pick the template (type + channel, then type + `*`), render it in the first available locale of the recipient's chain and the fallback locales, call the channel, record the outcome, emit events. A channel exception is caught and recorded as `uncertain` (`channel_exception`): the delivery may or may not have happened.
- `NotificationDispatcher::send()` validates the whole recipient list first (count, tenant, duplicates), so a bad list sends nothing, then delivers sequentially and returns a report.

## Delivery ledger

The ledger is the idempotency record shared by every process that delivers notifications. Each delivery ID maps to one row: `sending` (with a random claim token and an expiry), `accepted`, `failed` or `uncertain`.

| Claim result | Meaning | What the deliverer does |
|---|---|---|
| `CLAIMED` | New delivery, or a previous confirmed failure | Sends |
| `ALREADY_ACCEPTED` | Delivered before | Skips (`already_delivered`) |
| `BUSY` | Another process holds a live claim | Skips as retryable (`in_progress`); the queue retries later |
| `INTERRUPTED` | A claim expired while `sending` | Records `uncertain` (`interrupted`) without sending |
| `UNCERTAIN` | Recorded as uncertain before | Skips (`previously_uncertain`) until an operator calls `reopen()` |

Every transition is one conditional SQL statement: the first claim is an `INSERT … ON CONFLICT DO NOTHING` (`INSERT … ON DUPLICATE KEY UPDATE` on MySQL), later claims and the final write are compare-and-set updates on the claim token. Concurrent processes therefore get exactly one `CLAIMED`; this is proven with six processes racing on SQLite, MySQL and PostgreSQL. Deadlocks and busy errors are retried a bounded number of times. The ledger stores reason codes and references, never content.

A process that dies between "sent" and "recorded" leaves a `sending` row. The next attempt after the claim expiry sees `INTERRUPTED`, so a duplicate is never sent automatically; the price is that such a delivery ends `uncertain` and needs a decision. Choose `claimSeconds` longer than any channel's worst-case send time.

## Asynchronous delivery

`NotificationQueue::queue()` routes in the producer (so skipped deliveries are reported at once) and enqueues one `gouveatech/queues` message per delivery:

- handler `notifications.deliver`, queue `notifications` (both configurable);
- payload: `NotificationEnvelope` version 2 with the notification and recipient as bounded JSON strings, the channel, the delivery ID and an HMAC-SHA256 signature over every field (at most the Queues 64 KiB payload limit);
- tenant: the notification tenant as a Queues `TenantIdentity`, so `TenantContextMiddleware` activates it for the job;
- priority: `NotificationPriority::queuePriority()` (low 0, normal 3, high 6, urgent 9);
- idempotency key: `gtn-<delivery id>`, so queueing the same notification twice does not create a second message.

`DeliverNotificationHandler` authenticates the full envelope before decoding it, recomputes the delivery ID, checks the tenant, then calls `deliver()` and maps the result to Queues semantics. The producer and all workers use the same secret of at least 32 bytes, sourced from application secret configuration:

| Result | Queues outcome |
|---|---|
| accepted, skipped | job completed |
| `in_progress` (busy) | `DeliveryDeferredException`: retried by the retry policy |
| retryable failure | `RetryableDeliveryException`: retried for this delivery only |
| permanent failure, invalid payload, tenant mismatch | `PermanentDeliveryException` (non-retryable): dead letter |
| uncertain | `UncertainDeliveryException` (non-retryable): dead letter, or completed with `uncertainToDeadLetter: false` |

Exceptions carry a reason code and the delivery ID only. Queues records the exception class of a dead letter, never the message. Retrying a dead letter (`retryFailed()`) re-runs the handler, and the ledger decides again: accepted deliveries are never resent.

Workers (`gouveatech/workers`) consume the queue. The proofs run two worker processes concurrently against SQLite, MySQL and PostgreSQL PDO queues and a Redis queue, kill a worker in the middle of a send (TerminateProcess on Windows, SIGKILL elsewhere) and start another one after the lease and claim expiries.

## Persistence

`PdoNotificationSchema::install($pdo, $prefix)` creates four tables (`<prefix>inbox`, `<prefix>preferences`, `<prefix>recipient_locales`, `<prefix>deliveries`) and their indexes, idempotently. It is a migration step; the stores never create tables. Dialects: SQLite, MySQL 8.4 (InnoDB, `utf8mb4_bin`) and PostgreSQL 17. Table prefixes match `[a-z][a-z0-9_]{0,23}`. PDO must use `ERRMODE_EXCEPTION`; driver errors become `StoreException` without SQL or parameters in the message.

The inbox uses keyset pagination on `(tenant, recipient, archived, created_at, id)`; the cursor is an opaque base64url value validated on input. Expiry and archive purges delete in bounded batches.

## Templates

`TemplateRegistry` maps `(type, channel)` to a `NotificationTemplateInterface`. `PlaceholderTemplate` is logic-free (single-pass `{{ name }}` substitution, per-context encoding); `LocalizedTemplate` picks a template per locale; `TranslatorTemplate` reads a `gouveatech/i18n` catalog. Locale chains go from the recipient's locale (`pt-BR` → `pt`) through the deliverer's fallback locales.

## Tenancy

`TenantRef` (integer or text) is part of every key. `TenantGuardInterface::assertTenant()` runs on send, queue, handle and every inbox call; `ScopeTenantGuard` compares it with the `gouveatech/multitenant` scope. Without a guard, the tenant on the notification is trusted as given by your code, so build it from your authenticated context, never from input.

## Observers

`ObserverDispatcher` calls every observer for every event and isolates failures (counted, optionally reported by class name). Events expose `name()` and `context()` with identifiers and codes only. Adapters for PSR-14 and PSR-3 live under `src/Integration/`.

## Operations

- Run `PdoNotificationSchema::install()` and `PdoQueueSchema::install()` from your migration tool.
- Run notification workers with `gouveatech/workers` under a supervisor (systemd, Supervisor, Windows service). Share one ledger database between producers and every worker.
- Schedule `purgeExpired()` and `purgeArchivedBefore()` for the inbox, and review the dead-letter queue: uncertain deliveries need a human decision.
- Keep `claimSeconds` above the slowest channel timeout (SMTP and webhook timeouts are configured on those channels).

## Package boundaries

Required: `gouveatech/core`. Optional, never required at runtime unless used: mailer, webhook, queues, workers, i18n, multitenant, PSR-3, PSR-14. The package does not depend on the Scheduler and has no dependency cycles: none of these packages depends on Notifications.
