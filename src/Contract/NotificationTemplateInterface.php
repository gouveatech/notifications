<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Contract;

use GouveaTech\Notifications\NotificationMessage;
use GouveaTech\Notifications\Template\TemplateRequest;

/**
 * Turns a notification into the message of one channel and locale. Templates are registered by the application
 * (TemplateRegistry); they never come from notification data, so a queued or stored notification cannot carry
 * template code. Implementations must escape every variable they place in HTML and must not evaluate code.
 * Throw TemplateException for a missing or invalid variable.
 */
interface NotificationTemplateInterface
{
    public function render(TemplateRequest $request): NotificationMessage;
}
