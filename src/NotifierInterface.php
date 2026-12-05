<?php
declare(strict_types=1);

namespace Componenta\Notification;

interface NotifierInterface
{
    public function send(NotificationInterface $notification, Recipient $recipient, ?DeliveryPlan $plan = null): DeliveryReport;
}
