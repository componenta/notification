<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class DeliveryGroup
{
    /** @var non-empty-list<Route> */
    public array $routes;

    public function __construct(Route $first, Route ...$alternatives)
    {
        if (count($alternatives) >= DeliveryPlan::MAX_ROUTES) {
            throw new \InvalidArgumentException('Group exceeds the route limit.');
        }
        $this->routes = [$first, ...array_values($alternatives)];
    }
}
