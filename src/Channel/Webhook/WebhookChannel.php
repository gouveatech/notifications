<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Channel\Webhook;

use GouveaTech\Notifications\ChannelDelivery;
use GouveaTech\Notifications\ChannelOutcome;
use GouveaTech\Notifications\Clock\SystemClock;
use GouveaTech\Notifications\Contract\ClockInterface;
use GouveaTech\Notifications\Contract\NotificationChannelInterface;
use GouveaTech\Notifications\Notification;
use GouveaTech\Webhook\Delivery\CurlWebhookTransport;
use GouveaTech\Webhook\Delivery\DestinationPolicy;
use GouveaTech\Webhook\Delivery\WebhookRequest;
use GouveaTech\Webhook\Delivery\WebhookTransportInterface;
use GouveaTech\Webhook\Event;

/**
 * The "webhook" channel, on gouveatech/webhook. The recipient's route is an endpoint key; the endpoint (URL and
 * secret) comes from the resolver, inside the notification's tenant, never from notification data. The body is a
 * JSON event signed with the endpoint secret (HMAC-SHA256, X-GT-Webhook-* headers); its event id is the delivery
 * id, so receivers can deduplicate a repeated delivery with gouveatech/webhook's IdempotencyStore.
 *
 * Use forPolicy() in production: it sends through CurlWebhookTransport, which authorizes each URL against an
 * exact-origin allowlist, validates DNS, refuses private and reserved addresses, pins the address it checked,
 * verifies TLS and never follows redirects or proxies. That is the anti-SSRF protection; an endpoint the policy
 * refuses fails permanently without any connection.
 *
 * Results: 2xx is accepted (HTTP acceptance only). Connection failures before any byte was sent, TLS failures,
 * 5xx, 408 and 429 are retryable failures. Other 4xx are permanent. Timeouts, broken responses and unclassified
 * transport errors are UNCERTAIN: the receiver may have processed the event.
 */
final class WebhookChannel implements NotificationChannelInterface
{
    public const NAME = 'webhook';

    private readonly ClockInterface $clock;

    public function __construct(
        private readonly WebhookTransportInterface $transport,
        private readonly WebhookEndpointResolverInterface $endpoints,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
    }

    public static function forPolicy(DestinationPolicy $policy, WebhookEndpointResolverInterface $endpoints, int $connectTimeoutMs = 2000, int $totalTimeoutMs = 5000): self
    {
        return new self(new CurlWebhookTransport($policy, $connectTimeoutMs, $totalTimeoutMs), $endpoints);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function send(ChannelDelivery $delivery): ChannelOutcome
    {
        $notification = $delivery->notification;
        $endpoint = $this->endpoints->resolve($notification->tenant, $delivery->route);
        if ($endpoint === null) {
            return ChannelOutcome::failed('endpoint_not_found', false);
        }
        $now = $this->clock->now();
        try {
            $event = Event::json($delivery->deliveryId, $notification->type, max(1, $now->getTimestamp()), [
                'version' => 1,
                'notification_id' => $notification->id,
                'delivery_id' => $delivery->deliveryId,
                'type' => $notification->type,
                'category' => $notification->category,
                'kind' => $notification->kind->value,
                'priority' => $notification->priority->value,
                'created_at' => $notification->createdAt->format('Y-m-d\\TH:i:s.v\\Z'),
                'created_at_ms' => Notification::milliseconds($notification->createdAt),
                'tenant' => $notification->tenant?->toArray(),
                'recipient' => $delivery->recipient->id,
                'locale' => $delivery->locale,
                'subject' => $delivery->message->subject,
                'action_url' => $delivery->message->actionUrl,
                'data' => $delivery->message->data,
                'attempt' => $delivery->attempt,
            ]);
            $result = $this->transport->send(WebhookRequest::signed($endpoint->url, $event, $endpoint->signer()));
        } catch (\InvalidArgumentException) {
            return ChannelOutcome::failed('destination_refused', false);
        }

        return match ($result->outcome) {
            'http_2xx' => ChannelOutcome::accepted('http_accepted', 'http_' . (string) $result->httpStatus),
            'connection_error' => ChannelOutcome::failed('connection_failed', true),
            'tls_error' => ChannelOutcome::failed('tls_failed', true),
            'http_5xx' => ChannelOutcome::failed('http_' . (string) $result->httpStatus, true),
            'http_4xx' => ChannelOutcome::failed('http_' . (string) $result->httpStatus, in_array($result->httpStatus, [408, 429], true)),
            default => ChannelOutcome::uncertain($result->outcome === 'timeout' ? 'http_timeout' : 'http_uncertain'),
        };
    }
}
