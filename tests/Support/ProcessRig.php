<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

use GouveaTech\Core\Container\Container;
use GouveaTech\Mailer\Mailer;
use GouveaTech\Mailer\Smtp\Security;
use GouveaTech\Mailer\Smtp\SmtpConfig;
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
use GouveaTech\Notifications\Inbox\PdoInAppStore;
use GouveaTech\Notifications\Integration\Multitenant\ScopeTenantGuard;
use GouveaTech\Notifications\Integration\Queues\DeliverNotificationHandler;
use GouveaTech\Notifications\Integration\Queues\HmacNotificationEnvelopeAuthenticator;
use GouveaTech\Notifications\Integration\Queues\NotificationQueue;
use GouveaTech\Notifications\Ledger\PdoDeliveryLedger;
use GouveaTech\Notifications\NotificationDeliverer;
use GouveaTech\Notifications\Observer\ObserverDispatcher;
use GouveaTech\Notifications\Preferences\PdoPreferenceStore;
use GouveaTech\Notifications\Template\TemplateRegistry;
use GouveaTech\Notifications\TenantRef;
use GouveaTech\Queues\Contract\HandlerResolverInterface;
use GouveaTech\Queues\Contract\JobHandlerInterface;
use GouveaTech\Queues\Contract\QueueDriverInterface;
use GouveaTech\Queues\Dispatcher;
use GouveaTech\Queues\Driver\PdoQueueDriver;
use GouveaTech\Queues\Driver\PdoQueueSchema;
use GouveaTech\Queues\Driver\RedisQueueDriver;
use GouveaTech\Queues\Exception\HandlerResolutionException;
use GouveaTech\Queues\Integration\Multitenant\TenantContextMiddleware;
use GouveaTech\Queues\Middleware\CoreExecutionMiddleware;
use GouveaTech\Queues\Middleware\JobMiddlewarePipeline;
use GouveaTech\Queues\QueueProcessor;
use GouveaTech\Queues\Retry\ExponentialRetryPolicy;
use GouveaTech\Webhook\Delivery\DestinationPolicy;
use GouveaTech\Workers\Contract\ConnectionFactoryInterface;
use GouveaTech\Workers\Integration\Multitenant\TenantScopeGuard;
use GouveaTech\Workers\Runtime\WorkerRuntime;
use GouveaTech\Workers\WorkerFactory;
use GouveaTech\Workers\WorkerOptions;
use PDO;

/**
 * Real processes for the asynchronous proofs: the local SMTP sink, the local webhook receiver (`php -S`) and worker
 * processes built only from the published gouveatech/workers 0.1.0 and gouveatech/queues 0.1.0. A worker is
 * configured through GTN_* environment variables so that the test and the worker build the same services:
 *
 * - GTN_STORE: `sqlite:<file>`, `mysql` or `pgsql` (the last two read NOTIFICATIONS_TEST_<DRIVER>_* like Databases);
 * - GTN_PREFIX: the notification table prefix; the queue table uses the same prefix followed by `q_`;
 * - GTN_QUEUE: `pdo` (same database) or `redis` (NOTIFICATIONS_TEST_REDIS_*, namespace GTN_REDIS_NAMESPACE);
 * - GTN_SMTP_PORT, GTN_HTTP_PORT, GTN_MARKERS, GTN_OFFSET (clock offset in seconds), GTN_MODE (`run` or `drain`).
 *
 * Synthetic data only; every endpoint is on 127.0.0.1.
 */
final class ProcessRig
{
    public const SECRET = 'synthetic-webhook-secret-for-the-test-suite-0123456789';

    private const QUEUE_KEY = 'synthetic-notification-queue-key-for-tests-0123456789';

    public const QUEUE = 'notifications';

    /** A worker holds the "slow" channel's send this long, so the test can kill it mid-send. */
    public const SLOW_SECONDS = 60;

    private function __construct()
    {
    }

