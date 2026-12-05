<?php
declare(strict_types=1);

namespace Componenta\Notification;

interface ChannelInterface
{
    public string $name { get; }

    /** Local compatibility check; must not submit or mutate the message. Mark sensitive arguments in implementations. */
    public function supports(ChannelMessageInterface $message): bool;

    /** Submit once; classify expected provider failures as results. Mark sensitive arguments in implementations. */
    public function send(Delivery $delivery): SubmissionResult;
}
