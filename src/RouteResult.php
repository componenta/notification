<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class RouteResult
{
    public function __construct(
        public int $groupIndex,
        public string $routeId,
        public string $channel,
        public string $deliveryId,
        public ?SubmissionResult $result,
    ) {}
}
