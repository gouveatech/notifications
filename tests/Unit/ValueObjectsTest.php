<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Unit;

use GouveaTech\Notifications\DeliveryId;
use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Locale;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationKind;
use GouveaTech\Notifications\NotificationMessage;
use GouveaTech\Notifications\NotificationPriority;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\TenantRef;
use GouveaTech\Notifications\Validation\JsonData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValueObjectsTest extends TestCase
{
    public function testNotificationRoundTripsThroughPlainData(): void
    {
        $notification = Notification::create('order.shipped', ['order' => 'A-1001', 'items' => [['sku' => 'X', 'qty' => 2]], 'total' => 10.5],
            ['mail', 'in_app'], TenantRef::integer(42), 'orders', NotificationKind::TRANSACTIONAL, NotificationPriority::HIGH);
        $data = json_decode(JsonData::encode($notification->toArray()), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $copy = Notification::fromArray($data);

        self::assertSame($notification->toArray(), $copy->toArray());
        self::assertSame(NotificationKind::TRANSACTIONAL, $copy->kind);
        self::assertTrue(TenantRef::integer(42)->equals($copy->tenant));
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $notification->id);
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function invalidNotifications(): iterable
    {
        yield 'type with uppercase' => [static fn () => Notification::create('Order.Shipped', [], ['mail'])];
        yield 'type with spaces' => [static fn () => Notification::create('order shipped', [], ['mail'])];
        yield 'no channels' => [static fn () => Notification::create('order.shipped', [], [])];
        yield 'duplicate channels' => [static fn () => Notification::create('order.shipped', [], ['mail', 'mail'])];
        yield 'too many channels' => [static fn () => Notification::create('order.shipped', [], ['a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'a7', 'a8', 'a9'])];
        yield 'hostile channel name' => [static fn () => Notification::create('order.shipped', [], ["mail\r\nX: y"])];
        yield 'data as a list' => [static fn () => Notification::fromArray(['id' => '0f1e2d3c-4b5a-4968-8776-5a4b3c2d1e0f', 'type' => 'a', 'category' => 'b',
            'kind' => 'optional', 'priority' => 'normal', 'data' => ['x', 'y'], 'channels' => ['mail'], 'tenant' => null, 'created_at_ms' => 1])];
        yield 'object in data' => [static fn () => Notification::create('order.shipped', ['x' => new \stdClass()], ['mail'])];
        yield 'closure in data' => [static fn () => Notification::create('order.shipped', ['x' => static fn () => 1], ['mail'])];
        yield 'non finite number' => [static fn () => Notification::create('order.shipped', ['x' => INF], ['mail'])];
        yield 'invalid UTF-8' => [static fn () => Notification::create('order.shipped', ['x' => "\xC3\x28"], ['mail'])];
        yield 'too deep' => [static fn () => Notification::create('order.shipped', ['x' => self::nest(20)], ['mail'])];
        yield 'too many nodes' => [static fn () => Notification::create('order.shipped', ['x' => range(1, 2_100)], ['mail'])];
        yield 'too large' => [static fn () => Notification::create('order.shipped', ['x' => str_repeat('a', 33_000)], ['mail'])];
        yield 'bad id' => [static fn () => Notification::create('order.shipped', [], ['mail'], id: '1 OR 1=1')];
        yield 'unknown kind' => [static fn () => Notification::fromArray(['id' => '0f1e2d3c-4b5a-4968-8776-5a4b3c2d1e0f', 'type' => 'a', 'category' => 'b',
            'kind' => 'marketing', 'priority' => 'normal', 'data' => [], 'channels' => ['mail'], 'tenant' => null, 'created_at_ms' => 1])];
        yield 'extra field' => [static fn () => Notification::fromArray(['id' => '0f1e2d3c-4b5a-4968-8776-5a4b3c2d1e0f', 'type' => 'a', 'category' => 'b',
            'kind' => 'optional', 'priority' => 'normal', 'data' => [], 'channels' => ['mail'], 'tenant' => null, 'created_at_ms' => 1, 'handler' => 'x'])];
    }

    /** @param \Closure(): mixed $build */
    #[DataProvider('invalidNotifications')]
    public function testInvalidNotificationsAreRefused(\Closure $build): void
    {
        $this->expectException(InvalidNotificationException::class);
        $build();
    }

    public function testRecipientRoutesAndValidation(): void
    {
        $recipient = NotificationRecipient::create('user-7', TenantRef::text('acme'), 'Ana Souza', 'pt_br')
            ->withEmail('ana@example.org')->withWebhook('erp')->withRoute('chat', 'room:42');

        self::assertSame('pt-BR', $recipient->locale);
        self::assertSame('ana@example.org', $recipient->route('mail'));
        self::assertSame('user-7', $recipient->route('in_app'));
        self::assertSame('erp', $recipient->route('webhook'));
        self::assertNull($recipient->route('sms'));
        self::assertSame($recipient->toArray(), NotificationRecipient::fromArray($recipient->toArray())->toArray());
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function invalidRecipients(): iterable
    {
        yield 'header injection in email' => [static fn () => NotificationRecipient::create('u1')->withEmail("ana@example.org\r\nBcc: x@example.net")];
        yield 'two addresses' => [static fn () => NotificationRecipient::create('u1')->withEmail('a@example.org, b@example.org')];
        yield 'name with line break' => [static fn () => NotificationRecipient::create('u1', null, "Ana\nBcc: x")];
        yield 'id with spaces' => [static fn () => NotificationRecipient::create('user 1')];
        yield 'id with SQL' => [static fn () => NotificationRecipient::create("1' OR '1'='1")];
        yield 'webhook URL instead of key' => [static fn () => NotificationRecipient::create('u1')->withWebhook('http://169.254.169.254/latest')];
        yield 'bad locale' => [static fn () => NotificationRecipient::create('u1', null, '', '../../etc')];
    }

    /** @param \Closure(): mixed $build */
    #[DataProvider('invalidRecipients')]
    public function testInvalidRecipientsAreRefused(\Closure $build): void
    {
        $this->expectException(InvalidNotificationException::class);
        $build();
    }

    public function testTenantReferencesAndKeys(): void
    {
        self::assertSame('none', TenantRef::key(null));
        self::assertSame('integer:7', TenantRef::key(TenantRef::integer(7)));
        self::assertSame('text:acme', TenantRef::key(TenantRef::text('acme')));
        self::assertFalse(TenantRef::same(TenantRef::integer(7), TenantRef::text('7')));
        self::assertTrue(TenantRef::same(null, null));
        $this->expectException(InvalidNotificationException::class);
        TenantRef::integer('007');
    }

    public function testDeliveryIdIsDeterministicAndScoped(): void
    {
        $notification = Notification::create('order.shipped', [], ['mail', 'in_app'], TenantRef::integer(1));
        $recipient = NotificationRecipient::create('u1', TenantRef::integer(1));

        self::assertSame(DeliveryId::for($notification, $recipient, 'mail'), DeliveryId::for($notification, $recipient, 'mail'));
        self::assertNotSame(DeliveryId::for($notification, $recipient, 'mail'), DeliveryId::for($notification, $recipient, 'in_app'));
        self::assertNotSame(DeliveryId::for($notification, $recipient, 'mail'), DeliveryId::for($notification, NotificationRecipient::create('u2', TenantRef::integer(1)), 'mail'));
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', DeliveryId::for($notification, $recipient, 'mail'));
    }

    public function testLocales(): void
    {
        self::assertSame('pt-BR', Locale::normalize('pt_br'));
        self::assertSame('zh-Hant-TW', Locale::normalize('zh-hant-tw'));
        self::assertSame('es-419', Locale::normalize('es-419'));
        self::assertSame(['pt-BR', 'pt', 'en'], Locale::chain('pt-BR', ['en']));
        $this->expectException(InvalidNotificationException::class);
        Locale::normalize('pt-BR; DROP');
    }

    public function testMessageRefusesHeaderInjectionInSubject(): void
    {
        $this->expectException(InvalidNotificationException::class);
        new NotificationMessage("Hello\r\nBcc: x@example.net", 'body');
    }

    /** @return array<string, mixed> */
    private static function nest(int $depth): array
    {
        $value = ['leaf' => true];
        for ($i = 0; $i < $depth; ++$i) {
            $value = ['n' => $value];
        }

        return $value;
    }
}
