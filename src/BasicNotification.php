<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class BasicNotification implements NotificationInterface
{
    public function __construct(public string $id, public string $type)
    {
        Identifier::validate($id);
        Identifier::validate($type);
    }
}