    public static function registry(): InMemoryTenantRegistry
    {
        return new InMemoryTenantRegistry([new Tenant(TenantId::fromInteger(1)), new Tenant(TenantId::fromInteger(2))]);
    }

    public static function context(TenantRef $tenant): TenantContext
    {
        return TenantContext::fromArray(['version' => 1, 'tenant_id' => $tenant->toArray()], self::registry());
    }

    public static function envelopeAuthenticator(): HmacNotificationEnvelopeAuthenticator
    {
        return new HmacNotificationEnvelopeAuthenticator(self::QUEUE_KEY);
    }

    public static function store(string $spec): PDO
    {
        if (str_starts_with($spec, 'sqlite:')) {
            return Databases::sqlite(substr($spec, 7));
        }
        if ($spec === 'mysql' || $spec === 'pgsql') {
            return Databases::service($spec);
        }
        throw new \InvalidArgumentException('Unknown store specification.');
    }

    public static function queuePrefix(string $prefix): string
    {
        return $prefix . 'q_';
    }

    public static function installQueue(PDO $pdo, string $prefix): void
    {
        PdoQueueSchema::install($pdo, self::queuePrefix($prefix));
    }

    public static function dropQueue(PDO $pdo, string $prefix): void
    {
        $pdo->exec('DROP TABLE IF EXISTS ' . self::queuePrefix($prefix) . 'messages');
    }

    public static function queueDriver(PDO $pdo, string $prefix, string $kind, string $namespace): QueueDriverInterface
    {
        if ($kind === 'pdo') {
            return new PdoQueueDriver($pdo, self::queuePrefix($prefix));
        }
        if ($kind !== 'redis') {
            throw new \InvalidArgumentException('Unknown queue kind.');
        }

        return new RedisQueueDriver(self::redis(), $namespace, [self::QUEUE]);
    }

    public static function redis(): object
    {
        $class = 'Redis';
        $host = getenv('NOTIFICATIONS_TEST_REDIS_HOST');
        if (!class_exists($class) || !is_string($host) || $host === '') {
            throw new \RuntimeException('The Redis proofs need ext-redis and NOTIFICATIONS_TEST_REDIS_HOST.');
        }
        $redis = new $class();
        $port = getenv('NOTIFICATIONS_TEST_REDIS_PORT');
        call_user_func([$redis, 'connect'], $host, is_string($port) && $port !== '' ? (int) $port : 6379, 3.0);
        $password = getenv('NOTIFICATIONS_TEST_REDIS_PASSWORD');
        if (is_string($password) && $password !== '') {
            call_user_func([$redis, 'auth'], $password);
        }

        return $redis;
    }

    /**
     * The services a worker and a producer share: the four channels, the PDO ledger and preferences, and the tenant
     * guard over $scope.
     */
    public static function deliverer(PDO $pdo, string $prefix, int $smtpPort, int $httpPort, string $markers, OffsetClock $clock, TenantScope $scope): NotificationDeliverer
    {
        $mailer = Mailer::smtp(new SmtpConfig('127.0.0.1', $smtpPort, Security::None, null, null, 3.0, 5.0, 'worker.example.test'));
        $endpoints = new InMemoryWebhookEndpoints();
        foreach (['ok', 'flaky', 'bad'] as $key) {
            $endpoints->register(TenantRef::integer(1), $key, new WebhookEndpoint('http://127.0.0.1:' . $httpPort . '/' . $key, self::SECRET));
        }
        $channels = new ChannelRegistry([
            new MailChannel($mailer, 'avisos@example.test', 'Loja Exemplo'),
            WebhookChannel::forPolicy(new DestinationPolicy(['http://127.0.0.1:' . $httpPort], true, true), $endpoints, 2000, 5000),
            new InAppChannel(new PdoInAppStore($pdo, $prefix), null, $clock),
            self::slowChannel($markers),
        ]);

        return new NotificationDeliverer($channels, (new TemplateRegistry())->register('order.shipped', '*', Scenario::template()),
            new PdoPreferenceStore($pdo, $prefix, $clock), new PdoDeliveryLedger($pdo, $prefix), new ObserverDispatcher([]), $clock,
            ['pt-BR', 'en'], 300, true, new ScopeTenantGuard($scope));
    }

