<?php
declare(strict_types=1);

namespace Componenta\Notification\Tests\DispatchModel;

use Componenta\Notification\{BasicNotification, CallbackRouteResolver, ChannelInterface, ChannelMessageInterface, Delivery, DeliveryGroup, DeliveryPlan, DispatchException, Notifier, Recipient, Route, SubmissionResult};
use LogicException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

require __DIR__ . '/bootstrap.php';

final readonly class ProbeMessage implements ChannelMessageInterface
{
    public function __construct(public string $channel, public string $routeId, public string $outcome) {}
}

final class Probe implements ChannelInterface
{
    public readonly string $name;
    /** @var list<string> */
    public array $checked = [];
    /** @var list<Delivery> */
    public array $attempts = [];
    public readonly RuntimeException $failure;

    public function __construct(public readonly int $routeCount)
    {
        $this->name = 'probe';
        $this->failure = new RuntimeException('provider exception');
    }

    public function supports(ChannelMessageInterface $message): bool
    {
        if (!$message instanceof ProbeMessage || $message->channel !== $this->name) {
            return false;
        }
        $this->checked[] = $message->routeId;
        return true;
    }

    public function send(Delivery $delivery): SubmissionResult
    {
        if (count($this->checked) !== $this->routeCount || !$delivery->route->message instanceof ProbeMessage) {
            throw new LogicException('Submission before complete preflight or with incompatible message.');
        }
        $this->attempts[] = $delivery;
        return match ($delivery->route->message->outcome) {
            'a' => SubmissionResult::accepted('receipt'),
            'r' => SubmissionResult::rejected('refused'),
            'v' => SubmissionResult::unavailable('offline'),
            'u' => SubmissionResult::unknown('timeout'),
            'x' => throw $this->failure,
        };
    }
}

