<?php
declare(strict_types=1);

namespace Componenta\Notification\Tests\PreflightModel;

use Componenta\Notification\{CallbackRouteResolver, ChannelInterface, ChannelMessageInterface, Delivery, DeliveryGroup, DeliveryPlan, NotificationInterface, Notifier, Recipient, Route, SubmissionResult, SubmissionStatus};
use LogicException;
use RuntimeException;
use Throwable;

require __DIR__ . '/bootstrap.php';

final class FaultState
{
    public string $fault = 'none';
    public int $index = -1;
    public int $sent = 0;
    public int $resolved = 0;
    public readonly RuntimeException $error;

    public function __construct()
    {
        $this->error = new RuntimeException('fixture fault');
    }

    public function check(string $kind, int $index): void
    {
        if ($kind === $this->fault && $index === $this->index) {
            throw $this->error;
        }
    }
}

final class ProbeMessage implements ChannelMessageInterface
{
    public string $channel {
        get {
            $this->state->check('message', $this->index);
            return 'ch' . $this->index;
        }
    }

    public function __construct(private readonly FaultState $state, private readonly int $index) {}
}

final class ProbeChannel implements ChannelInterface
{
    public string $name {
        get {
            $this->state->check('channel', $this->index);
            return 'ch' . $this->index;
        }
    }

    public function __construct(private readonly FaultState $state, private readonly int $index) {}

    public function supports(ChannelMessageInterface $message): bool
    {
        return $message instanceof ProbeMessage;
    }

    public function send(Delivery $delivery): SubmissionResult
    {
        if ($delivery->route->channel !== 'ch' . $this->index || $delivery->route->id !== 'r' . $this->index) {
            throw new LogicException('Incorrect routing.');
        }
        ++$this->state->sent;
        return SubmissionResult::accepted('ok' . $this->index);
    }
}

final class ProbeNotification implements NotificationInterface
{
    public string $id {
        get {
            $this->state->check('id', 0);
            return 'notice';
        }
    }
    public string $type {
        get {
            $this->state->check('type', 0);
            return 'kind';
        }
    }

    public function __construct(private readonly FaultState $state) {}
}

function check(bool $condition, string $context): void
{
    if (!$condition) {
        throw new LogicException($context);
    }
}

$state = new FaultState();
$routes = [];
$channels = [];
for ($i = 0; $i < 256; ++$i) {
    $routes[] = new Route('r' . $i, new ProbeMessage($state, $i));
    $channels[] = new ProbeChannel($state, $i);
}
$plans = [
    'independent' => new DeliveryPlan(...array_map(static fn (Route $route): DeliveryGroup => new DeliveryGroup($route), $routes)),
    'alternatives' => new DeliveryPlan(new DeliveryGroup(...$routes)),
];
$faults = [['id', 0], ['type', 0], ['resolver', 0]];
foreach (['message', 'channel'] as $fault) {
    for ($i = 0; $i < 256; ++$i) {
        $faults[] = [$fault, $i];
    }
}

$notification = new ProbeNotification($state);
$recipient = new Recipient('recipient');
$failures = 0;
$recoveries = 0;
$attempts = 0;
foreach ($plans as $layout => $plan) {
    $notifier = new Notifier(new CallbackRouteResolver(static function (NotificationInterface $notification, Recipient $recipient) use ($state, $plan): DeliveryPlan {
        ++$state->resolved;
        $state->check('resolver', 0);
        return $plan;
    }), ...$channels);

    foreach ($faults as [$fault, $index]) {
        $label = "$layout/$fault/$index";
        // Inject failure after constructing all routes and registering all channels.
        $state->fault = $fault;
        $state->index = $index;
        $state->sent = 0;
        $state->resolved = 0;
        $caught = null;
        try {
            $notifier->send($notification, $recipient);
        } catch (Throwable $error) {
            $caught = $error;
        }
        check($caught === $state->error, "$label: original cause was not preserved");
        check($state->sent === 0, "$label: submission before preflight completed");
        check($state->resolved === (in_array($fault, ['id', 'type'], true) ? 0 : 1), "$label: incorrect resolver invocation");
        ++$failures;

        // The same notifier and plan must be usable immediately after the failure.
        $state->fault = 'none';
        $report = $notifier->send($notification, $recipient);
        $independent = $layout === 'independent';
        check($state->sent === ($independent ? 256 : 1), "$label: incorrect recovery attempts");
        check(count($report->routes) === 256 && $report->interruptedRouteId === null, "$label: incorrect recovery report");
        foreach ($report->routes as $i => $route) {
            check($route->routeId === 'r' . $i && $route->groupIndex === ($independent ? $i : 0), "$label: incorrect route $i");
            if ($independent || $i === 0) {
                check($route->result?->status === SubmissionStatus::Accepted && $route->result->providerReference === 'ok' . $i, "$label: incorrect accepted result $i");
            } else {
                check($route->result === null, "$label: fallback unexpectedly attempted $i");
            }
        }
        ++$recoveries;
        $attempts += $state->sent;
    }
}
check([$failures, $recoveries, $attempts] === [1030, 1030, 132355], 'Incomplete preflight matrix.');
printf("Preflight model: %d injected failures, %d successful reuse dispatches, %d accepted routes after recovery, no mismatches.\n", $failures, $recoveries, $attempts);