    /** A producer: queues notifications on the same queue the workers consume. */
    public static function producer(PDO $pdo, string $prefix, string $queueKind = 'pdo', string $namespace = 'gtn'): ProducerRig
    {
        $clock = new OffsetClock(0);
        $scope = new TenantScope();
        $deliverer = self::deliverer($pdo, $prefix, 1, 1, sys_get_temp_dir(), $clock, $scope);
        $driver = self::queueDriver($pdo, $prefix, $queueKind, $namespace);
        $authenticator = self::envelopeAuthenticator();
        $resolver = self::resolver(new DeliverNotificationHandler($deliverer, $authenticator));
        $processor = new QueueProcessor($driver, $resolver, new ExponentialRetryPolicy(3, 1, 1, 0.0),
            new JobMiddlewarePipeline([new CoreExecutionMiddleware(new Container()), new TenantContextMiddleware($scope, self::registry())]), $clock, 60);
        $queue = new Dispatcher($driver, $processor, $clock);

        return new ProducerRig(new NotificationQueue($queue, $deliverer, $authenticator), $scope, $driver);
    }

    /**
     * Builds and runs one worker from the GTN_* environment; returns its stop reason and statistics.
     *
     * @return array<string, mixed>
     */
    public static function runWorker(): array
    {
        $env = static fn (string $name, string $default = ''): string => is_string($value = getenv($name)) && $value !== '' ? $value : $default;
        $prefix = $env('GTN_PREFIX', 'gtn_');
        $store = $env('GTN_STORE');
        $queueKind = $env('GTN_QUEUE', 'pdo');
        $namespace = $env('GTN_REDIS_NAMESPACE', 'gtn');
        $clock = new OffsetClock((int) $env('GTN_OFFSET', '0'));
        $scope = new TenantScope();
        $pdo = self::store($store);
        $deliverer = self::deliverer($pdo, $prefix, (int) $env('GTN_SMTP_PORT', '1'), (int) $env('GTN_HTTP_PORT', '1'), $env('GTN_MARKERS'), $clock, $scope);
        $connections = new class ($store, $prefix, $queueKind, $namespace) implements ConnectionFactoryInterface {
            public function __construct(private readonly string $store, private readonly string $prefix, private readonly string $kind, private readonly string $namespace)
            {
            }

            public function connect(): QueueDriverInterface
            {
                return ProcessRig::queueDriver(ProcessRig::store($this->store), $this->prefix, $this->kind, $this->namespace);
            }
        };
        $factory = new WorkerFactory($connections, self::resolver(new DeliverNotificationHandler($deliverer, self::envelopeAuthenticator())), new ExponentialRetryPolicy(3, 1, 1, 0.0),
            new JobMiddlewarePipeline([new CoreExecutionMiddleware(new Container()), new TenantContextMiddleware($scope, self::registry())]),
            new WorkerRuntime($clock), [new TenantScopeGuard($scope)]);
        $worker = $factory->create(new WorkerOptions([self::QUEUE], leaseSeconds: 120, maxRuntimeSeconds: 120, maxIdleSeconds: 3,
            idleMinMilliseconds: 50, idleMaxMilliseconds: 200));
        $result = $env('GTN_MODE', 'run') === 'drain' ? $worker->drain() : $worker->run();

        return ['pid' => getmypid(), 'reason' => $result->reason->value, 'stats' => $result->stats->toArray()];
    }

