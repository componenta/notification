<?php
declare(strict_types=1);

namespace Componenta\Notification;

/** A stable channel-specific message snapshot. */
interface ChannelMessageInterface
{
    public string $channel { get; }
}
