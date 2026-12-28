# GouveaTech Notifications

Multichannel, tenant-isolated notifications for PHP 8.1–8.5: email, a persistent in-app inbox, signed webhooks and your own channels, sent synchronously or through a queue. Part of the GouveaTech Framework.

```text
composer require gouveatech/notifications
```

The only required dependency is `gouveatech/core`. Every channel and integration is optional and uses the published GouveaTech package for its job instead of reimplementing it:

| Feature | Install | Used for |
|---|---|---|
| Email channel | `gouveatech/mailer:^0.1.1` | SMTP with explicit accepted / not sent / uncertain outcomes |
| Webhook channel | `gouveatech/webhook:^0.1.1` | HMAC signing and the anti-SSRF destination policy |
| Queued delivery | `gouveatech/queues:^0.1.0` | One message per recipient and channel, retry, dead letter |
| Worker processes | `gouveatech/workers:^0.1.0` | Long-running consumers of the notification queue |
| Translated templates | `gouveatech/i18n:^0.1.0` | Catalog templates per recipient locale |
| Tenant guard | `gouveatech/multitenant:^0.1.0` | Tenant from the validated scope, cross-tenant sends refused |
| Events, logs | `psr/event-dispatcher`, `psr/log` | Observability (for example `gouveatech/events`, `gouveatech/logging`) |

The PDO stores (inbox, preferences, delivery ledger) need `ext-pdo` with SQLite, MySQL 8.4 or PostgreSQL 17.

## Quick start

```php
use GouveaTech\Notifications\{ChannelRegistry, Notification, NotificationDeliverer, NotificationDispatcher, NotificationRecipient, TenantRef};
use GouveaTech\Notifications\Channel\InApp\InAppChannel;
use GouveaTech\Notifications\Channel\Mail\MailChannel;
use GouveaTech\Notifications\Inbox\PdoInAppStore;
use GouveaTech\Notifications\Ledger\PdoDeliveryLedger;
use GouveaTech\Notifications\Preferences\PdoPreferenceStore;
use GouveaTech\Notifications\Template\{PlaceholderTemplate, TemplateRegistry};

$channels = new ChannelRegistry([
    new MailChannel($mailer, 'avisos@example.test', 'Loja Exemplo'),   // a gouveatech/mailer Mailer
    new InAppChannel(new PdoInAppStore($pdo)),
]);
$templates = (new TemplateRegistry())->register('order.shipped', '*', new PlaceholderTemplate(
    'Pedido {{ order }} enviado',
    'Olá, {{ recipient.name }}! O pedido {{ order }} saiu para entrega.',
    '<p>Olá, {{ recipient.name }}! O pedido <strong>{{ order }}</strong> saiu para entrega.</p>',
    '/pedidos/{{ order }}',
));
$deliverer = new NotificationDeliverer($channels, $templates, new PdoPreferenceStore($pdo), new PdoDeliveryLedger($pdo));
$dispatcher = new NotificationDispatcher($deliverer);

$tenant = TenantRef::integer(1);
$report = $dispatcher->send(
    Notification::create('order.shipped', ['order' => 'A-100'], ['mail', 'in_app'], $tenant, 'orders'),
    [NotificationRecipient::create('cliente-ana', $tenant, 'Ana Exemplo')->withEmail('ana@example.test')],
);
$report->isSuccessful();   // every result accepted or skipped
```

Create the tables once, as a deployment step: `PdoNotificationSchema::install($pdo, 'gtn_')`. The stores never run DDL themselves, and a missing table is a `StoreException`.

Runnable examples with synthetic data: [examples/demo.php](examples/demo.php) (every channel, inbox, preferences, tenants, idempotency, queue, i18n) and [examples/worker.php](examples/worker.php) (a Workers process draining the notification queue).

## Concepts

- **Notification**: an immutable value with a type (`order.shipped`), JSON data (at most 32 KiB, depth 16), the channels to use, an optional tenant, a category, a kind (`TRANSACTIONAL` or `OPTIONAL`) and a priority. It never holds rendered content, closures or objects.
- **Recipient**: an ID inside the tenant, a display name, an optional locale, and one route per channel (`withEmail()`, `withWebhook()` takes an endpoint key, `withRoute()` for custom channels; the in-app route is the recipient ID).
- **Delivery**: one notification × one recipient × one channel. Its ID is deterministic (`DeliveryId::for()`), so the same delivery is recognised wherever it is attempted.
- **Template**: renders subject, text, optional HTML and an optional action link for a delivery. Registered per type and channel (`'*'` for every channel).
- **Channel**: `NotificationChannelInterface::send(ChannelDelivery): ChannelOutcome`. An outcome is accepted, failed (retryable or not) or uncertain, with a short reason code.
- **Report**: one `NotificationResult` per delivery: `ACCEPTED`, `FAILED`, `UNCERTAIN` or `SKIPPED`, a reason code, whether it may be retried, and the channel's reference (for example the SMTP message ID or `http_204`).

