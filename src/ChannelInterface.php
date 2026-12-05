<?php
declare(strict_types=1);

namespace Componenta\Notification;

interface ChannelInterface
{
    public string $name { get; }

    /** Local compatibility check; must not submit or mutate the message. */
    public function supports(ChannelMessageInterface $message): bool;

    /** Submit once; classify expected provider failures as results. */
    public function send(Delivery $delivery): SubmissionResult;
}
