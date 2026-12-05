<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class Delivery
{
    public string $id;

    public function __construct(
        public string $notificationId,
        public string $notificationType,
        #[\SensitiveParameter] public Recipient $recipient,
        #[\SensitiveParameter] public Route $route,
    ) {
        Identifier::validate($notificationId);
        Identifier::validate($notificationType);
        $this->id = Identifier::delivery($notificationType, $notificationId, $recipient->id, $route->id, $route->channel);
    }
}
