<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

use GouveaTech\Notifications\ChannelRegistry;
use GouveaTech\Notifications\Contract\DeliveryLedgerInterface;
use GouveaTech\Notifications\Contract\NotificationChannelInterface;
use GouveaTech\Notifications\Contract\NotificationPreferencesInterface;
use GouveaTech\Notifications\Contract\TenantGuardInterface;
use GouveaTech\Notifications\NotificationDeliverer;
use GouveaTech\Notifications\NotificationDispatcher;
use GouveaTech\Notifications\Observer\ObserverDispatcher;
use GouveaTech\Notifications\Template\PlaceholderTemplate;
use GouveaTech\Notifications\Template\TemplateRegistry;

/** Builds a dispatcher with a "order.shipped" template for every channel. Synthetic data only. */
final class Scenario
{
    public readonly FixedClock $clock;

    public readonly RecordingObserver $observer;

    public readonly TemplateRegistry $templates;

    public readonly ChannelRegistry $channels;

    public readonly NotificationDeliverer $deliverer;

    public readonly NotificationDispatcher $dispatcher;

    /** @param list<NotificationChannelInterface> $channels */
    public function __construct(
        array $channels,
        ?NotificationPreferencesInterface $preferences = null,
        ?DeliveryLedgerInterface $ledger = null,
        ?TenantGuardInterface $guard = null,
        ?FixedClock $clock = null,
        bool $throwingObserver = false,
    ) {
        $this->clock = $clock ?? new FixedClock();
        $this->observer = new RecordingObserver();
        $observers = $throwingObserver ? [new RecordingObserver(true), $this->observer] : [$this->observer];
        $this->templates = (new TemplateRegistry())->register('order.shipped', '*', self::template());
        $this->channels = new ChannelRegistry($channels);
        $this->deliverer = new NotificationDeliverer($this->channels, $this->templates, $preferences, $ledger, new ObserverDispatcher($observers),
            $this->clock, ['pt-BR', 'en'], 300, true, $guard);
        $this->dispatcher = new NotificationDispatcher($this->deliverer);
    }

    public static function template(): PlaceholderTemplate
    {
        return new PlaceholderTemplate(
            'Pedido {{ order }} enviado',
            "Olá, {{ recipient.name }}! O pedido {{ order }} saiu para entrega.",
            '<p>Olá, {{ recipient.name }}! O pedido <strong>{{ order }}</strong> saiu para entrega.</p>',
            '/pedidos/{{ order }}',
        );
    }
}
