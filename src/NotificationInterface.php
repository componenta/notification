<?php
declare(strict_types=1);

namespace Componenta\Notification;

interface NotificationInterface
{
    public string $id { get; }
    public string $type { get; }
}
