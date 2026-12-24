<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Notifications\DeliveryId;
use GouveaTech\Notifications\Inbox\InboxOwner;
use GouveaTech\Notifications\Inbox\InboxQuery;
use GouveaTech\Notifications\Inbox\PdoInAppStore;
use GouveaTech\Notifications\Ledger\LedgerState;
use GouveaTech\Notifications\Ledger\PdoDeliveryLedger;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationKind;
use GouveaTech\Notifications\NotificationPriority;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\TenantRef;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The real-process proofs, shared by the SQLite process suite and the MySQL, PostgreSQL and Redis integration
 * suites: each subclass says where the stores and the queue live.
 */
abstract class ProcessScenarios extends TestCase
{
    protected string $dir = '';

    protected string $prefix = '';

    protected PDO $pdo;

    /** @var list<RunningProcess> */
    private array $processes = [];

    /** `sqlite:<file>`, `mysql` or `pgsql`. */
    abstract protected function storeSpec(): string;

    /** `pdo` or `redis`. */
    protected function queueKind(): string
    {
        return 'pdo';
    }

    protected function redisNamespace(): string
    {
        return 'gtn-' . rtrim($this->prefix, '_');
    }

    protected function setUp(): void
    {
        $this->dir = ProcessRig::tempDir('proc');
        foreach (['mail', 'http', 'markers'] as $sub) {
            mkdir($this->dir . '/' . $sub);
        }
        $this->prefix = Databases::prefix();
        $this->pdo = ProcessRig::store($this->storeSpec());
        Databases::install($this->pdo, $this->prefix);
        ProcessRig::installQueue($this->pdo, $this->prefix);
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->kill();
        }
        $this->processes = [];
        Databases::drop($this->pdo, $this->prefix);
        ProcessRig::dropQueue($this->pdo, $this->prefix);
        if ($this->queueKind() === 'redis') {
            $redis = ProcessRig::redis();
            $keys = [$redis, 'keys'];
            $delete = [$redis, 'del'];
            if (is_callable($keys) && is_callable($delete)) {
                foreach ((array) $keys('gouveatech:queues:{' . $this->redisNamespace() . '*') as $key) {
                    $delete($key);
                }
            }
        }
        unset($this->pdo);
        gc_collect_cycles(); // release every SQLite handle so Windows can delete the files
        ProcessRig::removeDir($this->dir);
    }

    private function track(RunningProcess $process): RunningProcess
    {
        $this->processes[] = $process;

        return $process;
    }

    /** @return array<string, string> */
    private function workerEnv(int $smtpPort, int $httpPort, int $offset = 0, string $mode = 'run'): array
    {
        return ['GTN_STORE' => $this->storeSpec(), 'GTN_PREFIX' => $this->prefix, 'GTN_QUEUE' => $this->queueKind(),
            'GTN_REDIS_NAMESPACE' => $this->redisNamespace(), 'GTN_SMTP_PORT' => (string) $smtpPort, 'GTN_HTTP_PORT' => (string) $httpPort,
            'GTN_MARKERS' => $this->dir . '/markers', 'GTN_OFFSET' => (string) $offset, 'GTN_MODE' => $mode];
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function testTwoWorkerProcessesDeliverEveryChannelOnceAndDeadLetterWhatCannotBeDelivered(): void
    {
        $sink = $this->track(ProcessRig::startSink($this->dir . '/mail'));
        $receiver = $this->track(ProcessRig::startReceiver($this->dir . '/http'));
        $producer = ProcessRig::producer($this->pdo, $this->prefix, $this->queueKind(), $this->redisNamespace());
        $tenant = TenantRef::integer(1);
        $notification = Notification::create('order.shipped', ['order' => 'A-1'], ['mail', 'webhook', 'in_app'], $tenant, 'orders',
            NotificationKind::TRANSACTIONAL, NotificationPriority::HIGH);
        $recipients = [];
        foreach (range(1, 8) as $n) {
            $recipient = NotificationRecipient::create('r-ok' . $n, $tenant, 'Cliente ' . $n)->withEmail('ok-' . $n . '@example.test');
            $recipients[] = $n === 2 ? $recipient->withWebhook('flaky') : $recipient->withWebhook('ok');
        }
        $recipients[] = NotificationRecipient::create('r-perm', $tenant, 'Sem Caixa')->withEmail('perm-1@example.test')->withWebhook('bad');
        $recipients[] = NotificationRecipient::create('r-temp', $tenant, 'Caixa Ocupada')->withEmail('temp-1@example.test');
        $recipients[] = NotificationRecipient::create('r-drop', $tenant, 'Conexao Perdida')->withEmail('drop-1@example.test');
        $report = $producer->enqueue($notification, $recipients);
        self::assertCount(31, $report->queued, '11 mail, 9 webhook and 11 in-app deliveries');
        $other = Notification::create('order.shipped', ['order' => 'B-9'], ['in_app'], TenantRef::integer(2), 'orders');
        self::assertCount(1, $producer->enqueue($other, [NotificationRecipient::create('r-ok1', TenantRef::integer(2), 'Outro Cliente')])->queued);

        $workers = [];
        foreach ([1, 2] as $n) {
            $workers[] = $this->track(ProcessRig::startWorker($this->workerEnv($sink->port, $receiver->port), $this->dir . '/worker' . $n));
        }
        foreach ($workers as $worker) {
            self::assertSame(0, $worker->wait(150.0), $worker->errors());
        }
        $stats = array_map(static fn (RunningProcess $w): array => $w->report(), $workers);
        $sum = static function (string $key) use ($stats): int {
            $total = 0;
            foreach ($stats as $report) {
                $values = $report['stats'];
                self::assertIsArray($values);
                $value = $values[$key] ?? 0;
                self::assertIsInt($value);
                $total += $value;
            }

            return $total;
        };
        self::assertSame(28, $sum('jobs_completed'), 'every deliverable message completed exactly once across both workers');
        self::assertSame(4, $sum('jobs_dead_lettered'));
        self::assertSame(3, $sum('jobs_retried'), 'two temporary SMTP refusals and one 503');
        self::assertNotSame($stats[0]['pid'], $stats[1]['pid']);

        // Mail: exactly one stored message per accepted delivery, never one for a refused or a dropped session.
        $mail = ProcessRig::storedMail($this->dir . '/mail');
        $accepted = array_values(array_filter($mail, static fn (string $raw, string $file): bool => !str_starts_with($file, 'dropped-'), ARRAY_FILTER_USE_BOTH));
        self::assertCount(8, $accepted);
        $deliveryIds = [];
        foreach ($accepted as $raw) {
            if (preg_match('/^X-GT-Delivery-Id: ([0-9a-f]{32})\r?$/m', $raw, $m) !== 1) {
                self::fail('A stored message lacks the delivery id header.');
            }
            $deliveryIds[] = $m[1];
            self::assertStringContainsString('Pedido A-1 enviado', $raw);
        }
        self::assertCount(8, array_unique($deliveryIds), 'no delivery was mailed twice');
        self::assertCount(1, array_filter(array_keys($mail), static fn (string $f): bool => str_starts_with($f, 'dropped-')), 'the dropped session was not retried');

        // Webhook: every request signed and verified, one 2xx per endpoint delivery, the 503 retried once.
        $requests = ProcessRig::receivedRequests($this->dir . '/http');
        self::assertNotEmpty($requests);
        foreach ($requests as $request) {
            self::assertTrue($request['verified'], 'every webhook request carried a valid signature');
        }
        $ok = array_filter($requests, static fn (array $r): bool => $r['status'] === 200);
        self::assertCount(8, $ok);
        self::assertCount(8, array_unique(array_column($ok, 'id')));
        self::assertSame([503, 200], array_column(array_values(array_filter($requests, static fn (array $r): bool => $r['path'] === '/flaky')), 'status'));
        self::assertSame([400], array_column(array_values(array_filter($requests, static fn (array $r): bool => $r['path'] === '/bad')), 'status'));

        // Ledger: the shared record says what happened to each delivery.
        $ledger = new PdoDeliveryLedger($this->pdo, $this->prefix);
        $byRecipient = [];
        foreach ($recipients as $recipient) {
            foreach (['mail', 'webhook', 'in_app'] as $channel) {
                if ($recipient->route($channel) !== null) {
                    $entry = $ledger->find(DeliveryId::for($notification, $recipient, $channel));
                    self::assertNotNull($entry, $recipient->id . '/' . $channel);
                    $byRecipient[$recipient->id . '/' . $channel] = $entry->state->value . ':' . (string) $entry->reason;
                }
            }
        }
        self::assertSame('failed:smtp_rejected', $byRecipient['r-perm/mail']);
        self::assertSame('failed:http_400', $byRecipient['r-perm/webhook']);
        self::assertSame('failed:smtp_temporary', $byRecipient['r-temp/mail']);
        self::assertSame('uncertain:smtp_uncertain', $byRecipient['r-drop/mail']);
        self::assertSame('accepted:http_accepted', $byRecipient['r-ok2/webhook']);
        self::assertCount(27, array_filter($byRecipient, static fn (string $s): bool => str_starts_with($s, LedgerState::ACCEPTED->value)));

        // Dead letters and an empty queue.
        self::assertCount(4, $producer->driver->listFailed(ProcessRig::QUEUE));

        // In-app: one item per recipient, isolated by tenant.
        $store = new PdoInAppStore($this->pdo, $this->prefix);
        $now = self::now();
        self::assertSame(1, $store->unreadCount(new InboxOwner($tenant, 'r-ok1'), $now));
        self::assertSame(1, $store->unreadCount(new InboxOwner(TenantRef::integer(2), 'r-ok1'), $now));
        $page = $store->page(new InboxOwner(TenantRef::integer(2), 'r-ok1'), new InboxQuery(), $now);
        self::assertSame('Pedido B-9 enviado', $page->items[0]->title);
        foreach ($recipients as $recipient) {
            self::assertSame(1, $store->unreadCount(new InboxOwner($tenant, $recipient->id), $now));
        }
    }

    public function testAWorkerKilledMidSendIsNeverResentAndEndsUncertain(): void
    {
        $producer = ProcessRig::producer($this->pdo, $this->prefix, $this->queueKind(), $this->redisNamespace());
        $tenant = TenantRef::integer(1);
        $notification = Notification::create('order.shipped', ['order' => 'C-3'], ['slow'], $tenant, 'orders', NotificationKind::TRANSACTIONAL);
        $recipient = NotificationRecipient::create('r-slow', $tenant, 'Cliente Lento')->withRoute('slow', 'device-1');
        self::assertCount(1, $producer->enqueue($notification, [$recipient])->queued);
        $deliveryId = DeliveryId::for($notification, $recipient, 'slow');

        $first = $this->track(ProcessRig::startWorker($this->workerEnv(1, 1), $this->dir . '/first'));
        $log = $this->dir . '/markers/slow.log';
        $deadline = microtime(true) + 60.0;
        while (!is_file($log) && microtime(true) < $deadline) {
            usleep(50_000);
        }
        self::assertFileExists($log, $first->errors());
        $first->kill();
        self::assertSame(LedgerState::SENDING, (new PdoDeliveryLedger($this->pdo, $this->prefix))->find($deliveryId)?->state);

        // A new worker 400 s later: the queue lease (120 s) and the ledger claim (300 s) have both expired.
        $second = $this->track(ProcessRig::startWorker($this->workerEnv(1, 1, 400), $this->dir . '/second'));
        self::assertSame(0, $second->wait(60.0), $second->errors());
        $report = $second->report();
        self::assertIsArray($report['stats']);
        self::assertSame(1, $report['stats']['jobs_dead_lettered'] ?? null);

        $lines = file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        self::assertCount(1, $lines, 'the interrupted send was not repeated');
        self::assertStringStartsWith($deliveryId . ' ', $lines[0]);
        $entry = (new PdoDeliveryLedger($this->pdo, $this->prefix))->find($deliveryId);
        self::assertSame(LedgerState::UNCERTAIN, $entry?->state);
        self::assertSame('interrupted', $entry->reason);
        self::assertCount(1, $producer->driver->listFailed(ProcessRig::QUEUE));
    }

    public function testConcurrentProcessesClaimingOneDeliveryGetExactlyOneClaim(): void
    {
        $deliveryId = str_repeat('ab', 16);
        $start = (int) floor(microtime(true) * 1000) + 1500;
        $contenders = [];
        foreach (range(1, 6) as $n) {
            $contenders[] = $this->track(RunningProcess::start([PHP_BINARY, dirname(__DIR__) . '/Fixtures/claim-race.php', $this->storeSpec(),
                $this->prefix, $deliveryId, (string) $start], $this->dir . '/claim' . $n));
        }
        $results = [];
        foreach ($contenders as $contender) {
            self::assertSame(0, $contender->wait(60.0), $contender->errors());
            $result = $contender->report()['result'] ?? null;
            self::assertIsString($result);
            $results[] = $result;
        }
        sort($results);
        self::assertSame(['busy', 'busy', 'busy', 'busy', 'busy', 'claimed'], $results);
        self::assertSame(LedgerState::SENDING, (new PdoDeliveryLedger($this->pdo, $this->prefix))->find($deliveryId)?->state);
    }
}
