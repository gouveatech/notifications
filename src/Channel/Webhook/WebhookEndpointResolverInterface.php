<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Channel\Webhook;

use GouveaTech\Notifications\TenantRef;

/**
 * Finds the endpoint a recipient's webhook route (an endpoint key) names, inside the notification's tenant.
 * A key registered for another tenant must not resolve. Load endpoints from your own configuration or database,
 * with secrets from your secret store.
 */
interface WebhookEndpointResolverInterface
{
    public function resolve(?TenantRef $tenant, string $endpointKey): ?WebhookEndpoint;
}
