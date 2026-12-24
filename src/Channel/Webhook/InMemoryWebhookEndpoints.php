<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Channel\Webhook;

use GouveaTech\Notifications\Exception\ConfigurationException;
use GouveaTech\Notifications\TenantRef;
use GouveaTech\Notifications\Validation\Text;

/** Endpoints registered at boot, keyed by tenant and endpoint key. */
final class InMemoryWebhookEndpoints implements WebhookEndpointResolverInterface
{
    /** @var array<string, array<string, WebhookEndpoint>> */
    private array $endpoints = [];

    public function register(?TenantRef $tenant, string $endpointKey, WebhookEndpoint $endpoint): self
    {
        Text::identifier($endpointKey, 'Webhook endpoint key');
        $tenantKey = TenantRef::key($tenant);
        if (isset($this->endpoints[$tenantKey][$endpointKey])) {
            throw new ConfigurationException('This webhook endpoint key is already registered for the tenant.');
        }
        $this->endpoints[$tenantKey][$endpointKey] = $endpoint;

        return $this;
    }

    public function resolve(?TenantRef $tenant, string $endpointKey): ?WebhookEndpoint
    {
        return $this->endpoints[TenantRef::key($tenant)][$endpointKey] ?? null;
    }
}
