<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Unit;

use GouveaTech\Core\Application\Application;
use GouveaTech\Events\EventDispatcher;
use GouveaTech\Events\ListenerRegistry;
use GouveaTech\I18n\Catalog\ArrayCatalogLoader;
use GouveaTech\I18n\Locale\LocaleContext;
use GouveaTech\I18n\Translation\Translator;
use GouveaTech\I18n\Translation\TranslatorConfig;
use GouveaTech\Logging\Handler\InMemoryHandler;
use GouveaTech\Logging\Logger;
use GouveaTech\Notifications\Channel\Webhook\InMemoryWebhookEndpoints;
use GouveaTech\Notifications\Exception\TemplateException;
use GouveaTech\Notifications\Inbox\Inbox;
use GouveaTech\Notifications\Inbox\InMemoryInAppStore;
use GouveaTech\Notifications\Integration\Core\NotificationsServiceProvider;
use GouveaTech\Notifications\Integration\Events\EventDispatcherObserver;
use GouveaTech\Notifications\Integration\I18n\TranslatorTemplate;
use GouveaTech\Notifications\Integration\Logging\LoggerObserver;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationDispatcher;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\ChannelOutcome;
use GouveaTech\Notifications\Observer\NotificationDelivered;
use GouveaTech\Notifications\Observer\NotificationFailed;
use GouveaTech\Notifications\Observer\ObserverDispatcher;
use GouveaTech\Notifications\Template\TemplateRegistry;
use GouveaTech\Notifications\Template\TemplateRequest;
use GouveaTech\Notifications\ChannelRegistry;
use GouveaTech\Notifications\NotificationDeliverer;
use GouveaTech\Notifications\TenantRef;
use GouveaTech\Notifications\Tests\Support\Scenario;
use GouveaTech\Notifications\Tests\Support\ScriptedChannel;
use PHPUnit\Framework\TestCase;

final class IntegrationsTest extends TestCase
{
    private static function translator(): Translator
    {
        return new Translator(new ArrayCatalogLoader([
            'pt-BR' => ['notifications' => ['order' => ['shipped' => [
                'subject' => 'Pedido {order} enviado',
                'text' => 'Olá, {recipient_name}! Pedido {order}.',
                'html' => '<p>Olá, <b>{recipient_name}</b>! Pedido {order}.</p>',
            ]]]],
            'en' => ['notifications' => ['order' => ['shipped' => [
                'subject' => 'Order {order} shipped',
                'text' => 'Hi {recipient_name}! Order {order}.',
                'html' => '<p>Hi <b>{recipient_name}</b>! Order {order}.</p>',
            ]]]],
        ]), new LocaleContext(), new TranslatorConfig('en', 'en'));
    }

    private static function request(string $locale, string $name = 'Ana', string $order = 'A-1'): TemplateRequest
    {
        return new TemplateRequest(Notification::create('order.shipped', ['order' => $order], ['mail']), NotificationRecipient::create('u1', null, $name), 'mail', $locale);
    }

    public function testTranslatorTemplateUsesTheRecipientLocaleAndFallback(): void
    {
        $template = new TranslatorTemplate(self::translator(), 'order.shipped', ['order'], true, '/pedidos');

        $pt = $template->render(self::request('pt-BR'));
        self::assertSame(['Pedido A-1 enviado', 'Olá, Ana! Pedido A-1.', '<p>Olá, <b>Ana</b>! Pedido A-1.</p>', '/pedidos'], [$pt->subject, $pt->text, $pt->html, $pt->actionUrl]);
        self::assertSame('Order A-1 shipped', $template->render(self::request('fr-FR'))->subject);
    }

    public function testTranslatorTemplateEscapesParametersOnlyInHtml(): void
    {
        $message = (new TranslatorTemplate(self::translator(), 'order.shipped', ['order'], true))->render(self::request('en', '<script>x</script>', '"><img src=x>'));

        self::assertNotNull($message->html);
        self::assertStringNotContainsString('<script>', $message->html);
        self::assertStringNotContainsString('<img', $message->html);
        self::assertStringContainsString('&lt;script&gt;', $message->html);
        self::assertSame('Hi <script>x</script>! Order "><img src=x>.', $message->text);
    }

