<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class DeliveryReport
{
    /** @var list<RouteResult> */
    public array $routes;

    /** @var list<DeliveryGroupResult> */
    public array $groups;

    public ?string $interruptedRouteId;

    public function __construct(public string $notificationId, public string $notificationType, public string $recipientId, #[\SensitiveParameter] RouteResult ...$routes)
    {
        Identifier::validate($notificationId);
        Identifier::validate($notificationType);
        Identifier::validate($recipientId);
        if (count($routes) > DeliveryPlan::MAX_ROUTES) {
            throw new \InvalidArgumentException('Report exceeds the route limit.');
        }

        $this->routes = array_values($routes);
        $groups = [];
        $seen = [];
        $lastIndex = -1;
        $interruptedRouteId = null;
        $interruptedGroupIndex = null;
        foreach ($this->routes as $route) {
            $key = 'r:' . $route->routeId;
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException('Duplicate report route.');
            }
            $seen[$key] = true;
            if ($route->groupIndex !== $lastIndex && $route->groupIndex !== $lastIndex + 1) {
                throw new \InvalidArgumentException('Report groups must be contiguous and ordered.');
            }
            $lastIndex = $route->groupIndex;
            if ($route->deliveryId !== Identifier::delivery($notificationType, $notificationId, $recipientId, $route->routeId, $route->channel)) {
                throw new \InvalidArgumentException('Report delivery identity does not match the route.');
            }
            if ($interruptedRouteId !== null && $route->result !== null) {
                throw new \InvalidArgumentException('A report cannot resume after an interruption.');
            }
            if ($route->interrupted) {
                $interruptedRouteId = $route->routeId;
                $interruptedGroupIndex = $route->groupIndex;
            }
            $groups[$lastIndex][] = $route;
        }

        $results = [];
        foreach ($groups as $group) {
            $result = new DeliveryGroupResult(...$group);
            if ($result->status === GroupStatus::NotAttempted && ($interruptedGroupIndex === null || $result->index <= $interruptedGroupIndex)) {
                throw new \InvalidArgumentException('An unattempted group must follow an interrupted dispatch.');
            }
            $results[] = $result;
        }
        $this->interruptedRouteId = $interruptedRouteId;
        $this->groups = $results;
    }
}
