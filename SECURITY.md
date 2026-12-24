# Security policy

Supported version: 0.1.x, the latest release receives fixes.

Report a security issue privately through the [GitHub security advisory page](https://github.com/gouveatech/notifications/security/advisories/new). Do not put credentials, production payloads or customer data in an issue.

Templates are logic-free and substitute values once, with HTML escaping, URL encoding of link values and an allowlist for action links. In-app items are plain text. Webhook destinations come from endpoints the application registers per tenant, pass the `gouveatech/webhook` anti-SSRF policy and are signed. Queue messages carry notification data, the recipient and the channel only (no rendered content, credentials or objects) and are re-validated by the handler. Events, logs, exceptions and ledger rows contain identifiers and reason codes only.

Delivery is never exactly once. Accepted deliveries are not repeated, and a send interrupted by a crash is recorded as uncertain instead of being sent again; an SMTP or webhook provider that acted but reported a failure can still cause a duplicate, so receivers should deduplicate on the delivery ID. An accepted email means the SMTP server accepted it, not that it reached or was read by the recipient.

See [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md) for the full model.
