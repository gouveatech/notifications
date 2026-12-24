<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Exception;

/** The notification services were wired incorrectly (duplicate channel, unknown handler, missing ledger). */
final class ConfigurationException extends \LogicException implements NotificationException
{
}
