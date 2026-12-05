<?php
declare(strict_types=1);

namespace Componenta\Notification\Tests\ChannelModel;

use Componenta\Notification\{BasicNotification, CallbackRouteResolver, ChannelInterface, ChannelMessageInterface, Delivery, DeliveryGroup, DeliveryPlan, DispatchException, Notifier, NotificationInterface, Recipient, Route, SubmissionResult};
use InvalidArgumentException;
use LogicException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Throwable;
use TypeError;

require __DIR__ . '/bootstrap.php';

final readonly class Message implements ChannelMessageInterface
{
    public function __construct(
        public string $channel,
        public string $routeId,
        public string $outcome,
        public string $reference,
        public string $preflight = 'ok',
    ) {}
}

final class Trace
{
    /** @var array<string, string> */
    public array $checked = [];
    /** @var list<array{string, Delivery}> */
    public array $attempts = [];
    public readonly RuntimeException $error;
    public int $resolutions = 0;

    public function __construct(public readonly int $routeCount)
    {
        $this->error = new RuntimeException('external fixture error');
    }
}

final readonly class Channel implements ChannelInterface
{
    public function __construct(public string $name, private Trace $trace) {}

    public function supports(ChannelMessageInterface $message): bool
    {
        if (!$message instanceof Message || $message->channel !== $this->name) {
            throw new LogicException('Preflight used the wrong channel or message.');
        }
        $this->trace->checked['route:' . $message->routeId] = $this->name;
        return match ($message->preflight) {
            'ok' => true,
            'no' => false,
            'error' => throw $this->trace->error,
            'type' => null, // Deliberate invalid return type from an extension.
        };
    }

    public function send(Delivery $delivery): SubmissionResult
    {
        $message = $delivery->route->message;
        if (!$message instanceof Message || $message->channel !== $this->name || $delivery->route->channel !== $this->name
            || count($this->trace->checked) !== $this->trace->routeCount) {
            throw new LogicException('Submission used the wrong channel or incomplete preflight.');
        }
        $this->trace->attempts[] = [$this->name, $delivery];
        return match ($message->outcome) {
            'a' => SubmissionResult::accepted($message->reference),
            'r' => SubmissionResult::rejected('refused'),
            'v' => SubmissionResult::unavailable('offline'),
            'u' => SubmissionResult::unknown('timeout', $message->reference),
            'x' => throw $this->trace->error,
            't' => null, // Simulate a return-type error after a possible effect.
        };
    }
}

function check(bool $valid, string $context): void
{
    if (!$valid) {
        throw new LogicException($context);
    }
}

/**
 * @param list<list<Message>> $groups
 * @param list<string> $registrationOrder
 */
