<?php
declare(strict_types=1);

namespace Componenta\Notification;

enum GroupStatus: string
{
    case Accepted = 'accepted';
    case Unknown = 'unknown';
    case Exhausted = 'exhausted';
    case NotAttempted = 'not_attempted';
}
