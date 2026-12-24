<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Unit;

use GouveaTech\Notifications\ChannelOutcome;
use GouveaTech\Notifications\DeliveryId;
use GouveaTech\Notifications\Exception\ConfigurationException;
use GouveaTech\Notifications\Integration\Queues\DeliverNotificationHandler;
use GouveaTech\Notifications\Integration\Queues\DeliveryDeferredException;
use GouveaTech\Notifications\Integration\Queues\NotificationEnvelope;
use GouveaTech\Notifications\Integration\Queues\HmacNotificationEnvelopeAuthenticator;
use GouveaTech\Notifications\Integration\Queues\PermanentDeliveryException;
use GouveaTech\Notifications\Integration\Queues\RetryableDeliveryException;
use GouveaTech\Notifications\Integration\Queues\UncertainDeliveryException;
use GouveaTech\Notifications\Ledger\LedgerState;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationDeliverer;
use GouveaTech\Notifications\NotificationKind;
use GouveaTech\Notifications\NotificationPriority;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\TenantRef;
use GouveaTech\Notifications\ChannelRegistry;
use GouveaTech\Notifications\Template\TemplateRegistry;
use GouveaTech\Notifications\Tests\Support\QueueRig;
use GouveaTech\Notifications\Tests\Support\ScriptedChannel;
use GouveaTech\Queues\Envelope;
use GouveaTech\Queues\Message;
use GouveaTech\Queues\TenantIdentity;
use PHPUnit\Framework\TestCase;

final class QueuedDeliveryTest extends TestCase
{
    /** @param list<string> $channels */
    private static function notification(array $channels, ?TenantRef $tenant, NotificationKind $kind = NotificationKind::OPTIONAL): Notification
    {
        return Notification::create('order.shipped', ['order' => 'A-1'], $channels, $tenant, 'orders', $kind, NotificationPriority::HIGH);
    }

    private static function recipient(string $id, ?TenantRef $tenant): NotificationRecipient
    {
        return NotificationRecipient::create($id, $tenant, 'Ana')->withRoute('chat', 'room')->withRoute('push', 'device');
    }

    /** @return list<array{string, string}> failure type and message id */
    private static function failed(QueueRig $rig): array
    {
        return array_map(static fn ($f): array => [$f->failure->type, $f->envelope->message->id], $rig->queue->failed()->listFailed('notifications'));
    }

    public function testEachChannelIsQueuedRetriedAndDeadLetteredOnItsOwn(): void
    {
        $chat = new ScriptedChannel('chat');
        $push = new ScriptedChannel('push', [ChannelOutcome::failed('provider_down', true)]);
        $rig = new QueueRig([$chat, $push]);
        $tenant = TenantRef::integer(1);
        $report = $rig->enqueue(self::notification(['chat', 'push'], $tenant), [self::recipient('u1', $tenant), self::recipient('u2', $tenant)]);

        self::assertCount(4, $report->queued);
        self::assertSame([], $report->skipped);
        $statuses = $rig->drain();
        self::assertCount(2, $chat->deliveries, 'chat is delivered once per recipient, never repeated by the push retries');
        self::assertCount(6, $push->deliveries, 'push is attempted three times per recipient');
        $attempts = array_map(static fn ($d): int => $d->attempt, $push->deliveries);
        sort($attempts);
        self::assertSame([1, 1, 2, 2, 3, 3], $attempts);
        self::assertSame(2, count(array_filter($statuses, static fn (string $s): bool => $s === 'dead_lettered')));
        self::assertSame([RetryableDeliveryException::class, RetryableDeliveryException::class], array_column(self::failed($rig), 0));
        self::assertSame(0, $rig->container->activeScopeCount(), 'Core job scopes are closed after every job, including failed ones');
        self::assertNull($rig->scope->current(), 'the tenant scope is restored after every job');
        $entry = $rig->ledger->find($report->queued[1]->deliveryId);
        self::assertSame([LedgerState::FAILED, 3], [$entry?->state, $entry?->attempts]);
    }

