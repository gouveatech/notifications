<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Unit;

use GouveaTech\Notifications\Exception\ConfigurationException;
use GouveaTech\Notifications\Integration\Queues\HmacNotificationEnvelopeAuthenticator;
use GouveaTech\Notifications\Integration\Queues\NotificationEnvelope;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\Tests\Support\QueueRig;
use PHPUnit\Framework\TestCase;

final class QueueEnvelopeAuthenticatorTest extends TestCase
{
    private const KEY = 'synthetic-notification-queue-key-for-tests-0123456789';

    public function testEnvelopeSignatureSurvivesJsonStorageAndObjectKeyReordering(): void
    {
        $authenticator = new HmacNotificationEnvelopeAuthenticator(self::KEY);
        $envelope = new NotificationEnvelope(
            Notification::create('order.shipped', ['order' => 'A-1', 'details' => ['qty' => 2]], ['chat']),
            NotificationRecipient::create('u1')->withRoute('chat', 'room'),
            'chat',
        );
        $payload = json_decode(json_encode($envelope->toArray($authenticator), JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $payload = self::reverseObjectKeys($payload);

        $decoded = NotificationEnvelope::fromArray($payload, $authenticator);

        self::assertSame('room', $decoded->recipient->route('chat'));
        self::assertSame('A-1', $decoded->notification->data['order']);
    }

    public function testSignatureFromAnotherKeyIsRejected(): void
    {
        $authenticator = new HmacNotificationEnvelopeAuthenticator(self::KEY);
        $envelope = new NotificationEnvelope(Notification::create('order.shipped', ['order' => 'A-1'], ['chat']),
            NotificationRecipient::create('u1')->withRoute('chat', 'room'), 'chat');

        $this->expectException(\GouveaTech\Notifications\Exception\InvalidNotificationException::class);
        NotificationEnvelope::fromArray($envelope->toArray($authenticator), new HmacNotificationEnvelopeAuthenticator(str_repeat('x', 48)));
    }

    public function testSigningKeyMustBeAtLeastThirtyTwoBytes(): void
    {
        $this->expectException(ConfigurationException::class);
        new HmacNotificationEnvelopeAuthenticator(str_repeat('x', 31));
    }

    public function testSigningKeyIsHiddenAndCannotBeSerialized(): void
    {
        $authenticator = new HmacNotificationEnvelopeAuthenticator(self::KEY);
        ob_start();
        var_dump($authenticator);
        $dump = ob_get_clean();
        self::assertIsString($dump);
        self::assertStringNotContainsString(self::KEY, $dump);

        $this->expectException(\LogicException::class);
        serialize($authenticator);
    }

    public function testAChangedRouteIsDeadLetteredBeforeAnyChannelSend(): void
    {
        $channel = new \GouveaTech\Notifications\Tests\Support\ScriptedChannel('chat');
        $rig = new QueueRig([$channel]);
        $envelope = new NotificationEnvelope(Notification::create('order.shipped', ['order' => 'A-1'], ['chat']),
            NotificationRecipient::create('u1')->withRoute('chat', 'room-original'), 'chat');
        $payload = $envelope->toArray($rig->envelopeAuthenticator);
        $recipientJson = $payload['recipient_json'] ?? null;
        if (!is_string($recipientJson)) {
            throw new \LogicException('Test payload is missing recipient JSON.');
        }
        $recipient = json_decode($recipientJson, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($recipient)) {
            throw new \LogicException('Test recipient JSON must decode to an array.');
        }
        $routes = $recipient['routes'] ?? null;
        if (!is_array($routes)) {
            throw new \LogicException('Test recipient JSON has no routes.');
        }
        $routes['chat'] = 'room-attacker';
        $recipient['routes'] = $routes;
        $payload['recipient_json'] = json_encode($recipient, JSON_THROW_ON_ERROR);
        $rig->driver->enqueue(\GouveaTech\Queues\Envelope::initial(
            new \GouveaTech\Queues\Message('notifications.deliver', $payload, 'notifications'), $rig->clock->now()));

        self::assertSame(['dead_lettered'], $rig->drain());
        self::assertSame([], $channel->deliveries);
    }

    /** @param array<mixed> $value
     *  @return array<mixed>
     */
    private static function reverseObjectKeys(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::reverseObjectKeys($item);
            }
        }
        if (!array_is_list($value)) {
            return array_reverse($value, true);
        }

        return $value;
    }
}
