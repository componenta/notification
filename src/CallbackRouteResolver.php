<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class CallbackRouteResolver implements RouteResolverInterface
{
    /** @var \Closure(NotificationInterface, Recipient): DeliveryPlan */
    private \Closure $callback;

    /** @param callable(NotificationInterface, Recipient): DeliveryPlan $callback */
    public function __construct(#[\SensitiveParameter] callable $callback)
    {
        $this->callback = $callback(...);
    }

    public function resolve(
        #[\SensitiveParameter] NotificationInterface $notification,
        #[\SensitiveParameter] Recipient $recipient,
    ): DeliveryPlan
    {
        return ($this->callback)($notification, $recipient);
    }
}
