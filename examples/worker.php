<?php

declare(strict_types=1);

/**
 * A notification worker with gouveatech/workers 0.1.0: queues two in-app notifications on a SQLite file, then
 * drains the queue with a Worker (Core scopes, tenant middleware, tenant isolation guard), as a long-running
 * process would after `php worker.php` under a process supervisor. Synthetic data only.
 *
 * Run: php examples/worker.php
 */

// From a clone (vendor/ next to examples/) or from an installed package (vendor/gouveatech/notifications/examples/).
foreach ([dirname(__DIR__) . '/vendor/autoload.php', dirname(__DIR__, 3) . '/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

use GouveaTech\Core\Container\Container;
use GouveaTech\Multitenant\InMemoryTenantRegistry;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Notifications\Channel\InApp\InAppChannel;
use GouveaTech\Notifications\ChannelRegistry;
use GouveaTech\Notifications\Inbox\InboxOwner;
use GouveaTech\Notifications\Inbox\PdoInAppStore;
use GouveaTech\Notifications\Integration\Multitenant\ScopeTenantGuard;
use GouveaTech\Notifications\Integration\Queues\DeliverNotificationHandler;
use GouveaTech\Notifications\Integration\Queues\HmacNotificationEnvelopeAuthenticator;
use GouveaTech\Notifications\Integration\Queues\NotificationQueue;
use GouveaTech\Notifications\Ledger\PdoDeliveryLedger;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationDeliverer;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\Persistence\PdoNotificationSchema;
use GouveaTech\Notifications\Template\PlaceholderTemplate;
use GouveaTech\Notifications\Template\TemplateRegistry;
use GouveaTech\Notifications\TenantRef;
use GouveaTech\Queues\Clock\SystemClock;
use GouveaTech\Queues\Contract\HandlerResolverInterface;
use GouveaTech\Queues\Contract\JobHandlerInterface;
use GouveaTech\Queues\Contract\QueueDriverInterface;
use GouveaTech\Queues\Dispatcher;
use GouveaTech\Queues\Driver\PdoQueueDriver;
use GouveaTech\Queues\Driver\PdoQueueSchema;
use GouveaTech\Queues\Exception\HandlerResolutionException;
use GouveaTech\Queues\Integration\Multitenant\TenantContextMiddleware;
use GouveaTech\Queues\Middleware\CoreExecutionMiddleware;
use GouveaTech\Queues\Middleware\JobMiddlewarePipeline;
use GouveaTech\Queues\QueueProcessor;
use GouveaTech\Queues\Retry\ExponentialRetryPolicy;
use GouveaTech\Workers\Contract\ConnectionFactoryInterface;
use GouveaTech\Workers\Integration\Multitenant\TenantScopeGuard;
use GouveaTech\Workers\WorkerFactory;
use GouveaTech\Workers\WorkerOptions;

$file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gtn-example-' . bin2hex(random_bytes(4)) . '.sqlite';
$connect = static fn (): PDO => new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo = $connect();
PdoNotificationSchema::install($pdo); // a deployment step, never run during requests
PdoQueueSchema::install($pdo);

$tenant = TenantRef::integer(1);
$scope = new TenantScope();
$registry = new InMemoryTenantRegistry([new Tenant(TenantId::fromInteger(1))]);
$inbox = new PdoInAppStore($pdo);
$deliverer = new NotificationDeliverer(
    new ChannelRegistry([new InAppChannel($inbox)]),
    (new TemplateRegistry())->register('invoice.ready', '*', new PlaceholderTemplate('Fatura {{ number }} disponível', 'A fatura {{ number }} já pode ser consultada.')),
    null,
    new PdoDeliveryLedger($pdo), // shared by every worker: the idempotency record
    tenantGuard: new ScopeTenantGuard($scope),
);
$queueKey = getenv('GTN_NOTIFICATION_QUEUE_KEY');
// This fallback is only for the local example. Production producers and workers must read one shared secret from a secret store.
$queueAuthenticator = new HmacNotificationEnvelopeAuthenticator(is_string($queueKey) && $queueKey !== '' ? $queueKey : 'demo-only-notification-queue-key-0123456789');
$resolver = new class (new DeliverNotificationHandler($deliverer, $queueAuthenticator)) implements HandlerResolverInterface {
    public function __construct(private readonly JobHandlerInterface $handler)
    {
    }

    public function resolve(string $handler): JobHandlerInterface
    {
        return $handler === NotificationQueue::DEFAULT_HANDLER ? $this->handler : throw new HandlerResolutionException('Unknown handler.');
    }
};
$pipeline = new JobMiddlewarePipeline([new CoreExecutionMiddleware(new Container()), new TenantContextMiddleware($scope, $registry)]);
$retry = new ExponentialRetryPolicy(5, 10, 300, 0.2);

// The web request side: queue inside the tenant's validated scope.
$driver = new PdoQueueDriver($pdo);
$queue = new NotificationQueue(new Dispatcher($driver, new QueueProcessor($driver, $resolver, $retry, $pipeline, new SystemClock(), 60), new SystemClock()), $deliverer, $queueAuthenticator);
$context = TenantContext::fromArray(['version' => 1, 'tenant_id' => $tenant->toArray()], $registry);
$scope->run($context, static function () use ($queue, $tenant): void {
    foreach (['F-2026-001', 'F-2026-002'] as $number) {
        $queue->queue(Notification::create('invoice.ready', ['number' => $number], ['in_app'], $tenant, 'billing'),
            [NotificationRecipient::create('cliente-ana', $tenant, 'Ana Exemplo')]);
    }
});

// The worker process side.
$connections = new class ($connect) implements ConnectionFactoryInterface {
    public function __construct(private readonly Closure $connect)
    {
    }

    public function connect(): QueueDriverInterface
    {
        $pdo = ($this->connect)();
        assert($pdo instanceof PDO);

        return new PdoQueueDriver($pdo);
    }
};
$worker = (new WorkerFactory($connections, $resolver, $retry, $pipeline, null, [new TenantScopeGuard($scope)]))
    ->create(new WorkerOptions(['notifications'], leaseSeconds: 120));
$result = $worker->drain();

$unread = $inbox->unreadCount(new InboxOwner($tenant, 'cliente-ana'), new DateTimeImmutable('now', new DateTimeZone('UTC')));
echo 'worker stopped: ', $result->reason->value, ', completed: ', $result->stats->jobsCompleted, ', unread in the inbox: ', $unread, PHP_EOL;
// Close every connection before removing the database: Windows cannot delete a file that is still open.
unset($pdo, $inbox, $driver, $queue, $deliverer, $resolver, $pipeline, $worker, $connections);
gc_collect_cycles();
if (is_file($file) && !unlink($file)) {
    fwrite(STDERR, "could not remove the example database\n");
}
exit($result->stats->jobsCompleted === 2 && $unread === 2 ? 0 : 1);
