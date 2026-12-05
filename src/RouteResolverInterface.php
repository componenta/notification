<?php
declare(strict_types=1);

namespace Componenta\Notification;

interface RouteResolverInterface
{
    /** Resolve routing, preferences, destinations and personalized messages before submission. Mark sensitive arguments in implementations. */
    public function resolve(NotificationInterface $notification, Recipient $recipient): DeliveryPlan;
}
