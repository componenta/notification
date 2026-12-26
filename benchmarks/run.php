<?php
declare(strict_types=1);

use Componenta\Notification\{BasicNotification, CallbackRouteResolver, ChannelInterface, ChannelMessageInterface, Delivery, DeliveryGroup, DeliveryPlan, GroupStatus, Notifier, Recipient, Route, SubmissionResult, SubmissionStatus};

require dirname(__DIR__) . '/tests/bootstrap.php';

final readonly class BenchmarkMessage implements ChannelMessageInterface
{
    public string $channel;

    public function __construct()
    {
        $this->channel = 'mail';
    }
}

final readonly class BenchmarkChannel implements ChannelInterface
{
    public string $name;
    private SubmissionResult $accepted;
    private SubmissionResult $unavailable;

    public function __construct(private string $mode)
    {
        $this->name = 'mail';
        $this->accepted = SubmissionResult::accepted();
        $this->unavailable = SubmissionResult::unavailable('offline');
    }

    public function supports(ChannelMessageInterface $message): bool
    {
        return $message instanceof BenchmarkMessage;
    }

    public function send(Delivery $delivery): SubmissionResult
    {
        return match ($this->mode) {
            'exhausted', 'fallback-exhausted' => $this->unavailable,
            'fallback' => $delivery->route->id === 'r1' ? $this->accepted : $this->unavailable,
            default => $this->accepted,
        };
    }
}

$count = filter_var($argv[1] ?? '16', FILTER_VALIDATE_INT);
$mode = $argv[2] ?? 'accepted';
$grouped = in_array($mode, ['first-accepted', 'fallback', 'fallback-exhausted'], true);
if ($count === false || $count < 1 || $count > DeliveryPlan::MAX_ROUTES
    || (!$grouped && !in_array($mode, ['accepted', 'exhausted'], true))
    || ($mode === 'fallback' && $count < 2)
) {
    fwrite(STDERR, "Usage: php benchmarks/run.php [1..256] [accepted|first-accepted|fallback|exhausted|fallback-exhausted]\n");
    fwrite(STDERR, "The fallback workload needs at least two routes.\n");
    exit(2);
}

$message = new BenchmarkMessage();
$routes = [];
for ($i = 0; $i < $count; ++$i) {
    $routes[] = new Route('r' . $i, $message);
}
$plan = $grouped
    ? new DeliveryPlan(new DeliveryGroup(...$routes))
    : new DeliveryPlan(...array_map(static fn (Route $route): DeliveryGroup => new DeliveryGroup($route), $routes));
$notifier = new Notifier(new CallbackRouteResolver(static fn (): DeliveryPlan => $plan), new BenchmarkChannel($mode));
$notification = new BasicNotification('order-42', 'order.created');
$recipient = new Recipient('tenant:1:user:7', 'en');

$control = $notifier->send($notification, $recipient);
$statuses = match ($mode) {
    'accepted' => array_fill(0, $count, SubmissionStatus::Accepted),
    'first-accepted' => [SubmissionStatus::Accepted, ...array_fill(0, $count - 1, null)],
    'fallback' => [SubmissionStatus::Unavailable, SubmissionStatus::Accepted, ...array_fill(0, $count - 2, null)],
    'exhausted', 'fallback-exhausted' => array_fill(0, $count, SubmissionStatus::Unavailable),
};
$groupStatus = in_array($mode, ['exhausted', 'fallback-exhausted'], true) ? GroupStatus::Exhausted : GroupStatus::Accepted;
if (array_column($control->routes, 'routeId') !== array_column($routes, 'id')
    || array_map(static fn ($route) => $route->result?->status, $control->routes) !== $statuses
    || array_column($control->groups, 'status') !== array_fill(0, $grouped ? 1 : $count, $groupStatus)
    || $control->interruptedRouteId !== null
) {
    throw new LogicException('Unexpected route or group outcomes for ' . $mode . '.');
}
unset($control, $statuses);

$iterations = max(200, intdiv(80000, $count));
for ($i = 0; $i < 200; ++$i) {
    $notifier->send($notification, $recipient);
}
$times = [];
memory_reset_peak_usage();
$baseMemory = memory_get_usage(false);
for ($sample = 0; $sample < 5; ++$sample) {
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $report = $notifier->send($notification, $recipient);
        unset($report);
    }
    $times[] = (hrtime(true) - $start) / $iterations / 1000;
}
sort($times);
printf(
    "%s %d %s: %.3f us (%.3f..%.3f), peak delta %d B, %d iterations/sample\n",
    PHP_VERSION,
    $count,
    $mode,
    $times[2],
    $times[0],
    $times[4],
    memory_get_peak_usage(false) - $baseMemory,
    $iterations,
);
