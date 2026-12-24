# Threat model

## Assets

- Notification data and rendered content (may contain personal or business data).
- Recipient routes: email addresses, webhook endpoint keys, inbox ownership.
- Webhook signing secrets and SMTP credentials (held by the channels the application builds).
- The delivery ledger: the record that prevents duplicate sends.
- Tenant boundaries of inboxes, preferences and deliveries.

## Trust boundaries

| Boundary | Trusted | Untrusted |
|---|---|---|
| Application → notification | The code that builds the notification, its tenant and recipients | Values inside the notification data (they may come from users) |
| Template → message | Template text written by developers | Every substituted value |
| Queue → handler | The handler registered by the application | The message payload and metadata |
| Channel → provider | The configured SMTP server and webhook endpoints | Provider replies; network failures |
| Inbox API → store | The authenticated actor built by the application | Item IDs, cursors and filters supplied by clients |
| Observers, logs | Operators who read them | Must not reveal content or secrets |

## Threats and mitigations

| Threat | Mitigation |
|---|---|
| Template injection, code execution | Templates are logic-free; substitution is a single pass, so values are never re-parsed; no `eval`, no includes, no expressions; i18n catalogs are data. |
| XSS through notification data | HTML values are escaped; in-app items store plain text only; subjects refuse CR/LF (header injection). |
| Dangerous action links | `ActionLinkPolicy`: relative paths or exact allowed origins only; `javascript:`, `data:`, `file:`, protocol-relative, backslash, user-info and control-character links are refused; values are URL-encoded. |
| SSRF through webhooks | Recipients carry endpoint keys, not URLs; endpoints are resolved per tenant by the application; the `gouveatech/webhook` `DestinationPolicy` restricts origins and refuses private, loopback, link-local and metadata addresses after DNS resolution (proven against 11 hostile destinations). |
| Forged webhooks | Every request is HMAC-signed with a per-endpoint secret of at least 32 bytes; the event ID is the delivery ID for receiver deduplication. Secrets are hidden from `var_dump` and refuse serialization. |
| Cross-tenant sends or reads | Recipients must belong to the notification tenant; `ScopeTenantGuard` checks the active tenant on send, queue, handle and every inbox call; every row is keyed by tenant; `OwnerOnlyPolicy` limits inbox access to the owner. |
| Tampered queue messages | Version 2 envelopes carry an HMAC-SHA256 signature over every field, including recipient routes, notification data and policy fields. The handler verifies it before parsing the payload, then validates the delivery ID and job tenant; edited, unsigned or invalid messages are dead-lettered without sending. Producer and workers must share an application-managed secret of at least 32 bytes. Payloads are JSON; nothing is unserialized. |
| Duplicate sends | Deterministic delivery IDs, queue idempotency keys and the conditional-write ledger: accepted deliveries are never resent and interrupted sends are recorded as uncertain instead of repeated. Exactly-once is not claimed. |
| Lost notifications | Queued deliveries are durable in the queue; leases expire and are recovered by Queues; failures end in the dead-letter queue. A crash between your transaction and queueing is not covered (no outbox). |
| Secrets or content in logs and events | Events, exceptions, ledger rows and queue failure records contain IDs and reason codes only; tests assert that synthetic content, addresses and secrets never appear in logs. |
| SQL injection | All values are bound parameters; table prefixes are validated against a strict pattern; PDO errors are wrapped without SQL or parameters. |
| Resource exhaustion | Limits on recipients per send (100 default, 1000 max), data size and depth, message sizes, inbox page size and purge batches. |

## Out of scope

- Delivery to a mailbox, read confirmation of email, spam filtering (provider side).
- Encryption at rest of stored notifications (database configuration).
- Authorization of who may send which notification (application).
- Bulk or marketing sending, SMS, WhatsApp, third-party push, transactional outbox, distributed orchestration.
