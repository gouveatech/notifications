# Contributing

Thank you for helping. Changes are reviewed against the guarantees in [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) and [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md).

## Setup

```text
composer install
composer run check              # metadata, lint, unit and real-process tests, PHPStan max, audit, examples
composer run test:integration   # needs MySQL, PostgreSQL and Redis; see below
```

Integration tests read `NOTIFICATIONS_TEST_MYSQL_DSN`, `_USER`, `_PASSWORD`, `NOTIFICATIONS_TEST_PGSQL_DSN`, `_USER`, `_PASSWORD` and `NOTIFICATIONS_TEST_REDIS_HOST`, `_PORT`, `_PASSWORD`. A missing service fails the run instead of skipping it. Use disposable databases; tests create and drop their own prefixed tables and Redis keys. The process tests start a local SMTP sink, a `php -S` webhook receiver and worker processes on 127.0.0.1 only.

## Rules

- Keep the required dependency set to `gouveatech/core`. Channels and integrations stay optional and use the published packages (Mailer, Webhook, Queues, Workers, i18n, Multitenant) instead of reimplementing them.
- Never claim exactly-once; never resend an accepted or interrupted delivery automatically; keep every ledger transition a single conditional statement.
- Templates stay logic-free. No `eval`, no `unserialize`, no closures or objects in queue payloads, no DDL outside `PdoNotificationSchema`.
- Never put notification data, rendered content, addresses, tokens or secrets in events, logs, exceptions or ledger rows.
- The tenant always comes from application code or the validated tenant scope, never from external input.
- PHPStan stays at level max without a baseline or ignore comments. Tests use synthetic data only and never skip a mandatory proof.
- Commit messages describe the change; keep one topic per pull request.
