<?php
declare(strict_types=1);

use Componenta\Notification\{BasicNotification, CallbackRouteResolver, ChannelInterface, ChannelMessageInterface, Delivery, DeliveryGroup, DeliveryPlan, DispatchException, Notifier, Recipient, Route, SubmissionResult};

require dirname(__DIR__) . '/tests/bootstrap.php';

$message = new class implements ChannelMessageInterface {
    public string $channel { get => 'probe'; }
};
$channel = new class implements ChannelInterface {
    public string $name { get => 'probe'; }
    public int $calls = 0;

    public function supports(ChannelMessageInterface $message): bool
    {
        return $message->channel === 'probe';
    }

    public function send(Delivery $delivery): SubmissionResult
    {
        return match (++$this->calls % 17) {
            0 => throw new RuntimeException('fixture interruption'),
            1 => SubmissionResult::unknown('timeout'),
            2 => SubmissionResult::unavailable('offline'),
            default => SubmissionResult::accepted('receipt'),
        };
    }
};
$groups = [];
for ($i = 0; $i < 4; ++$i) {
    $groups[] = new DeliveryGroup(new Route('r' . $i . 'a', $message), new Route('r' . $i . 'b', $message));
}
$plan = new DeliveryPlan(...$groups);
$notifier = new Notifier(new CallbackRouteResolver(static fn () => $plan), $channel);
$notification = new BasicNotification('notice', 'test');
$recipient = new Recipient('recipient');
$counts = [0, 0];
$loop = static function (int $count) use ($notifier, $notification, $recipient, &$counts): void {
    for ($i = 0; $i < $count; ++$i) {
        try {
            $report = $notifier->send($notification, $recipient);
            if ($report->interruptedRouteId !== null || count($report->routes) !== 8) {
                throw new LogicException('Normal report invariant violated.');
            }
            ++$counts[0];
        } catch (DispatchException $error) {
            if ($error->partialReport->interruptedRouteId !== $error->failedRouteId || count($error->partialReport->routes) !== 8) {
                throw new LogicException('Partial report invariant violated.');
            }
            ++$counts[1];
            unset($error);
        }
        unset($report);
    }
};
$loop(2000);
gc_collect_cycles();
$before = memory_get_usage(false);
memory_reset_peak_usage();
$loop(100000);
gc_collect_cycles();
$after = memory_get_usage(false);
if ($counts !== [76500, 25500] || $channel->calls !== 433500) {
    throw new LogicException('Unexpected dispatch or channel-call counts.');
}
printf(
    "102000 dispatches, %d normal, %d interrupted, %d channel calls; retained memory delta %d bytes; peak extra %d bytes\n",
    $counts[0],
    $counts[1],
    $channel->calls,
    $after - $before,
    memory_get_peak_usage(false) - $before,
);
