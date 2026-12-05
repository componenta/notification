<?php
declare(strict_types=1);

namespace Componenta\Notification;

final class DispatchException extends \RuntimeException
{
    public function __construct(
        public readonly string $failedRouteId,
        #[\SensitiveParameter] public readonly DeliveryReport $partialReport,
        #[\SensitiveParameter] \Throwable $previous,
    ) {
        if ($partialReport->interruptedRouteId !== $failedRouteId) {
            throw new \InvalidArgumentException('Dispatch failure does not match the interrupted report route.');
        }
        parent::__construct('Notification dispatch stopped after an unexpected channel failure.', 0, $previous);
    }
}
