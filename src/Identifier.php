<?php
declare(strict_types=1);

namespace Componenta\Notification;

/** @internal */
final class Identifier
{
    public static function validate(string $value): void
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/D', $value) !== 1) {
            throw new \InvalidArgumentException('Invalid notification identifier.');
        }
    }

    public static function channel(string $value): void
    {
        if (preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/D', $value) !== 1) {
            throw new \InvalidArgumentException('Invalid channel name.');
        }
    }

    public static function delivery(string $type, string $notificationId, string $recipientId, string $routeId, string $channel): string
    {
        return hash('sha256', "componenta.notification.v1\0" . $type . "\0" . $notificationId . "\0" . $recipientId . "\0" . $routeId . "\0" . $channel);
    }
}
