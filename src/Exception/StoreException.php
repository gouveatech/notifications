<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Exception;

/** A store could not complete an operation. The previous exception holds the driver error; the message never holds SQL parameters. */
final class StoreException extends \RuntimeException implements NotificationException
{
}
