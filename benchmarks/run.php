<?php
declare(strict_types=1);

use Componenta\Notification\{BasicNotification, CallbackRouteResolver, ChannelInterface, ChannelMessageInterface, Delivery, DeliveryGroup, DeliveryPlan, Notifier, Recipient, Route, SubmissionResult};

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
    private SubmissionResult $result;

    public function __construct(bool $accept)
    {
        $this->name = 'mail';
        $this->result = $accept ? SubmissionResult::accepted() : SubmissionResult::unavailable('offline');
    }

    public function supports(ChannelMessageInterface $message): bool
    {
        return $message instanceof BenchmarkMessage;
    }

    public function send(Delivery $delivery): SubmissionResult
    {
        return $this->result;
    }
}

$count = filter_var($argv[1] ?? '16', FILTER_VALIDATE_INT);
$mode = $argv[2] ?? 'accepted';
if ($count === false || $count < 1 || $count > DeliveryPlan::MAX_ROUTES || !in_array($mode, ['accepted', 'fallback', 'exhausted'], true)) {
    fwrite(STDERR, "Usage: php benchmarks/run.php [1..256] [accepted|fallback|exhausted]\n");
    exit(2);
}

$message = new BenchmarkMessage();
$routes = [];
for ($i = 0; $i < $count; ++$i) {
    $routes[] = new Route('r' . $i, $message);
}
$plan = $mode === 'fallback'
    ? new DeliveryPlan(new DeliveryGroup(...$routes))
    : new DeliveryPlan(...array_map(static fn (Route $route): DeliveryGroup => new DeliveryGroup($route), $routes));
$notifier = new Notifier(new CallbackRouteResolver(static fn (): DeliveryPlan => $plan), new BenchmarkChannel($mode !== 'exhausted'));
$notification = new BasicNotification('order-42', 'order.created');
$recipient = new Recipient('tenant:1:user:7', 'en');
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
