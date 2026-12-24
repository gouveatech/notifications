<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Exception;

/** Every exception this package throws implements this interface. Messages never contain notification content. */
interface NotificationException extends \Throwable
{
}