/** @param list<string> $groups */
function verify(array $groups): int
{
    // Each group contributes its prefix ending at the first terminal symbol.
    // Only an actually attempted interruption truncates the concatenated trace.
    $expectedGroups = [];
    foreach ($groups as $group) {
        $attempted = min(strlen($group), strcspn($group, 'aux') + 1);
        $expectedGroups[] = substr($group, 0, $attempted) . str_repeat('-', strlen($group) - $attempted);
    }
    $expected = implode('', $expectedGroups);
    $interruption = strpos($expected, 'x');
    if ($interruption !== false) {
        $expected = substr($expected, 0, $interruption + 1) . str_repeat('-', strlen($expected) - $interruption - 1);
    }
    $probe = new Probe(strlen($expected));
    $planGroups = [];
    $ids = [];
    $groupIndices = [];
    $plannedRoutes = [];
    foreach ($groups as $index => $group) {
        $routes = [];
        foreach (str_split($group) as $symbol) {
            $id = 'r' . count($ids);
            $ids[] = $id;
            $groupIndices[] = $index;
            $routes[] = $plannedRoutes[$id] = new Route($id, new ProbeMessage('probe', $id, $symbol));
        }
        $planGroups[] = new DeliveryGroup(...$routes);
    }
    $plan = new DeliveryPlan(...$planGroups);
    $notification = new BasicNotification('order-42', 'order.created');
    $recipient = new Recipient('tenant:7:user:42', 'en');
    $notifier = new Notifier(new CallbackRouteResolver(static fn () => $plan), $probe);
    $cause = null;
    try {
        $report = $notifier->send($notification, $recipient);
    } catch (DispatchException $error) {
        $cause = $error;
        $report = $error->partialReport;
    }
    $failedId = $interruption === false ? null : $ids[$interruption];
    if (($cause?->getPrevious()) !== ($interruption === false ? null : $probe->failure)
        || $cause?->failedRouteId !== $failedId || $report->interruptedRouteId !== $failedId
        || $report->notificationId !== $notification->id || $report->notificationType !== $notification->type
        || $report->recipientId !== $recipient->id || $probe->checked !== $ids
        || count($report->routes) !== count($ids) || count($report->groups) !== count($groups)) {
        throw new LogicException('Dispatch metadata or preflight mismatch: ' . implode('/', $groups));
    }
    $expectedAttempts = [];
    $states = ['a' => 'accepted', 'r' => 'rejected', 'v' => 'unavailable', 'u' => 'unknown', 'x' => 'unknown', '-' => null];
    $codes = ['a' => null, 'r' => 'refused', 'v' => 'offline', 'u' => 'timeout', 'x' => 'channel_exception', '-' => null];
    foreach (str_split($expected) as $offset => $symbol) {
        $route = $report->routes[$offset];
        $id = $ids[$offset];
        $hash = hash('sha256', implode("\0", ['componenta.notification.v1', 'order.created', 'order-42', 'tenant:7:user:42', $id, 'probe']));
        if ($route->routeId !== $id || $route->channel !== 'probe' || $route->deliveryId !== $hash
            || $route->groupIndex !== $groupIndices[$offset] || $route->interrupted !== ($symbol === 'x')
            || $route->result?->status->value !== $states[$symbol] || $route->result?->code !== $codes[$symbol]
            || $route->result?->providerReference !== ($symbol === 'a' ? 'receipt' : null)) {
            throw new LogicException('Route mismatch at ' . $id . ': ' . implode('/', $groups));
        }
        if ($symbol !== '-') {
            $expectedAttempts[] = $id;
        }
    }
    $actualAttempts = [];
    foreach ($probe->attempts as $delivery) {
        if ($delivery->recipient !== $recipient || $delivery->notificationId !== $notification->id
            || $delivery->notificationType !== $notification->type || $delivery->route !== ($plannedRoutes[$delivery->route->id] ?? null)) {
            throw new LogicException('Incorrect delivery request.');
        }
        $actualAttempts[] = $delivery->route->id;
    }
    if ($actualAttempts !== $expectedAttempts) {
        throw new LogicException('Submission order or cardinality mismatch.');
    }
    $offset = 0;
    foreach ($groups as $index => $group) {
        $length = strlen($group);
        $trace = substr($expected, $offset, $length);
        $status = match (true) {
            str_contains($trace, 'a') => 'accepted',
            strpbrk($trace, 'ux') !== false => 'unknown',
            str_contains($trace, 'r') || str_contains($trace, 'v') => 'exhausted',
            default => 'not_attempted',
        };
        $result = $report->groups[$index];
        if ($result->index !== $index || $result->status->value !== $status || $result->routes !== array_slice($report->routes, $offset, $length)) {
            throw new LogicException('Group projection mismatch.');
        }
        $offset += $length;
    }
    return strlen($expected);
}

$cases = [[], [str_repeat('r', 256)], [str_repeat('v', 255) . 'a'], array_fill(0, 256, 'a'), array_fill(0, 256, 'u')];
// Every possible interruption position, both inside a long fallback chain and
// across independent groups. An interruption on a skipped alternative is inert.
for ($i = 0; $i < 256; ++$i) {
    $cases[] = [str_repeat('r', $i) . 'x' . str_repeat('a', 255 - $i)];
    $cases[] = str_split(str_repeat('a', $i) . 'x' . str_repeat('a', 255 - $i));
    $tail = 255 - $i;
    $cases[] = $tail === 0 ? ['a' . str_repeat('x', $i)] : ['a' . str_repeat('x', $i), str_repeat('r', $tail)];
}
$random = new Randomizer(new Mt19937(71835));
for ($i = 0; $i < 2048; ++$i) {
    $remaining = $i % 2 === 0 ? 256 : $random->getInt(1, 256);
    $groups = [];
    $alphabet = ['arvux', 'rrrrva', 'rrrrvu', 'av', 'rv'][$i % 5];
    while ($remaining > 0) {
        $length = $random->getInt(1, min($remaining, 32));
        $group = '';
        for ($j = 0; $j < $length; ++$j) {
            $group .= $alphabet[$random->getInt(0, strlen($alphabet) - 1)];
        }
        $groups[] = $group;
        $remaining -= $length;
    }
    $cases[] = $groups;
}
$routes = 0;
foreach ($cases as $groups) {
    $routes += verify($groups);
}
printf("Dispatch model: %d plans, %d planned routes, no mismatches.\n", count($cases), $routes);
