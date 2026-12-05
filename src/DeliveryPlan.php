<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class DeliveryPlan
{
    public const int MAX_ROUTES = 256;

    /** @var list<DeliveryGroup> */
    public array $groups;

    public function __construct(#[\SensitiveParameter] DeliveryGroup ...$groups)
    {
        $seen = [];
        foreach ($groups as $group) {
            foreach ($group->routes as $route) {
                $key = 'r:' . $route->id;
                if (isset($seen[$key])) {
                    throw new \InvalidArgumentException('Duplicate route identifier.');
                }
                if (count($seen) >= self::MAX_ROUTES) {
                    throw new \InvalidArgumentException('Too many planned routes.');
                }
                $seen[$key] = true;
            }
        }
        $this->groups = array_values($groups);
    }
}
