<?php
declare(strict_types=1);

namespace Componenta\Notification;

enum SubmissionStatus: string
{
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Unavailable = 'unavailable';
    case Unknown = 'unknown';
}