    public function testFailedQueuedDeliveryRecoversThroughTheDeadLetterQueue(): void
    {
        $push = new ScriptedChannel('push', [ChannelOutcome::failed('down', true), ChannelOutcome::failed('down', true), ChannelOutcome::failed('down', true), ChannelOutcome::accepted()]);
        $rig = new QueueRig([$push]);
        $report = $rig->enqueue(self::notification(['push'], null), [self::recipient('u1', null)]);
        $rig->drain();
        $failed = self::failed($rig);
        self::assertCount(1, $failed);

        self::assertTrue($rig->queue->failed()->retryFailed($failed[0][1], $rig->clock->now(), 'notifications'));
        self::assertSame(['completed'], $rig->drain());
        self::assertSame(LedgerState::ACCEPTED, $rig->ledger->find($report->queued[0]->deliveryId)?->state);
        self::assertCount(4, $push->deliveries);
    }

    public function testPermanentAndUncertainOutcomesGoStraightToTheDeadLetterQueue(): void
    {
        $chat = new ScriptedChannel('chat', [ChannelOutcome::failed('rejected', false)]);
        $push = new ScriptedChannel('push', [ChannelOutcome::uncertain('timeout')]);
        $rig = new QueueRig([$chat, $push]);
        $rig->enqueue(self::notification(['chat', 'push'], null), [self::recipient('u1', null)]);

        self::assertSame(['dead_lettered', 'dead_lettered'], $rig->drain());
        $failures = array_column(self::failed($rig), 1, 0);
        ksort($failures);
        self::assertSame([PermanentDeliveryException::class, UncertainDeliveryException::class], array_keys($failures));
        self::assertCount(1, $chat->deliveries);
        self::assertCount(1, $push->deliveries);

        // An operator retry of the uncertain message does not resend it: the ledger still says uncertain.
        $uncertainId = $failures[UncertainDeliveryException::class];
        $rig->queue->failed()->retryFailed($uncertainId, $rig->clock->now(), 'notifications');
        $rig->drain();
        self::assertCount(1, $push->deliveries);
    }

    public function testUncertainCanBeAcknowledgedInsteadOfDeadLettered(): void
    {
        $push = new ScriptedChannel('push', [ChannelOutcome::uncertain('timeout')]);
        $rig = new QueueRig([$push], false);
        $rig->enqueue(self::notification(['push'], null), [self::recipient('u1', null)]);

        self::assertSame(['completed'], $rig->drain());
        self::assertSame([], self::failed($rig));
        self::assertSame(['notification.failed'], array_values(array_filter($rig->observer->names(), static fn (string $n): bool => $n === 'notification.failed')));
    }

    public function testQueueingTwiceAndRedeliveringNeverSendsTwice(): void
    {
        $chat = new ScriptedChannel('chat');
        $rig = new QueueRig([$chat]);
        $tenant = TenantRef::integer(2);
        $notification = self::notification(['chat'], $tenant);
        $first = $rig->enqueue($notification, [self::recipient('u1', $tenant)]);
        $second = $rig->enqueue($notification, [self::recipient('u1', $tenant)]);
        self::assertFalse($first->queued[0]->duplicate);
        self::assertTrue($second->queued[0]->duplicate, 'the delivery id is the queue idempotency key');

        // A second message for the same delivery (for example from another dispatcher instance) is acknowledged without sending.
        $envelope = new NotificationEnvelope($notification, self::recipient('u1', $tenant), 'chat');
        $rig->driver->enqueue(Envelope::initial(new Message('notifications.deliver', $envelope->toArray($rig->envelopeAuthenticator), 'notifications', 3, null, [],
            new TenantIdentity('integer', '2')), $rig->clock->now()));
        self::assertSame(['completed', 'completed'], $rig->drain());
        self::assertCount(1, $chat->deliveries);
        self::assertContains('already_delivered', array_map(static fn ($e): string => (string) ($e->context()['reason'] ?? ''), $rig->observer->events));
    }

