<?php

declare(strict_types=1);

/**
 * A runnable tour of gouveatech/notifications with synthetic data only. Nothing leaves the process: email goes to
 * the Mailer's InMemoryTransport and the webhook to an in-process transport that verifies the signature.
 *
 *  1. synchronous dispatch to email, in-app, webhook and a custom channel;
 *  2. the in-app inbox: unread count, read, mark all read, archive;
 *  3. preferences: an optional notification honours an opt-out, a transactional one does not;
 *  4. tenant isolation through the multitenant scope;
 *  5. idempotency with a delivery ledger;
 *  6. asynchronous delivery through a gouveatech/queues queue (SQLite in memory), with retry and dead letter;
 *  7. translated templates with gouveatech/i18n.
 *
 * Run: php examples/demo.php (needs the development dependencies, or the optional packages it imports).
 */

// From a clone (vendor/ next to examples/) or from an installed package (vendor/gouveatech/notifications/examples/).
foreach ([dirname(__DIR__) . '/vendor/autoload.php', dirname(__DIR__, 3) . '/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

use GouveaTech\Core\Container\Container;
use GouveaTech\I18n\Catalog\ArrayCatalogLoader;
use GouveaTech\I18n\Locale\LocaleContext;
use GouveaTech\I18n\Translation\Translator;
use GouveaTech\I18n\Translation\TranslatorConfig;
use GouveaTech\Mailer\Mailer;
use GouveaTech\Mailer\Transport\InMemoryTransport;
use GouveaTech\Multitenant\InMemoryTenantRegistry;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Notifications\Channel\InApp\InAppChannel;
use GouveaTech\Notifications\Channel\Mail\MailChannel;
use GouveaTech\Notifications\Channel\Webhook\InMemoryWebhookEndpoints;
use GouveaTech\Notifications\Channel\Webhook\WebhookChannel;
use GouveaTech\Notifications\Channel\Webhook\WebhookEndpoint;
use GouveaTech\Notifications\ChannelDelivery;
use GouveaTech\Notifications\ChannelOutcome;
use GouveaTech\Notifications\ChannelRegistry;
use GouveaTech\Notifications\Contract\NotificationChannelInterface;
use GouveaTech\Notifications\DeliveryStatus;
use GouveaTech\Notifications\Exception\TenantMismatchException;
use GouveaTech\Notifications\Inbox\Inbox;
use GouveaTech\Notifications\Inbox\InboxActor;
use GouveaTech\Notifications\Inbox\InMemoryInAppStore;
use GouveaTech\Notifications\Integration\I18n\TranslatorTemplate;
use GouveaTech\Notifications\Integration\Multitenant\ScopeTenantGuard;
use GouveaTech\Notifications\Integration\Queues\DeliverNotificationHandler;
use GouveaTech\Notifications\Integration\Queues\HmacNotificationEnvelopeAuthenticator;
use GouveaTech\Notifications\Integration\Queues\NotificationQueue;
use GouveaTech\Notifications\Ledger\PdoDeliveryLedger;
use GouveaTech\Notifications\Ledger\InMemoryDeliveryLedger;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationDeliverer;
use GouveaTech\Notifications\NotificationDispatcher;
use GouveaTech\Notifications\NotificationKind;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\Persistence\PdoNotificationSchema;
use GouveaTech\Notifications\Preferences\InMemoryPreferenceStore;
use GouveaTech\Notifications\Template\PlaceholderTemplate;
use GouveaTech\Notifications\Template\TemplateRegistry;
use GouveaTech\Notifications\TenantRef;
use GouveaTech\Queues\Contract\HandlerResolverInterface;
use GouveaTech\Queues\Contract\JobHandlerInterface;
use GouveaTech\Queues\Dispatcher;
use GouveaTech\Queues\Driver\PdoQueueDriver;
use GouveaTech\Queues\Driver\PdoQueueSchema;
use GouveaTech\Queues\Exception\HandlerResolutionException;
use GouveaTech\Queues\Integration\Multitenant\TenantContextMiddleware;
use GouveaTech\Queues\Middleware\CoreExecutionMiddleware;
use GouveaTech\Queues\Middleware\JobMiddlewarePipeline;
use GouveaTech\Queues\QueueProcessor;
use GouveaTech\Queues\Retry\ExponentialRetryPolicy;
use GouveaTech\Webhook\Delivery\DeliveryResult;
use GouveaTech\Webhook\Delivery\WebhookRequest;
use GouveaTech\Webhook\Delivery\WebhookTransportInterface;
use GouveaTech\Webhook\Signature\Signer;

$checks = [];
$check = static function (string $name, bool $ok) use (&$checks): void {
    $checks[$name] = $ok;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . PHP_EOL;
};

const SECRET = 'demo-webhook-secret-0123456789-abcdefghij';
$tenant = TenantRef::integer(1);

// The webhook "receiver": an in-process transport that checks the signature, as the real receiver must.
$receiver = new class () implements WebhookTransportInterface {
    /** @var list<array{url: string, verified: bool}> */
    public array $received = [];

    public function send(WebhookRequest $request): DeliveryResult
    {
        $verified = (new Signer(SECRET))->verify($request->event, (string) $request->headers->single('X-GT-Webhook-Signature'));
        $this->received[] = ['url' => $request->url, 'verified' => $verified];

        return new DeliveryResult($verified ? 'http_2xx' : 'http_4xx', $verified ? 204 : 401);
    }
};

// A custom channel: anything that implements NotificationChannelInterface (here, a chat room log).
$chat = new class () implements NotificationChannelInterface {
    /** @var list<string> */
    public array $posted = [];

    public function name(): string
    {
        return 'chat';
    }

    public function send(ChannelDelivery $delivery): ChannelOutcome
    {
        $this->posted[] = $delivery->route . ': ' . $delivery->message->subject;

        return ChannelOutcome::accepted('posted');
    }
};

$mailTransport = new InMemoryTransport();
$inboxStore = new InMemoryInAppStore();
$endpoints = (new InMemoryWebhookEndpoints())->register($tenant, 'erp', new WebhookEndpoint('https://erp.example.com/hooks', SECRET));
$channels = new ChannelRegistry([
    new MailChannel(new Mailer($mailTransport), 'avisos@example.test', 'Loja Exemplo'),
    new InAppChannel($inboxStore),
    new WebhookChannel($receiver, $endpoints),
    $chat,
]);
$templates = (new TemplateRegistry())->register('order.shipped', '*', new PlaceholderTemplate(
    'Pedido {{ order }} enviado',
    'Olá, {{ recipient.name }}! O pedido {{ order }} saiu para entrega.',
    '<p>Olá, {{ recipient.name }}! O pedido <strong>{{ order }}</strong> saiu para entrega.</p>',
    '/pedidos/{{ order }}',
));
$preferences = new InMemoryPreferenceStore();
$scope = new TenantScope();
$registry = new InMemoryTenantRegistry([new Tenant(TenantId::fromInteger(1)), new Tenant(TenantId::fromInteger(2))]);
$context = static fn (TenantRef $ref): TenantContext => TenantContext::fromArray(['version' => 1, 'tenant_id' => $ref->toArray()], $registry);
$guard = new ScopeTenantGuard($scope);
$deliverer = new NotificationDeliverer($channels, $templates, $preferences, new InMemoryDeliveryLedger(), null, null, ['pt-BR', 'en'], 300, true, $guard);
$dispatcher = new NotificationDispatcher($deliverer);

// 1. Synchronous dispatch to four channels.
$ana = NotificationRecipient::create('cliente-ana', $tenant, 'Ana Exemplo')->withEmail('ana@example.test')->withWebhook('erp')->withRoute('chat', '#pedidos');
$shipped = Notification::create('order.shipped', ['order' => 'A-100'], ['mail', 'in_app', 'webhook', 'chat'], $tenant, 'orders');
$report = $scope->run($context($tenant), static fn () => $dispatcher->send($shipped, [$ana]));
$check('four channels accepted', $report->count(DeliveryStatus::ACCEPTED) === 4 && $report->isSuccessful());
$check('email rendered from the template', str_contains((string) ($mailTransport->last()['raw'] ?? ''), 'Pedido A-100 enviado'));
$check('webhook signed and verified by the receiver', ($receiver->received[0]['verified'] ?? false) === true);
$check('custom channel posted', $chat->posted === ['#pedidos: Pedido A-100 enviado']);

// 2. The in-app inbox, accessed by its owner only.
$inbox = new Inbox($inboxStore, null, null, null, $guard);
$actor = new InboxActor($tenant, 'cliente-ana');
$scope->run($context($tenant), static function () use ($inbox, $actor, $dispatcher, $tenant, $ana, $check): void {
    $dispatcher->send(Notification::create('order.shipped', ['order' => 'A-101'], ['in_app'], $tenant, 'orders'), [$ana]);
    $check('two unread items', $inbox->unreadCount($actor) === 2);
    $first = $inbox->page($actor)->items[0];
    $inbox->markRead($actor, $first->id);
    $check('one unread after reading the newest', $inbox->unreadCount($actor) === 1);
    $inbox->markAllRead($actor);
    $inbox->archive($actor, $first->id);
    $check('all read, one archived', $inbox->unreadCount($actor) === 0 && count($inbox->page($actor)->items) === 1);
    $check('in-app item is plain text', !str_contains($first->body, '<'));
});

// 3. Preferences: Ana turns marketing email off; an optional notification honours it, a transactional one does not.
$preferences->set($tenant, 'cliente-ana', 'news', 'mail', false);
$optional = $scope->run($context($tenant), static fn () => $dispatcher->send(
    Notification::create('order.shipped', ['order' => 'N-1'], ['mail'], $tenant, 'news', NotificationKind::OPTIONAL), [$ana]));
$check('optional email skipped by preference', $optional->count(DeliveryStatus::SKIPPED) === 1);
$security = $scope->run($context($tenant), static fn () => $dispatcher->send(
    Notification::create('order.shipped', ['order' => 'S-1'], ['mail'], $tenant, 'news', NotificationKind::TRANSACTIONAL), [$ana]));
$check('transactional email still sent', $security->count(DeliveryStatus::ACCEPTED) === 1);

// 4. Tenant isolation: tenant 2's code cannot send tenant 1's notification.
try {
    $scope->run($context(TenantRef::integer(2)), static fn () => $dispatcher->send($shipped, [$ana]));
    $check('cross-tenant send refused', false);
} catch (TenantMismatchException) {
    $check('cross-tenant send refused', true);
}

// 5. Idempotency: sending the same notification again does not deliver twice.
$again = $scope->run($context($tenant), static fn () => $dispatcher->send($shipped, [$ana]));
$check('second send is skipped as already delivered', $again->count(DeliveryStatus::SKIPPED) === 4 && count($mailTransport->deliveries()) === 2);

// 6. Asynchronous delivery through gouveatech/queues: one message per recipient and channel, retried per channel.
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
PdoNotificationSchema::install($pdo);
PdoQueueSchema::install($pdo);
$flaky = new class () implements NotificationChannelInterface {
    public int $calls = 0;

    public function name(): string
    {
        return 'sms_gateway_stub';
    }

    public function send(ChannelDelivery $delivery): ChannelOutcome
    {
        return ++$this->calls < 2 ? ChannelOutcome::failed('gateway_busy', true) : ChannelOutcome::accepted('delivered');
    }
};
$asyncDeliverer = new NotificationDeliverer(new ChannelRegistry([new InAppChannel($inboxStore), $flaky]), $templates, null,
    new PdoDeliveryLedger($pdo), null, null, ['pt-BR'], 300, true, $guard);
$queueKey = getenv('GTN_NOTIFICATION_QUEUE_KEY');
// This fallback is only for the local demo. Production producers and workers must read one shared secret from a secret store.
$queueAuthenticator = new HmacNotificationEnvelopeAuthenticator(is_string($queueKey) && $queueKey !== '' ? $queueKey : 'demo-only-notification-queue-key-0123456789');
$handler = new DeliverNotificationHandler($asyncDeliverer, $queueAuthenticator);
$resolver = new class ($handler) implements HandlerResolverInterface {
    public function __construct(private readonly JobHandlerInterface $handler)
    {
    }

    public function resolve(string $handler): JobHandlerInterface
    {
        return $handler === NotificationQueue::DEFAULT_HANDLER ? $this->handler : throw new HandlerResolutionException('Unknown handler.');
    }
};
$driver = new PdoQueueDriver($pdo);
$clock = new GouveaTech\Queues\Clock\SystemClock();
$processor = new QueueProcessor($driver, $resolver, new ExponentialRetryPolicy(3, 0, 0, 0.0),
    new JobMiddlewarePipeline([new CoreExecutionMiddleware(new Container()), new TenantContextMiddleware($scope, $registry)]), $clock, 60);
$queue = new Dispatcher($driver, $processor, $clock);
$notifications = new NotificationQueue($queue, $asyncDeliverer, $queueAuthenticator);
$bruno = NotificationRecipient::create('cliente-bruno', $tenant, 'Bruno Exemplo')->withRoute('sms_gateway_stub', 'stub-1');
$queued = $scope->run($context($tenant), static fn () => $notifications->queue(
    Notification::create('order.shipped', ['order' => 'Q-7'], ['in_app', 'sms_gateway_stub'], $tenant, 'orders'), [$bruno]));
$check('one queue message per channel', count($queued->queued) === 2);
$statuses = [];
while (($result = $queue->processNext('notifications')) !== null) {
    $statuses[] = $result->status->value;
}
sort($statuses); // messages of equal priority and time are reserved in queue order, not in a fixed order
$check('in-app delivered, the busy channel retried once then delivered', $statuses === ['completed', 'completed', 'retry_scheduled'] && $flaky->calls === 2);

// 7. Translated templates: the recipient's locale picks the catalog, with a fallback.
$translator = new Translator(new ArrayCatalogLoader([
    'pt-BR' => ['notifications' => ['order' => ['shipped' => ['subject' => 'Pedido {order} enviado', 'text' => 'Seu pedido {order} saiu para entrega.']]]],
    'en' => ['notifications' => ['order' => ['shipped' => ['subject' => 'Order {order} shipped', 'text' => 'Your order {order} is on its way.']]]],
]), new LocaleContext(), new TranslatorConfig('en', 'en'));
$i18nTemplates = (new TemplateRegistry())->register('order.shipped', '*', new TranslatorTemplate($translator, 'order.shipped', ['order']));
$i18nInbox = new InMemoryInAppStore();
$i18n = new NotificationDispatcher(new NotificationDeliverer(new ChannelRegistry([new InAppChannel($i18nInbox)]), $i18nTemplates, fallbackLocales: ['en']));
$i18n->send(Notification::create('order.shipped', ['order' => 'T-1'], ['in_app']), [
    NotificationRecipient::create('pt', null, 'Carla', 'pt-BR'),
    NotificationRecipient::create('fr', null, 'Denis', 'fr-FR'),
]);
$titles = [];
foreach (['pt', 'fr'] as $id) {
    $titles[] = (new Inbox($i18nInbox))->page(new InboxActor(null, $id))->items[0]->title;
}
$check('translated per locale with fallback', $titles === ['Pedido T-1 enviado', 'Order T-1 shipped']);

$failed = array_keys(array_filter($checks, static fn (bool $ok): bool => !$ok));
echo $failed === [] ? 'demo passed (' . count($checks) . " checks)\n" : 'demo FAILED: ' . implode(', ', $failed) . "\n";
exit($failed === [] ? 0 : 1);
