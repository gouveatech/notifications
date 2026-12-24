<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Validation\Text;

/**
 * Who receives a notification: an application identifier, the tenant it belongs to, an optional display name and
 * locale, and one route per channel (an email address for "mail", a registered endpoint key for "webhook", any
 * value a custom channel understands). The in-app inbox is addressed by the recipient id itself.
 *
 * A webhook route is a key the application registered for the tenant, never a URL: destinations cannot come from
 * notification data or client input.
 */
final class NotificationRecipient
{
    public const MAX_ROUTES = 8;

    /** @param array<string, string> $routes */
    private function __construct(
        public readonly string $id,
        public readonly ?TenantRef $tenant,
        public readonly string $name,
        public readonly ?string $locale,
        private readonly array $routes,
    ) {
    }

    public static function create(string $id, ?TenantRef $tenant = null, string $name = '', ?string $locale = null): self
    {
        Text::identifier($id, 'Recipient id');
        Text::line($name, 200, 'Recipient name');

        return new self($id, $tenant, $name, $locale === null ? null : Locale::normalize($locale), []);
    }

    public function withEmail(string $email): self
    {
        if (strlen($email) > 254 || preg_match('/\A[^\s@\x00-\x1F\x7F]+@[^\s@\x00-\x1F\x7F]+\z/D', $email) !== 1) {
            throw new InvalidNotificationException('Recipient email must be a single address without spaces or control characters.');
        }

        return $this->withRoute('mail', $email);
    }

    public function withWebhook(string $endpointKey): self
    {
        return $this->withRoute('webhook', Text::identifier($endpointKey, 'Webhook endpoint key'));
    }

    public function withRoute(string $channel, string $route): self
    {
        Text::name($channel, 'Channel name');
        Text::line($route, 512, 'Recipient route');
        if ($route === '') {
            throw new InvalidNotificationException('Recipient route cannot be empty.');
        }
        $routes = $this->routes;
        $routes[$channel] = $route;
        if (count($routes) > self::MAX_ROUTES) {
            throw new InvalidNotificationException(sprintf('A recipient can have at most %d routes.', self::MAX_ROUTES));
        }

        return new self($this->id, $this->tenant, $this->name, $this->locale, $routes);
    }

    public function withLocale(?string $locale): self
    {
        return new self($this->id, $this->tenant, $this->name, $locale === null ? null : Locale::normalize($locale), $this->routes);
    }

    /** The route for a channel; "in_app" always routes to the recipient id. */
    public function route(string $channel): ?string
    {
        return $this->routes[$channel] ?? ($channel === 'in_app' ? $this->id : null);
    }

    /** @return array<string, string> */
    public function routes(): array
    {
        return $this->routes;
    }

    /**
     * @return array{id: string, tenant: array{type: string, value: string}|null, name: string, locale: string|null,
     *     routes: array<string, string>}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'tenant' => $this->tenant?->toArray(), 'name' => $this->name, 'locale' => $this->locale, 'routes' => $this->routes];
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $keys = ['id', 'tenant', 'name', 'locale', 'routes'];
        if (count($data) !== count($keys) || array_diff($keys, array_keys($data)) !== []) {
            throw new InvalidNotificationException('Serialized recipient has an invalid shape.');
        }
        if (!is_string($data['id']) || ($data['tenant'] !== null && !is_array($data['tenant'])) || !is_string($data['name'])
            || ($data['locale'] !== null && !is_string($data['locale'])) || !is_array($data['routes'])) {
            throw new InvalidNotificationException('Serialized recipient contains invalid field types.');
        }
        $recipient = self::create($data['id'], $data['tenant'] === null ? null : TenantRef::fromArray($data['tenant']), $data['name'], $data['locale']);
        foreach ($data['routes'] as $channel => $route) {
            if (!is_string($channel) || !is_string($route)) {
                throw new InvalidNotificationException('Serialized recipient routes must map channel names to strings.');
            }
            $recipient = $channel === 'mail' ? $recipient->withEmail($route) : $recipient->withRoute($channel, $route);
        }

        return $recipient;
    }
}
