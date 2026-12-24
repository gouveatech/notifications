<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Exception;

/** A notification, recipient, inbox or job belongs to another tenant than the one in scope. */
final class TenantMismatchException extends \RuntimeException implements NotificationException
{
}