    public function testMissingTranslationsAndParametersFail(): void
    {
        try {
            (new TranslatorTemplate(self::translator(), 'order.refunded'))->render(self::request('en'));
            self::fail('A missing translation must fail.');
        } catch (TemplateException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(TemplateException::class);
        (new TranslatorTemplate(self::translator(), 'order.shipped', ['missing']))->render(self::request('en'));
    }

    public function testLoggerObserverLogsCodesAndIdsButNoContent(): void
    {
        $memory = new InMemoryHandler();
        $failing = new ScriptedChannel('push', [ChannelOutcome::uncertain('timeout')]);
        $scenario = new Scenario([new ScriptedChannel('chat'), $failing]);
        $deliverer = new NotificationDeliverer($scenario->channels, $scenario->templates, null, null,
            new ObserverDispatcher([new LoggerObserver(new Logger('notifications', [$memory]))]));
        $recipient = NotificationRecipient::create('u1', TenantRef::integer(5), 'Ana Secreta')->withRoute('chat', 'secret-room')->withRoute('push', 'secret-device');
        (new NotificationDispatcher($deliverer))->send(Notification::create('order.shipped', ['order' => 'SEGREDO-99'], ['chat', 'push'], TenantRef::integer(5)), [$recipient]);

        $records = $memory->records();
        self::assertSame(['notification.created', 'notification.dispatched', 'notification.delivered', 'notification.dispatched', 'notification.failed'],
            array_map(static fn ($r): string => $r->message, $records));
        self::assertSame('error', strtolower($records[4]->level->name));
        $dump = json_encode(array_map(static fn ($r): array => $r->context, $records), JSON_THROW_ON_ERROR);
        foreach (['SEGREDO', 'Ana Secreta', 'secret-room', 'secret-device', 'saiu para entrega'] as $private) {
            self::assertStringNotContainsString($private, $dump);
        }
        self::assertStringContainsString('"tenant":"integer:5"', $dump);
    }

    public function testEventsIntegrationPublishesTypedEventsAndIsolatesListenerFailures(): void
    {
        $registry = new ListenerRegistry();
        $seen = [];
        $registry->addListener(NotificationDelivered::class, static function (NotificationDelivered $event) use (&$seen): void {
            $seen[] = $event->result->channel;
        });
        $registry->addListener(NotificationFailed::class, static function (NotificationFailed $event): void {
            throw new \RuntimeException('listener failure');
        });
        $chat = new ScriptedChannel('chat');
        $scenario = new Scenario([$chat, new ScriptedChannel('push', [ChannelOutcome::failed('down', true)])]);
        $observers = new ObserverDispatcher([new EventDispatcherObserver(new EventDispatcher($registry))]);
        $deliverer = new NotificationDeliverer($scenario->channels, $scenario->templates, null, null, $observers);
        $report = (new NotificationDispatcher($deliverer))->send(Notification::create('order.shipped', ['order' => 'A-1'], ['chat', 'push']),
            [NotificationRecipient::create('u1')->withRoute('chat', 'r')->withRoute('push', 'd')]);

        self::assertSame(['chat'], $seen);
        self::assertSame(['accepted', 'failed'], array_map(static fn ($r): string => $r->status->value, $report->results));
        self::assertSame(1, $observers->failures());
    }

    public function testCoreProviderRegistersTheServices(): void
    {
        $deliverer = new NotificationDeliverer(new ChannelRegistry([new ScriptedChannel('chat')]), new TemplateRegistry());
        $inbox = new Inbox(new InMemoryInAppStore());
        $application = new Application();
        $application->registerProvider(new NotificationsServiceProvider($deliverer, null, $inbox));
        $application->boot();

        self::assertSame($deliverer, $application->container()->get(NotificationDeliverer::class));
        self::assertSame($inbox, $application->container()->get(Inbox::class));
        self::assertInstanceOf(NotificationDispatcher::class, $application->container()->get(NotificationDispatcher::class));
        self::assertFalse($application->container()->has(\GouveaTech\Notifications\Integration\Queues\NotificationQueue::class));
        $application->shutdown();
        self::assertInstanceOf(InMemoryWebhookEndpoints::class, new InMemoryWebhookEndpoints());
    }
}