    private static function resolver(JobHandlerInterface $handler): HandlerResolverInterface
    {
        return new class ($handler) implements HandlerResolverInterface {
            public function __construct(private readonly JobHandlerInterface $handler)
            {
            }

            public function resolve(string $handler): JobHandlerInterface
            {
                return $handler === NotificationQueue::DEFAULT_HANDLER ? $this->handler : throw new HandlerResolutionException('Message handler is not registered.');
            }
        };
    }

    /** Writes "<delivery id> <pid>" to slow.log, then holds the send so the test can kill the process. */
    private static function slowChannel(string $markers): NotificationChannelInterface
    {
        return new class ($markers) implements NotificationChannelInterface {
            public function __construct(private readonly string $markers)
            {
            }

            public function name(): string
            {
                return 'slow';
            }

            public function send(ChannelDelivery $delivery): ChannelOutcome
            {
                file_put_contents($this->markers . '/slow.log', $delivery->deliveryId . ' ' . getmypid() . "\n", FILE_APPEND | LOCK_EX);
                sleep(ProcessRig::SLOW_SECONDS);

                return ChannelOutcome::accepted('slow_done');
            }
        };
    }

    /* ---------------------------------------------------------------- processes */

    public static function tempDir(string $name): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gtn-' . $name . '-' . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create a temporary directory.');
        }

        return $dir;
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /** Starts the SMTP sink and returns it with its port. */
    public static function startSink(string $dir): RunningProcess
    {
        $process = RunningProcess::start([PHP_BINARY, dirname(__DIR__) . '/Fixtures/smtp-sink.php', $dir], $dir . '/sink', [], true);
        $line = $process->readLine(10.0);
        if ($line === null || preg_match('/\A\d+\z/', $line) !== 1) {
            $process->stop();
            throw new \RuntimeException('The SMTP sink did not start.');
        }
        $process->port = (int) $line;

        return $process;
    }

    /** Starts `php -S` with the receiver router on a free port and waits until it accepts connections. */
    public static function startReceiver(string $dir): RunningProcess
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            throw new \RuntimeException('Cannot find a free port.');
        }
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $process = RunningProcess::start([PHP_BINARY, '-S', '127.0.0.1:' . $port, dirname(__DIR__) . '/Fixtures/webhook-receiver.php'],
            $dir . '/receiver', ['GTN_RECEIVER_DIR' => $dir, 'GTN_RECEIVER_SECRET' => self::SECRET]);
        $process->port = $port;
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 0.5);
            if ($socket !== false) {
                fclose($socket);

                return $process;
            }
            usleep(100_000);
        }
        $process->stop();
        throw new \RuntimeException('The webhook receiver did not start.');
    }

    /** @param array<string, string> $env GTN_* settings for the worker */
    public static function startWorker(array $env, string $logPrefix): RunningProcess
    {
        return RunningProcess::start([PHP_BINARY, dirname(__DIR__) . '/Fixtures/worker.php'], $logPrefix, $env);
    }

    /**
     * The requests the receiver logged.
     *
     * @return list<array{path: string, id: string, verified: bool, status: int, body: mixed}>
     */
    public static function receivedRequests(string $dir): array
    {
        $file = $dir . '/requests.log';
        if (!is_file($file)) {
            return [];
        }
        $requests = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true);
            if (is_array($entry) && is_string($entry['path'] ?? null) && is_string($entry['id'] ?? null) && is_bool($entry['verified'] ?? null) && is_int($entry['status'] ?? null)) {
                $requests[] = ['path' => $entry['path'], 'id' => $entry['id'], 'verified' => $entry['verified'], 'status' => $entry['status'], 'body' => $entry['body'] ?? null];
            }
        }

        return $requests;
    }

    /**
     * The messages the sink stored, as raw RFC 5322 text keyed by file name.
     *
     * @return array<string, string>
     */
    public static function storedMail(string $dir): array
    {
        $mail = [];
        foreach (glob($dir . '/*.eml') ?: [] as $file) {
            $mail[basename($file)] = (string) file_get_contents($file);
        }
        ksort($mail);

        return $mail;
    }
}
