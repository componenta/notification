<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class DeliveryGroupResult
{
    public int $index;
    public GroupStatus $status;

    /** @var non-empty-list<RouteResult> */
    public array $routes;

    public function __construct(#[\SensitiveParameter] RouteResult $first, #[\SensitiveParameter] RouteResult ...$alternatives)
    {
        if (count($alternatives) >= DeliveryPlan::MAX_ROUTES) {
            throw new \InvalidArgumentException('Group report exceeds the route limit.');
        }
        $this->index = $first->groupIndex;
        $this->routes = [$first, ...array_values($alternatives)];
        $status = GroupStatus::NotAttempted;
        $skipped = false;
        $seen = [];
        foreach ($this->routes as $route) {
            $key = 'r:' . $route->routeId;
            if ($route->groupIndex !== $this->index || isset($seen[$key])) {
                throw new \InvalidArgumentException('Inconsistent group routes.');
            }
            $seen[$key] = true;
            if ($route->result === null) {
                if ($status === GroupStatus::Exhausted) {
                    throw new \InvalidArgumentException('A fallback after definite non-acceptance was not attempted.');
                }
                $skipped = true;
                continue;
            }
            if ($skipped || $status === GroupStatus::Accepted || $status === GroupStatus::Unknown) {
                throw new \InvalidArgumentException('Unexpected attempt after a terminal or unattempted route.');
            }
            $status = match ($route->result->status) {
                SubmissionStatus::Accepted => GroupStatus::Accepted,
                SubmissionStatus::Unknown => GroupStatus::Unknown,
                SubmissionStatus::Rejected, SubmissionStatus::Unavailable => GroupStatus::Exhausted,
            };
        }
        $this->status = $status;
    }
}