## Channels

**Email** (`MailChannel`). Sends text and HTML through a `gouveatech/mailer` `Mailer`, with `X-GT-Notification-Id` and `X-GT-Delivery-Id` headers. `smtp_accepted` means the SMTP server accepted the message; nothing proves it reached a mailbox, and the package never claims that an email was read. A connection lost after the message data was sent is `smtp_uncertain`, never retried automatically.

**In-app** (`InAppChannel`). Stores one plain-text item per recipient and tenant (HTML is not stored), with optional retention (`ttlSeconds`, one minute to ten years). Read it through `Inbox`: keyset pagination (`InboxQuery`, filters active / unread / archived, category, up to 100 items), unread count, read, mark all read, archive, unarchive, delete. Every call takes an `InboxActor`; the default `OwnerOnlyPolicy` lets a subject act only on its own inbox in its own tenant, and the tenant guard (below) is checked too. `purgeExpired()` and `purgeArchivedBefore()` remove old items in bounded batches.

**Webhook** (`WebhookChannel`). Posts a versioned JSON document signed with `gouveatech/webhook` (`X-GT-Webhook-Signature`), the event ID being the delivery ID so receivers can deduplicate. Endpoints come from your `WebhookEndpointResolverInterface`, resolved per tenant and key; a recipient never supplies a URL. Build it with `WebhookChannel::forPolicy(DestinationPolicy, $endpoints)`: the Webhook policy allows only the listed origins (HTTPS unless you allow HTTP) and refuses private, loopback, link-local and metadata addresses after DNS resolution. 2xx is accepted; connection, TLS, 5xx, 408 and 429 are retryable failures; other 4xx are permanent; a timeout after sending is uncertain.

**Custom channels**: implement `NotificationChannelInterface` and register it in the `ChannelRegistry`. Return `uncertain()` whenever you cannot tell whether the provider acted.

## Preferences

`PdoPreferenceStore` / `InMemoryPreferenceStore` hold rules per tenant, recipient, category and channel, plus a preferred locale. Resolution goes from the most specific rule (category + channel) to the least, first for the recipient, then for the tenant defaults (recipient `*`), then the deliverer's `optionalEnabledByDefault`. **Transactional notifications ignore preferences** (security alerts, receipts); optional ones honour them. Preferences are checked when the notification is queued and again when it is delivered.

## Templates and safety

`PlaceholderTemplate` replaces `{{ name }}` (a key of the notification data; dotted keys reach nested values), `{{ recipient.name }}` and `{{ recipient.id }}` in a single pass: nothing is evaluated, and a value containing `{{ }}` is never expanded again. Values are HTML-escaped in the HTML part, URL-encoded in the action link and refused in the subject when they contain line breaks. Action links must be relative paths or exact allowed HTTPS origins (`ActionLinkPolicy`); `javascript:`, `data:`, protocol-relative and credentialed URLs are refused. `TranslatorTemplate` reads `<prefix>.subject`, `.text` and `.html` from a `gouveatech/i18n` catalog in the recipient's locale, falling back through the deliverer's fallback locales; a missing key fails the delivery as `template_missing` instead of sending a key.

## Asynchronous delivery

```php
$queueAuthenticator = new HmacNotificationEnvelopeAuthenticator($queueSigningKey); // shared 32+ byte secret from your secret store
$queue = new NotificationQueue($queuesDispatcher, $deliverer, $queueAuthenticator); // gouveatech/queues QueueInterface
$report = $queue->queue($notification, $recipients);                  // one queue message per recipient × channel
// in the worker process:
$handler = new DeliverNotificationHandler($deliverer, $queueAuthenticator); // registered as "notifications.deliver"
```

