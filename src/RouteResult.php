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
        #[\SensitiveParameter] public ?SubmissionResult $result,
        public bool $interrupted = false,
    ) {
        if ($interrupted && $result?->status !== SubmissionStatus::Unknown) {
            throw new \InvalidArgumentException('An interrupted route must have an unknown submission outcome.');
        }
        if ($groupIndex < 0 || $groupIndex >= DeliveryPlan::MAX_ROUTES) {
            throw new \InvalidArgumentException('Invalid delivery group index.');
        }
        Identifier::validate($routeId);
        Identifier::channel($channel);
        if (preg_match('/\A[a-f0-9]{64}\z/D', $deliveryId) !== 1) {
            throw new \InvalidArgumentException('Invalid delivery identifier.');
        }
    }
}
