<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Exception;

/** A notification, recipient, message or option is invalid. */
final class InvalidNotificationException extends \InvalidArgumentException implements NotificationException
{
}
