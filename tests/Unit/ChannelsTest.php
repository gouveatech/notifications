<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Unit;

use GouveaTech\Mailer\Envelope;
use GouveaTech\Mailer\Exception\ConnectionException;
use GouveaTech\Mailer\Exception\TimeoutException;
use GouveaTech\Mailer\Mailer;
use GouveaTech\Mailer\Mime\RenderedMessage;
use GouveaTech\Mailer\Outcome;
use GouveaTech\Mailer\SendResult;
use GouveaTech\Mailer\Smtp\Stage;
use GouveaTech\Mailer\Transport\InMemoryTransport;
use GouveaTech\Mailer\Transport\Transport;
use GouveaTech\Notifications\Channel\InApp\InAppChannel;
use GouveaTech\Notifications\Channel\Mail\MailChannel;
use GouveaTech\Notifications\Channel\Webhook\InMemoryWebhookEndpoints;
use GouveaTech\Notifications\Channel\Webhook\WebhookChannel;
use GouveaTech\Notifications\Channel\Webhook\WebhookEndpoint;
use GouveaTech\Notifications\DeliveryId;
use GouveaTech\Notifications\DeliveryStatus;
use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Inbox\InboxOwner;
use GouveaTech\Notifications\Inbox\InboxQuery;
use GouveaTech\Notifications\Inbox\InMemoryInAppStore;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationKind;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\TenantRef;
use GouveaTech\Notifications\Tests\Support\FixedClock;
use GouveaTech\Notifications\Tests\Support\Scenario;
use GouveaTech\Webhook\Delivery\DeliveryResult;
use GouveaTech\Webhook\Delivery\DestinationPolicy;
use GouveaTech\Webhook\Delivery\DnsResolverInterface;
use GouveaTech\Webhook\Delivery\WebhookRequest;
use GouveaTech\Webhook\Delivery\WebhookTransportInterface;
use GouveaTech\Webhook\Event;
use GouveaTech\Webhook\Signature\Signer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChannelsTest extends TestCase
{
    private const SECRET = 'test-secret-0123456789-abcdefghijklmnop';

    /** @param list<string> $channels */
    private static function notification(array $channels, ?TenantRef $tenant = null): Notification
    {
        return Notification::create('order.shipped', ['order' => 'A-1'], $channels, $tenant, 'orders', NotificationKind::TRANSACTIONAL);
    }

    public function testMailChannelSendsTextHtmlAndDeliveryHeaders(): void
    {
        $transport = new InMemoryTransport();
        $scenario = new Scenario([new MailChannel(new Mailer($transport), 'noreply@example.com', 'Loja Exemplo')]);
        $notification = self::notification(['mail']);
        $recipient = NotificationRecipient::create('u1', null, 'Ana Souza')->withEmail('ana@example.org');
        $result = $scenario->dispatcher->send($notification, [$recipient])->results[0];

        self::assertSame([DeliveryStatus::ACCEPTED, 'smtp_accepted'], [$result->status, $result->reason]);
        self::assertNotNull($result->reference);
        $delivery = $transport->last();
        self::assertNotNull($delivery);
        self::assertSame(['ana@example.org'], array_map(static fn ($a): string => $a->email(), $delivery['envelope']->recipients()));
        self::assertStringContainsString('X-GT-Delivery-Id: ' . DeliveryId::for($notification, $recipient, 'mail'), $delivery['raw']);
        self::assertStringContainsString('X-GT-Notification-Id: ' . $notification->id, $delivery['raw']);
        self::assertStringContainsString('multipart/alternative', $delivery['raw']);
    }

    /** @return iterable<string, array{\Throwable|null, string, DeliveryStatus, string, bool}> */
    public static function mailFailures(): iterable
    {
        yield 'uncertain after DATA' => [new TimeoutException('t', Stage::Message, Outcome::Uncertain, true), 'ana@example.org', DeliveryStatus::UNCERTAIN, 'smtp_uncertain', false];
        yield 'temporary, not sent' => [new ConnectionException('c', Stage::Connect, Outcome::NotSent, true), 'ana@example.org', DeliveryStatus::FAILED, 'smtp_temporary', true];
        yield 'permanent' => [new ConnectionException('c', Stage::Connect, Outcome::NotSent, false), 'ana@example.org', DeliveryStatus::FAILED, 'smtp_rejected', false];
        yield 'address the mailer refuses' => [null, 'ana@localhost', DeliveryStatus::FAILED, 'invalid_address', false];
    }

    #[DataProvider('mailFailures')]
    public function testMailChannelClassifiesMailerOutcomes(?\Throwable $failure, string $email, DeliveryStatus $status, string $reason, bool $retryable): void
    {
        $transport = new class ($failure) implements Transport {
            public function __construct(private readonly ?\Throwable $failure)
            {
            }

            public function deliver(Envelope $envelope, RenderedMessage $message): SendResult
            {
                throw $this->failure ?? new \LogicException('not reached');
            }
        };
        $scenario = new Scenario([new MailChannel(new Mailer($transport), 'noreply@example.com')]);
        $result = $scenario->dispatcher->send(self::notification(['mail']), [NotificationRecipient::create('u1')->withEmail($email)])->results[0];

        self::assertSame([$status, $reason, $retryable], [$result->status, $result->reason, $result->retryable]);
    }

    public function testInAppChannelStoresOncePerDeliveryWithRetention(): void
    {
        $store = new InMemoryInAppStore();
        $clock = new FixedClock();
        $scenario = new Scenario([new InAppChannel($store, 3600, $clock)], clock: $clock);
        $tenant = TenantRef::text('acme');
        $notification = self::notification(['in_app'], $tenant);
        $recipient = NotificationRecipient::create('u1', $tenant, 'Ana');

        self::assertSame('stored', $scenario->dispatcher->send($notification, [$recipient])->results[0]->reason);
        self::assertSame('already_stored', $scenario->dispatcher->send($notification, [$recipient])->results[0]->reason);
        $items = $store->page(new InboxOwner($tenant, 'u1'), new InboxQuery(), $clock->now())->items;
        self::assertCount(1, $items);
        self::assertSame(['Pedido A-1 enviado', 'Olá, Ana! O pedido A-1 saiu para entrega.', '/pedidos/A-1'], [$items[0]->title, $items[0]->body, $items[0]->actionUrl]);
        self::assertSame(DeliveryId::for($notification, $recipient, 'in_app'), $items[0]->id);
        self::assertSame(0, $store->unreadCount(new InboxOwner($tenant, 'u1'), $clock->now()->add(new \DateInterval('PT3601S'))));
    }

    public function testWebhookChannelSignsAStructuredEventPerTenantEndpoint(): void
    {
        $transport = new class () implements WebhookTransportInterface {
            /** @var list<WebhookRequest> */
            public array $requests = [];

            public function send(WebhookRequest $request): DeliveryResult
            {
                $this->requests[] = $request;

                return new DeliveryResult('http_2xx', 202);
            }
        };
        $one = TenantRef::integer(1);
        $endpoints = (new InMemoryWebhookEndpoints())->register($one, 'erp', new WebhookEndpoint('https://erp.example.com/hooks', self::SECRET));
        $scenario = new Scenario([new WebhookChannel($transport, $endpoints, new FixedClock())]);
        $notification = self::notification(['webhook'], $one);
        $recipient = NotificationRecipient::create('u1', $one)->withWebhook('erp');
        $result = $scenario->dispatcher->send($notification, [$recipient])->results[0];

        self::assertSame([DeliveryStatus::ACCEPTED, 'http_202'], [$result->status, $result->reference]);
        $request = $transport->requests[0];
        self::assertSame('https://erp.example.com/hooks', $request->url);
        self::assertSame(DeliveryId::for($notification, $recipient, 'webhook'), $request->event->id);
        self::assertTrue((new Signer(self::SECRET))->verify($request->event, (string) $request->headers->single('X-GT-Webhook-Signature')));
        $body = json_decode($request->event->payload, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame([1, $notification->id, ['type' => 'integer', 'value' => '1'], 'u1', ['order' => 'A-1']],
            [$body['version'], $body['notification_id'], $body['tenant'], $body['recipient'], $body['data']]);

        // The same endpoint key does not resolve in another tenant.
        $two = TenantRef::integer(2);
        $other = $scenario->dispatcher->send(self::notification(['webhook'], $two), [NotificationRecipient::create('u1', $two)->withWebhook('erp')])->results[0];
        self::assertSame([DeliveryStatus::FAILED, 'endpoint_not_found', false], [$other->status, $other->reason, $other->retryable]);
        self::assertCount(1, $transport->requests);
        self::assertStringNotContainsString(self::SECRET, print_r((new InMemoryWebhookEndpoints())->register(null, 'k', new WebhookEndpoint('https://a.example', self::SECRET)), true)
            . print_r(new WebhookEndpoint('https://a.example', self::SECRET), true));
    }

    /** @return iterable<string, array{DeliveryResult, DeliveryStatus, string, bool}> */
    public static function webhookOutcomes(): iterable
    {
        yield '503' => [new DeliveryResult('http_5xx', 503), DeliveryStatus::FAILED, 'http_503', true];
        yield '429' => [new DeliveryResult('http_4xx', 429), DeliveryStatus::FAILED, 'http_429', true];
        yield '400' => [new DeliveryResult('http_4xx', 400), DeliveryStatus::FAILED, 'http_400', false];
        yield 'connection refused' => [new DeliveryResult('connection_error'), DeliveryStatus::FAILED, 'connection_failed', true];
        yield 'tls' => [new DeliveryResult('tls_error'), DeliveryStatus::FAILED, 'tls_failed', true];
        yield 'timeout' => [new DeliveryResult('timeout'), DeliveryStatus::UNCERTAIN, 'http_timeout', false];
        yield 'broken response' => [new DeliveryResult('invalid_response', 302), DeliveryStatus::UNCERTAIN, 'http_uncertain', false];
        yield 'unknown' => [new DeliveryResult('uncertain'), DeliveryStatus::UNCERTAIN, 'http_uncertain', false];
    }

    #[DataProvider('webhookOutcomes')]
    public function testWebhookOutcomesAreClassified(DeliveryResult $answer, DeliveryStatus $status, string $reason, bool $retryable): void
    {
        $transport = new class ($answer) implements WebhookTransportInterface {
            public function __construct(private readonly DeliveryResult $answer)
            {
            }

            public function send(WebhookRequest $request): DeliveryResult
            {
                return $this->answer;
            }
        };
        $endpoints = (new InMemoryWebhookEndpoints())->register(null, 'erp', new WebhookEndpoint('https://erp.example.com/hooks', self::SECRET));
        $result = (new Scenario([new WebhookChannel($transport, $endpoints)]))->dispatcher
            ->send(self::notification(['webhook']), [NotificationRecipient::create('u1')->withWebhook('erp')])->results[0];

        self::assertSame([$status, $reason, $retryable], [$result->status, $result->reason, $result->retryable]);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function ssrfTargets(): iterable
    {
        yield 'cloud metadata IP' => ['https://169.254.169.254/latest/meta-data', []];
        yield 'loopback' => ['https://127.0.0.1/admin', []];
        yield 'private network' => ['https://10.0.0.5/', []];
        yield 'plain http' => ['http://hooks.example.com/x', ['93.184.216.34']];
        yield 'unapproved origin' => ['https://evil.example/x', ['93.184.216.34']];
        yield 'DNS rebinding to private address' => ['https://hooks.example.com/x', ['192.168.1.10']];
        yield 'DNS with one private answer' => ['https://hooks.example.com/x', ['93.184.216.34', '127.0.0.1']];
        yield 'user info' => ['https://user:pass@hooks.example.com/x', ['93.184.216.34']];
        yield 'file scheme' => ['file:///etc/passwd', []];
        yield 'gopher scheme' => ['gopher://hooks.example.com:443/_x', ['93.184.216.34']];
        yield 'other port' => ['https://hooks.example.com:8443/x', ['93.184.216.34']];
    }

    /** @param list<string> $dns */
    #[DataProvider('ssrfTargets')]
    public function testCurlTransportPolicyRefusesSsrfTargetsBeforeConnecting(string $url, array $dns): void
    {
        $resolver = new class ($dns) implements DnsResolverInterface {
            /** @param list<string> $answers */
            public function __construct(private readonly array $answers)
            {
            }

            public function resolve(string $host): array
            {
                return $this->answers;
            }
        };
        $policy = new DestinationPolicy(['https://hooks.example.com', 'https://169.254.169.254', 'https://127.0.0.1', 'https://10.0.0.5'], false, false, $resolver);
        $endpoints = (new InMemoryWebhookEndpoints())->register(null, 'target', new WebhookEndpoint($url, self::SECRET));
        $result = (new Scenario([WebhookChannel::forPolicy($policy, $endpoints)]))->dispatcher
            ->send(self::notification(['webhook']), [NotificationRecipient::create('u1')->withWebhook('target')])->results[0];

        self::assertSame([DeliveryStatus::FAILED, 'destination_refused', false], [$result->status, $result->reason, $result->retryable]);
    }

    public function testWebhookEndpointsNeverSerializeTheirSecret(): void
    {
        $this->expectException(\LogicException::class);
        serialize(new WebhookEndpoint('https://a.example', self::SECRET));
    }

    public function testWeakWebhookSecretsAreRefused(): void
    {
        $this->expectException(InvalidNotificationException::class);
        new WebhookEndpoint('https://a.example', 'short');
    }

    public function testWebhookEventIdsAreValidForTheReceiver(): void
    {
        $id = DeliveryId::for(self::notification(['webhook']), NotificationRecipient::create('u1'), 'webhook');
        self::assertSame($id, Event::json($id, 'order.shipped', 1, [])->id);
    }
}
