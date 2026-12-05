<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class Route
{
    public string $channel;

    public function __construct(public string $id, #[\SensitiveParameter] public ChannelMessageInterface $message)
    {
        Identifier::validate($id);
        $this->channel = $message->channel;
        Identifier::channel($this->channel);
    }
}