Each message carries only the notification data, the recipient and the channel (no rendered content, credentials or objects), the tenant identity, the notification priority, the idempotency key `gtn-<delivery id>` and an HMAC-SHA256 signature over the complete version 2 payload. Producer and every worker must receive the same secret of at least 32 bytes from the application's secret store; rotate it after old messages drain, or deploy a dual-key verifier to all workers before producers switch keys. The handler authenticates the complete payload before parsing it, checks the tenant against the job's tenant scope and maps outcomes to Queues: accepted or skipped completes the job; a retryable failure is retried by the Queues retry policy for that channel alone; a permanent failure, an invalid payload or a tenant mismatch goes to the dead-letter queue; an uncertain outcome goes to the dead-letter queue (or is acknowledged with `uncertainToDeadLetter: false`), never retried automatically. Run consumers with `gouveatech/workers`; see [examples/worker.php](examples/worker.php).

## Delivery guarantees

- **Never exactly once.** The `DeliveryLedgerInterface` (PDO or in-memory) records each delivery. Once a delivery is accepted it is not sent again, by the same or another process. A delivery being sent elsewhere is reported as `in_progress` (queued: retried later).
- **An interrupted send is not repeated.** If a process dies while sending, its claim expires (`claimSeconds`, default 300) and the next attempt records the delivery as `UNCERTAIN` (`interrupted`) instead of sending a possible duplicate. Uncertain deliveries need a decision: inspect, then `reopen()` the ledger entry and retry the dead letter, or leave them.
- **Confirmed failures are retried**: only `failed(..., retryable: true)` outcomes, within the Queues retry policy.
- **Not an outbox.** Queueing is not part of your database transaction. Queue after commit (for example from the persistence layer's `afterCommit` callback); a crash between commit and queueing loses the notification, and queueing inside a rolled-back transaction would send it. A transactional outbox is out of scope for 0.1.x.
- Provider-side duplicates (an SMTP server or webhook receiver that acted but reported an error) cannot be detected; webhook receivers should deduplicate on the event ID, and the email headers carry the delivery ID.

## Tenants

A notification's tenant is a `TenantRef` built by your code, never read from request input. With `gouveatech/multitenant`, `ScopeTenantGuard` requires the active tenant scope to match the notification's tenant on send, on queueing, in the handler and in the inbox; `TenantRefs::fromScope()` gives you the current one. Recipients must belong to the notification's tenant. Ledger, inbox and preference rows are keyed by tenant, and the same recipient ID in two tenants is two inboxes.

## Observability

Observers receive `NotificationCreated`, `NotificationDispatched`, `NotificationDelivered`, `NotificationFailed`, `NotificationSkipped`, `NotificationRead` and `NotificationArchived`. Their `context()` holds IDs, type, category, channel, status and reason codes only: never data, rendered content, addresses or secrets. `ObserverDispatcher` isolates a failing observer from the delivery. Adapters: `EventDispatcherObserver` (PSR-14) and `LoggerObserver` (PSR-3; uncertain → error, failed → warning, others → info).

## Core

`NotificationsServiceProvider` registers the deliverer, dispatcher, inbox, queue and handler you built in a `gouveatech/core` container (id `gouveatech.notifications`); it refuses to replace an existing registration.

## Limits

At most 100 recipients per send by default (configurable up to 1000; larger audiences are out of scope, this is not a bulk or marketing sender), 32 KiB of data, subjects of 200 characters, text of 64 KiB and HTML of 256 KiB. No WhatsApp, SMS or third-party push channels, no admin panel, no visual editor and no outbox in 0.1.x.

## Quality

`composer run check` validates metadata, lints every file, runs unit and real-process tests (two Workers processes against a local SMTP sink and a local webhook receiver; a worker killed mid-send; cross-process ledger races), PHPStan at level max without a baseline, `composer audit` and the examples. `composer run test:integration` runs the same proofs against real MySQL 8.4, PostgreSQL 17 and Redis 7.4. CI covers PHP 8.1–8.5 on Ubuntu and Windows.

See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md), [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md), [SECURITY.md](SECURITY.md) and [CHANGELOG.md](CHANGELOG.md). MIT licensed.

## License

Starting with `v0.2.0`, this package is source-available under the MIT License, Commons Clause 1.0 and
GouveaTech Commercial Integration and Attribution Addendum 1.0. It permits free use, modification and
integration into commercial software and SaaS, and restricts selling or hosting the package itself or a
substantially equivalent derivative. Earlier releases (`v0.1.0`) remain under their original MIT terms. This is not an
OSI-approved open source license. See [LICENSE](LICENSE).
