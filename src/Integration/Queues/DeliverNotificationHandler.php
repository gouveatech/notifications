<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Queues;

use GouveaTech\Notifications\DeliveryStatus;
use GouveaTech\Notifications\Exception\ConfigurationException;
use GouveaTech\Notifications\Contract\NotificationEnvelopeAuthenticatorInterface;
use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Exception\TenantMismatchException;
use GouveaTech\Notifications\NotificationDeliverer;
use GouveaTech\Queues\Contract\JobHandlerInterface;
use GouveaTech\Queues\JobContext;

/**
 * The queue handler of NotificationQueue messages (register it under NotificationQueue::DEFAULT_HANDLER).
 *
 * It rebuilds the envelope with full validation, requires the payload tenant to be the queue message's tenant
 * (which the worker's tenant middleware validated against the tenant registry), checks preferences again, and
 * delivers through the NotificationDeliverer, which needs a shared ledger (PdoDeliveryLedger) so that a
 * redelivery after a lost acknowledgement or a crashed worker never sends an accepted delivery twice.
 *
 * Outcome to queue behaviour:
 *   accepted, skipped (opt-out, already delivered) -> acknowledged;
 *   another worker is sending it                  -> DeliveryDeferredException, retried later;
 *   retryable failure                             -> RetryableDeliveryException, retried with the queue backoff,
 *                                                    dead-lettered after the last attempt;
 *   permanent failure, invalid payload, tenant    -> PermanentDeliveryException, dead-lettered at once;
 *   uncertain                                     -> UncertainDeliveryException, dead-lettered at once for a
 *                                                    human decision ($uncertainToDeadLetter = false acknowledges
 *                                                    it instead). Never retried automatically.
 */
final class DeliverNotificationHandler implements JobHandlerInterface
{
    public function __construct(
        private readonly NotificationDeliverer $deliverer,
        private readonly NotificationEnvelopeAuthenticatorInterface $authenticator,
        private readonly bool $uncertainToDeadLetter = true,
    )
    {
        if (!$deliverer->hasLedger()) {
            throw new ConfigurationException('Queued notifications need a delivery ledger shared by every worker.');
        }
    }

    public function handle(JobContext $context, array $payload): void
    {
        try {
            $envelope = NotificationEnvelope::fromArray($payload, $this->authenticator);
        } catch (InvalidNotificationException) {
            throw new PermanentDeliveryException('payload_invalid', 'unknown');
        }
        $deliveryId = $envelope->deliveryId();
        $notification = $envelope->notification;
        $queueTenant = $context->tenant()?->toArray();
        if ($queueTenant !== $notification->tenant?->toArray()) {
            throw new PermanentDeliveryException('tenant_mismatch', $deliveryId);
        }
        try {
            $this->deliverer->guard($notification);
            $preferences = $this->deliverer->preferencesFor($notification, $envelope->recipient);
            $decision = null;
            foreach ($this->deliverer->route($notification->withChannels([$envelope->channel]), $envelope->recipient, $preferences) as $candidate) {
                $decision = $candidate;
            }
        } catch (TenantMismatchException) {
            throw new PermanentDeliveryException('tenant_mismatch', $deliveryId);
        }
        if ($decision === null) {
            throw new PermanentDeliveryException('route_missing', $deliveryId);
        }
        if (!$decision->isDelivered() || $decision->route === null) {
            $this->deliverer->skip($notification, $envelope->recipient, $decision);

            return;
        }
        $result = $this->deliverer->deliver($notification, $envelope->recipient, $envelope->channel, $decision->route, $preferences, $context->attempt());

        match (true) {
            $result->status === DeliveryStatus::ACCEPTED => null,
            $result->status === DeliveryStatus::SKIPPED && $result->retryable => throw new DeliveryDeferredException($result->reason, $deliveryId),
            $result->status === DeliveryStatus::SKIPPED => null,
            $result->status === DeliveryStatus::FAILED && $result->retryable => throw new RetryableDeliveryException($result->reason, $deliveryId),
            $result->status === DeliveryStatus::FAILED => throw new PermanentDeliveryException($result->reason, $deliveryId),
            $this->uncertainToDeadLetter => throw new UncertainDeliveryException($result->reason, $deliveryId),
            default => null,
        };
    }
}
