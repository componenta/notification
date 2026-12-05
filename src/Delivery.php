<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class Delivery
{
    public string $id;

    public function __construct(
        public string $notificationId,
        public string $notificationType,
        public Recipient $recipient,
        public Route $route,
    ) {
        Identifier::validate($notificationId);
        Identifier::validate($notificationType);
        $this->id = hash('sha256', "componenta.notification.v1\0" . $notificationType . "\0" . $notificationId . "\0" . $recipient->id . "\0" . $route->id . "\0" . $route->channel);
    }
}
