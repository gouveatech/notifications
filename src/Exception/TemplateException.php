<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Exception;

/** A template is missing, misconfigured or was given variables it does not accept. */
final class TemplateException extends \RuntimeException implements NotificationException
{
}
