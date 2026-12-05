<?php
declare(strict_types=1);

namespace Componenta\Notification;

final class DispatchException extends \RuntimeException
{
    public function __construct(
        public readonly string $failedRouteId,
        public readonly DeliveryReport $partialReport,
        \Throwable $previous,
    ) {
        parent::__construct('Notification dispatch stopped after an unexpected channel failure.', 0, $previous);
    }
}
