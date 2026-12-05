<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class DeliveryGroup
{
    /** @var non-empty-list<Route> */
    public array $routes;

    public function __construct(Route $first, Route ...$alternatives)
    {
        $this->routes = [$first, ...array_values($alternatives)];
    }
}
