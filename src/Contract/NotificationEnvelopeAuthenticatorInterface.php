<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Contract;

/** Authenticates every field in an asynchronous notification envelope. */
interface NotificationEnvelopeAuthenticatorInterface
{
    /** @param array<string, mixed> $payload */
    public function sign(array $payload): string;

    /** @param array<string, mixed> $payload */
    public function verify(array $payload, string $signature): bool;
}
