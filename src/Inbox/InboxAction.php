<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

enum InboxAction: string
{
    case READ = 'read';
    case MODIFY = 'modify';
    case DELETE = 'delete';
}