    public function testPreferencesAreCheckedAgainAtDeliveryTime(): void
    {
        $chat = new ScriptedChannel('chat');
        $rig = new QueueRig([$chat]);
        $tenant = TenantRef::integer(1);
        $rig->enqueue(self::notification(['chat'], $tenant), [self::recipient('u1', $tenant)]);
        $rig->preferences->set($tenant, 'u1', 'orders', 'chat', false);

        self::assertSame(['completed'], $rig->drain());
        self::assertSame([], $chat->deliveries);
    }

    /** @return iterable<string, array{\Closure(array<string, mixed>): array<string, mixed>, ?TenantIdentity}> */
    public static function hostilePayloads(): iterable
    {
        $tenantTwo = new TenantIdentity('integer', '2');
        yield 'payload tenant differs from the queue tenant' => [self::unchangedPayload(...), $tenantTwo];
        yield 'recipient swapped, delivery id kept' => [self::swapRecipient(...), new TenantIdentity('integer', '1')];
        yield 'channel swapped' => [self::swapChannel(...), new TenantIdentity('integer', '1')];
        yield 'recipient route changed with delivery id kept' => [self::changeRoute(...), new TenantIdentity('integer', '1')];
        yield 'notification data changed with delivery id kept' => [self::changeData(...), new TenantIdentity('integer', '1')];
        yield 'policy kind changed with delivery id kept' => [self::changeKind(...), new TenantIdentity('integer', '1')];
        yield 'signature removed' => [self::removeSignature(...), new TenantIdentity('integer', '1')];
        yield 'unknown version' => [self::changeVersion(...), new TenantIdentity('integer', '1')];
        yield 'extra field' => [self::addExtraField(...), new TenantIdentity('integer', '1')];
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    private static function unchangedPayload(array $data): array
    {
        return $data;
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    private static function swapRecipient(array $data): array
    {
        $data['recipient_json'] = json_encode(NotificationRecipient::create('attacker', TenantRef::integer(1))->withRoute('chat', 'room')->toArray(), JSON_THROW_ON_ERROR);

        return $data;
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    private static function swapChannel(array $data): array
    {
        $data['channel'] = 'push';

        return $data;
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    private static function changeRoute(array $data): array
    {
        $recipient = self::decodeObject(self::stringField($data, 'recipient_json'));
        $routes = $recipient['routes'] ?? null;
        if (!is_array($routes)) {
            throw new \LogicException('Test recipient JSON has no routes.');
        }
        $routes['chat'] = 'attacker-room';
        $recipient['routes'] = $routes;
        $data['recipient_json'] = json_encode($recipient, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return $data;
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    private static function changeData(array $data): array
    {
        $notification = self::decodeObject(self::stringField($data, 'notification_json'));
        $notificationData = $notification['data'] ?? null;
        if (!is_array($notificationData)) {
            throw new \LogicException('Test notification JSON has no data.');
        }
        $notificationData['order'] = 'attacker-order';
        $notification['data'] = $notificationData;
        $data['notification_json'] = json_encode($notification, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return $data;
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    private static function changeKind(array $data): array
    {
        $notification = self::decodeObject(self::stringField($data, 'notification_json'));
        $notification['kind'] = NotificationKind::TRANSACTIONAL->value;
        $data['notification_json'] = json_encode($notification, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return $data;
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    private static function removeSignature(array $data): array
    {
        unset($data['signature']);

        return $data;
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    private static function changeVersion(array $data): array
    {
        $data['version'] = 3;

        return $data;
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    private static function addExtraField(array $data): array
    {
        $data['handler_class'] = 'Evil';

        return $data;
    }

    /** @param array<mixed> $data */
    private static function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value)) {
            throw new \LogicException('Test payload field is not a string.');
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private static function decodeObject(string $json): array
    {
        $value = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new \LogicException('Test JSON value is not an array.');
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \LogicException('Test JSON object has a non-string key.');
            }
            $result[$key] = $item;
        }

        return $result;
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $tamper */
    #[\PHPUnit\Framework\Attributes\DataProvider('hostilePayloads')]
    public function testHostilePayloadsAreDeadLetteredWithoutSending(\Closure $tamper, ?TenantIdentity $queueTenant): void
    {
        $chat = new ScriptedChannel('chat');
        $rig = new QueueRig([$chat, new ScriptedChannel('push')]);
        $tenant = TenantRef::integer(1);
        $envelope = new NotificationEnvelope(self::notification(['chat'], $tenant), self::recipient('u1', $tenant), 'chat');
        $rig->driver->enqueue(Envelope::initial(new Message('notifications.deliver', $tamper($envelope->toArray($rig->envelopeAuthenticator)), 'notifications', 3, null, [], $queueTenant), $rig->clock->now()));

        self::assertSame(['dead_lettered'], $rig->drain());
        self::assertSame([PermanentDeliveryException::class], array_column(self::failed($rig), 0));
        self::assertSame([], $chat->deliveries);
    }

    public function testDeferredWhenAnotherWorkerHoldsTheClaim(): void
    {
        $chat = new ScriptedChannel('chat');
        $rig = new QueueRig([$chat]);
        $notification = self::notification(['chat'], null);
        $rig->ledger->claim(DeliveryId::for($notification, self::recipient('u1', null), 'chat'), $rig->clock->now(), 300);
        $envelope = new NotificationEnvelope($notification, self::recipient('u1', null), 'chat');
        $handler = new DeliverNotificationHandler($rig->deliverer, $rig->envelopeAuthenticator);

        $this->expectException(DeliveryDeferredException::class);
        $payload = $envelope->toArray($rig->envelopeAuthenticator);
        $handler->handle(new \GouveaTech\Queues\JobContext(Envelope::initial(new Message('notifications.deliver', $payload), $rig->clock->now())), $payload);
    }

    public function testTheHandlerNeedsASharedLedger(): void
    {
        $this->expectException(ConfigurationException::class);
        new DeliverNotificationHandler(new NotificationDeliverer(new ChannelRegistry(), new TemplateRegistry()), new HmacNotificationEnvelopeAuthenticator('synthetic-notification-queue-key-for-tests-0123456789'));
    }

    public function testQueueMessagesCarryTenantPriorityAndNoContent(): void
    {
        $rig = new QueueRig([new ScriptedChannel('chat')]);
        $tenant = TenantRef::integer(1);
        $notification = Notification::create('order.shipped', ['order' => 'A-1'], ['chat'], $tenant, 'orders', NotificationKind::OPTIONAL, NotificationPriority::URGENT);
        $rig->enqueue($notification, [self::recipient('u1', $tenant)]);
        $statement = $rig->pdo->query('SELECT priority, payload FROM gtq_messages');
        self::assertNotFalse($statement);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        self::assertIsArray($row);
        self::assertContains($row['priority'], [9, '9']);
        self::assertIsString($row['payload']);
        self::assertStringNotContainsString('saiu para entrega', $row['payload'], 'rendered content is never queued');
        $document = self::decodeObject($row['payload']);
        $message = $document['message'] ?? null;
        if (!is_array($message)) {
            throw new \LogicException('Stored test message has no message object.');
        }
        $payload = $message['payload'] ?? null;
        if (!is_array($payload)) {
            throw new \LogicException('Stored test message has no payload.');
        }
        $notification = self::decodeObject(self::stringField($payload, 'notification_json'));
        self::assertSame(['type' => 'integer', 'value' => '1'], $notification['tenant']);
    }

    public function testMaximumValidNotificationDataDepthSurvivesTheQueueEnvelope(): void
    {
        $value = 'depth-ok';
        for ($depth = 0; $depth < 14; ++$depth) {
            $value = ['nested' => $value];
        }
        $chat = new ScriptedChannel('chat');
        $rig = new QueueRig([$chat]);
        $notification = Notification::create('order.shipped', ['order' => 'A-1', 'nested' => $value], ['chat']);

        $rig->enqueue($notification, [self::recipient('u1', null)]);

        self::assertSame(['completed'], $rig->drain());
        self::assertCount(1, $chat->deliveries);
    }
}