function verify(array $groups, array $registrationOrder, string $label, bool $explicit): int
{
    $messages = array_merge([], ...$groups);
    $trace = new Trace(count($messages));
    $routes = [];
    $plan = new DeliveryPlan(...array_map(static function (array $group) use (&$routes): DeliveryGroup {
        $members = [];
        foreach ($group as $message) {
            $members[] = $routes['route:' . $message->routeId] = new Route($message->routeId, $message);
        }
        return new DeliveryGroup(...$members);
    }, $groups));
    $notification = new BasicNotification('notification:' . $label, 'Order.Created');
    $recipient = new Recipient('tenant:2:user:007', 'sv-SE');
    $resolver = new CallbackRouteResolver(static function (NotificationInterface $n, Recipient $r) use ($trace, $notification, $recipient, $plan): DeliveryPlan {
        check($n === $notification && $r === $recipient, 'Resolver input changed.');
        ++$trace->resolutions;
        return $plan;
    });
    $notifier = new Notifier($resolver, ...array_map(static fn (string $name): Channel => new Channel($name, $trace), $registrationOrder));
    $error = null;
    $report = null;
    try {
        $report = $notifier->send($notification, $recipient, $explicit ? $plan : null);
    } catch (Throwable $e) {
        $error = $e;
    }
    check($trace->resolutions === ($explicit ? 0 : 1), "$label resolver count");

    // Test the guarantee before any external submission, even when the bad
    // route would be a skipped fallback in an otherwise valid dispatch.
    $fault = null;
    foreach ($messages as $message) {
        if ($message->preflight !== 'ok') {
            $fault = $message;
            break;
        }
    }
    if ($fault !== null) {
        check($trace->attempts === [] && $report === null, "$label effect after failed preflight");
        check(match ($fault->preflight) {
            'no' => $error instanceof InvalidArgumentException,
            'error' => $error === $trace->error,
            'type' => $error instanceof TypeError,
        }, "$label preflight error classification");
        return count($messages);
    }

    $checks = [];
    foreach ($messages as $message) {
        $checks['route:' . $message->routeId] = $message->channel;
    }
    ksort($checks);
    ksort($trace->checked);
    check($trace->checked === $checks, "$label preflight did not cover planned messages");

    // The oracle operates on immutable input descriptors, not on production
    // results, channel state, or the implementation's flat-route loop.
    $expected = [];
    $expectedStatuses = [];
    $expectedDeliveryIds = [];
    $attempts = [];
    $failed = null;
    foreach ($groups as $index => $group) {
        $groupState = 'not_attempted';
        $open = $failed === null;
        foreach ($group as $message) {
            $symbol = $open ? $message->outcome : '-';
            if ($symbol !== '-') {
                $attempts[] = [$message->channel, $message->routeId];
                $groupState = match ($symbol) {
                    'a' => 'accepted', 'r', 'v' => 'exhausted', default => 'unknown',
                };
            }
            if (in_array($symbol, ['x', 't'], true)) {
                $failed = $message;
            }
            $open = $open && in_array($symbol, ['r', 'v'], true);
            $expected[] = [$index, $message, $symbol];
        }
        $expectedStatuses[] = $groupState;
    }
    if ($failed === null) {
        check($error === null && $report !== null, "$label unexpected interruption");
    } else {
        check($report === null && $error instanceof DispatchException, "$label missing DispatchException");
        check($error->failedRouteId === $failed->routeId, "$label wrong failed route");
        check($failed->outcome === 'x' ? $error->getPrevious() === $trace->error : $error->getPrevious() instanceof TypeError, "$label wrong previous cause");
        $report = $error->partialReport;
    }
    check($report->notificationId === $notification->id && $report->notificationType === $notification->type && $report->recipientId === $recipient->id, "$label report identity");
    check($report->interruptedRouteId === $failed?->routeId, "$label report interruption");
    check(count($report->routes) === count($expected), "$label wrong report size");
    foreach ($expected as $i => [$index, $message, $symbol]) {
        $r = $report->routes[$i];
        $digest = hash('sha256', implode("\0", ['componenta.notification.v1', $notification->type, $notification->id, $recipient->id, $message->routeId, $message->channel]));
        $expectedDeliveryIds['route:' . $message->routeId] = $digest;
        $status = match ($symbol) { 'a' => 'accepted', 'r' => 'rejected', 'v' => 'unavailable', 'u', 't', 'x' => 'unknown', '-' => null };
        $code = match ($symbol) { 'r' => 'refused', 'v' => 'offline', 'u' => 'timeout', 't', 'x' => 'channel_exception', default => null };
        $ref = in_array($symbol, ['a', 'u'], true) ? $message->reference : null;
        check([$r->groupIndex, $r->routeId, $r->channel, $r->deliveryId, $r->interrupted, $r->result?->status->value, $r->result?->code, $r->result?->providerReference] ===
            [$index, $message->routeId, $message->channel, $digest, in_array($symbol, ['x', 't'], true), $status, $code, $ref], "$label route mismatch at $i");
    }
    $actual = [];
    foreach ($trace->attempts as [$name, $delivery]) {
        $actual[] = [$name, $delivery->route->id];
        check($delivery->recipient === $recipient && $delivery->route === $routes['route:' . $delivery->route->id], "$label lost personalized request");
        check($delivery->notificationId === $notification->id && $delivery->notificationType === $notification->type
            && $delivery->id === $expectedDeliveryIds['route:' . $delivery->route->id], "$label delivery identity mismatch");
    }
    check($actual === $attempts, "$label actual submission sequence mismatch");
    check(array_map(static fn ($g) => $g->status->value, $report->groups) === $expectedStatuses, "$label group projection mismatch");
    $offset = 0;
    foreach ($groups as $index => $group) {
        check($report->groups[$index]->index === $index && $report->groups[$index]->routes === array_slice($report->routes, $offset, count($group)), "$label group identity mismatch");
        $offset += count($group);
    }
    return count($messages);
}

$names = ['mail', 'sms', 'push', 'in.app'];
$random = new Randomizer(new Mt19937(427061));
$routes = 0;
$plans = 0;
for ($i = 0; $i < 1024; ++$i) {
    $remaining = $i % 16 === 0 ? 256 : $random->getInt(1, 64);
    $groups = [];
    $j = 0;
    // Mixed identities include case differences and numeric-looking keys.
    $ids = ['0', '00', '01', '1', 'A', 'a', 'r:7', 'r.7'];
    $alphabet = ['arvu', 'rrrvva', 'arvux', 'arvut', 'rrrva'][$i % 5];
    while ($remaining > 0) {
        $count = $random->getInt(1, min(12, $remaining));
        $group = [];
        for ($k = 0; $k < $count; ++$k, ++$j) {
            $group[] = new Message($names[$random->getInt(0, 3)], $ids[$j] ?? 'route-' . $j, $alphabet[$random->getInt(0, strlen($alphabet) - 1)], "receipt\0\xff" . $j);
        }
        $groups[] = $group;
        $remaining -= $count;
    }
    $routes += verify($groups, $random->shuffleArray($names), 'seed-' . $i, $i % 2 === 0);
    ++$plans;
}
// All preflight failure positions, including otherwise skipped fallback routes.
for ($bad = 0; $bad < 12; ++$bad) {
    foreach (['no', 'error', 'type'] as $fault) {
        $messages = [];
        for ($i = 0; $i < 12; ++$i) {
            $messages[] = new Message($names[$i % 4], 'route-' . $i, 'a', 'receipt', $i === $bad ? $fault : 'ok');
        }
        $routes += verify(array_chunk($messages, 3), array_reverse($names), 'preflight-' . $bad . '-' . $fault, true);
        ++$plans;
    }
}
// A real accepted effect followed by a return-type failure and a separate group.
$routes += verify([
    [new Message('push', 'accepted', 'a', 'receipt')],
    [new Message('mail', 'bad-return', 't', 'unused'), new Message('sms', 'fallback', 'a', 'unused')],
    [new Message('in.app', 'later', 'a', 'unused')],
], $names, 'return-type', false);
++$plans;
printf("Channel model: %d plans, %d planned routes, no mismatches.\n", $plans, $routes);
