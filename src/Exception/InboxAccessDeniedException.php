<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Exception;

/** The actor may not read or change the inbox it asked for. */
final class InboxAccessDeniedException extends \RuntimeException implements NotificationException
{
}
