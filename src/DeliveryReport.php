<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class DeliveryReport
{
    /** @var list<RouteResult> */
    public array $routes;

    public function __construct(public string $notificationId, public string $notificationType, public string $recipientId, RouteResult ...$routes)
    {
        $this->routes = array_values($routes);
    }
}
