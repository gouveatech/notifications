<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

use GouveaTech\Core\Container\Container;
use GouveaTech\Multitenant\InMemoryTenantRegistry;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Notifications\ChannelRegistry;
use GouveaTech\Notifications\Contract\NotificationChannelInterface;
use GouveaTech\Notifications\Integration\Multitenant\ScopeTenantGuard;
use GouveaTech\Notifications\Integration\Queues\DeliverNotificationHandler;
use GouveaTech\Notifications\Integration\Queues\HmacNotificationEnvelopeAuthenticator;
use GouveaTech\Notifications\Integration\Queues\NotificationQueue;
use GouveaTech\Notifications\Ledger\PdoDeliveryLedger;
use GouveaTech\Notifications\NotificationDeliverer;
use GouveaTech\Notifications\Observer\ObserverDispatcher;
use GouveaTech\Notifications\Preferences\PdoPreferenceStore;
use GouveaTech\Notifications\Template\TemplateRegistry;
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
use PDO;

/**
 * The published gouveatech/queues 0.1.0 wired as an application would: a PDO SQLite queue, Core execution scopes,
 * the tenant middleware with a registry of tenants 1 and 2, three attempts with 10 s to 60 s backoff, and the
 * notification handler with a PDO ledger and preferences in the same database.
 */
final class QueueRig
{
    public readonly PDO $pdo;

    public readonly FixedClock $clock;

    public readonly Container $container;

    public readonly TenantScope $scope;

    public readonly PdoQueueDriver $driver;

    public readonly Dispatcher $queue;

    public readonly NotificationDeliverer $deliverer;

    public readonly NotificationQueue $notifications;

    public readonly HmacNotificationEnvelopeAuthenticator $envelopeAuthenticator;

    public readonly PdoDeliveryLedger $ledger;

    public readonly PdoPreferenceStore $preferences;

    public readonly RecordingObserver $observer;

    private readonly InMemoryTenantRegistry $registry;

    /** @param list<NotificationChannelInterface> $channels */
    public function __construct(array $channels, bool $uncertainToDeadLetter = true, ?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Databases::sqlite();
        Databases::install($this->pdo, 'gtn_');
        PdoQueueSchema::install($this->pdo);
        $this->clock = new FixedClock();
        $this->container = new Container();
        $this->scope = new TenantScope();
        $registry = $this->registry = new InMemoryTenantRegistry([new Tenant(TenantId::fromInteger(1)), new Tenant(TenantId::fromInteger(2))]);
        $this->ledger = new PdoDeliveryLedger($this->pdo);
        $this->preferences = new PdoPreferenceStore($this->pdo, 'gtn_', $this->clock);
        $this->observer = new RecordingObserver();
        $this->envelopeAuthenticator = new HmacNotificationEnvelopeAuthenticator('synthetic-notification-queue-key-for-tests-0123456789');
        $this->deliverer = new NotificationDeliverer(new ChannelRegistry($channels), (new TemplateRegistry())->register('order.shipped', '*', Scenario::template()),
            $this->preferences, $this->ledger, new ObserverDispatcher([$this->observer]), $this->clock, ['pt-BR'], 300, true, new ScopeTenantGuard($this->scope));
        $handler = new DeliverNotificationHandler($this->deliverer, $this->envelopeAuthenticator, $uncertainToDeadLetter);
        $resolver = new class ($handler) implements HandlerResolverInterface {
            public function __construct(private readonly JobHandlerInterface $handler)
            {
            }

            public function resolve(string $handler): JobHandlerInterface
            {
                return $handler === NotificationQueue::DEFAULT_HANDLER ? $this->handler : throw new HandlerResolutionException('Message handler is not registered.');
            }
        };
        $this->driver = new PdoQueueDriver($this->pdo);
        $pipeline = new JobMiddlewarePipeline([new CoreExecutionMiddleware($this->container), new TenantContextMiddleware($this->scope, $registry)]);
        $processor = new QueueProcessor($this->driver, $resolver, new ExponentialRetryPolicy(3, 10, 60, 0.0), $pipeline, $this->clock, 120);
        $this->queue = new Dispatcher($this->driver, $processor, $this->clock);
        $this->notifications = new NotificationQueue($this->queue, $this->deliverer, $this->envelopeAuthenticator);
    }

    /**
     * Runs $operation inside the tenant's scope, as an application request would.
     *
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    public function inTenant(?\GouveaTech\Notifications\TenantRef $tenant, \Closure $operation): mixed
    {
        if ($tenant === null) {
            return $operation();
        }

        return $this->scope->run(\GouveaTech\Multitenant\TenantContext::fromArray(['version' => 1, 'tenant_id' => $tenant->toArray()], $this->registry), $operation);
    }

    /**
     * @param iterable<\GouveaTech\Notifications\NotificationRecipient> $recipients
     */
    public function enqueue(\GouveaTech\Notifications\Notification $notification, iterable $recipients): \GouveaTech\Notifications\Integration\Queues\QueueReport
    {
        return $this->inTenant($notification->tenant, fn () => $this->notifications->queue($notification, $recipients));
    }

    /**
     * Processes every message that is due, moving the clock past each retry delay; returns the processing statuses.
     *
     * @return list<string>
     */
    public function drain(int $maxRounds = 40): array
    {
        $statuses = [];
        $idle = 0;
        for ($round = 0; $round < $maxRounds && $idle < 2; ++$round) {
            $result = $this->queue->processNext('notifications');
            if ($result === null) {
                ++$idle;
                $this->clock->advance(61);
                continue;
            }
            $idle = 0;
            $statuses[] = $result->status->value;
        }

        return $statuses;
    }

    public function pending(): int
    {
        $count = $this->pdo->query("SELECT COUNT(*) FROM gtq_messages WHERE status IN ('ready', 'reserved', 'leased')");

        return $count === false ? 0 : (int) $count->fetchColumn();
    }
}
