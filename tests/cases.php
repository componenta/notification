<?php
declare(strict_types=1);

namespace Componenta\Notification\Tests;

use Closure;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;
use Componenta\Notification\{BasicNotification, ChannelInterface, ChannelMessageInterface, Delivery, DeliveryGroup, DeliveryPlan, DispatchException, Notifier, Recipient, Route, RouteResolverInterface, SubmissionResult, SubmissionStatus};

final readonly class FixtureMessage implements ChannelMessageInterface
{
    public function __construct(public string $channel, public string $body = 'hello') {}
}

final class SpyChannel implements ChannelInterface
{
    /** @var list<Delivery> */
    public array $sent = [];

    public function __construct(public readonly string $name, private readonly SubmissionResult|Throwable $outcome, private readonly bool $supported = true) {}

    public function supports(ChannelMessageInterface $message): bool
    {
        return $this->supported && $message instanceof FixtureMessage && $message->channel === $this->name;
    }

    public function send(Delivery $delivery): SubmissionResult
    {
        $this->sent[] = $delivery;
        if ($this->outcome instanceof Throwable) {
            throw $this->outcome;
        }
        return $this->outcome;
    }
}

function notifier(DeliveryPlan $plan, ChannelInterface ...$channels): Notifier
{
    $resolver = new class($plan) implements RouteResolverInterface {
        public function __construct(private DeliveryPlan $plan) {}
        public function resolve(\Componenta\Notification\NotificationInterface $notification, Recipient $recipient): DeliveryPlan
        {
            return $this->plan;
        }
    };
    return new Notifier($resolver, ...$channels);
}

function route(string $id, string $channel): Route
{
    return new Route($id, new FixtureMessage($channel));
}

function same(mixed $expected, mixed $actual, string $context = ''): void
{
    if (class_exists(\PHPUnit\Framework\Assert::class)) {
        \PHPUnit\Framework\Assert::assertSame($expected, $actual, $context);
        return;
    }
    if ($expected !== $actual) {
        throw new LogicException(($context === '' ? '' : $context . ': ') . 'Expected ' . var_export($expected, true) . '; got ' . var_export($actual, true));
    }
}

function throws(string $type, Closure $action): Throwable
{
    try {
        $action();
    } catch (Throwable $e) {
        if (!$e instanceof $type) {
            throw $e;
        }
        if (class_exists(\PHPUnit\Framework\Assert::class)) {
            \PHPUnit\Framework\Assert::assertInstanceOf($type, $e);
        }
        return $e;
    }
    throw new LogicException('Expected ' . $type);
}

function notification(): BasicNotification
{
    return new BasicNotification('order-42', 'order.created');
}

function recipient(): Recipient
{
    return new Recipient('tenant:1:user:7', 'ru-RU');
}

/** @return array<string, Closure(): void> */
function contractCases(): array
{
    require_once __DIR__ . '/audit-cases.php';
    require_once __DIR__ . '/boundary-cases.php';
    return [
        'accepted delivery preserves the route and provider reference' => static function (): void {
            $email = new SpyChannel('mail', SubmissionResult::accepted('receipt-7'));
            $report = notifier(new DeliveryPlan(new DeliveryGroup(route('primary', 'mail'))), $email)->send(notification(), recipient());
            same(1, count($email->sent));
            same('primary', $email->sent[0]->route->id);
            same('tenant:1:user:7', $email->sent[0]->recipient->id);
            same(SubmissionStatus::Accepted, $report->routes[0]->result?->status);
            same('receipt-7', $report->routes[0]->result?->providerReference);
            same($email->sent[0]->id, $report->routes[0]->deliveryId);
        },
        'accepted primary skips the fallback but sends the independent group' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            $sms = new SpyChannel('sms', SubmissionResult::accepted());
            $app = new SpyChannel('app', SubmissionResult::accepted());
            $plan = new DeliveryPlan(new DeliveryGroup(route('primary', 'mail'), route('fallback', 'sms')), new DeliveryGroup(route('in-app', 'app')));
            $report = notifier($plan, $mail, $sms, $app)->send(notification(), recipient());
            same([SubmissionStatus::Accepted, null, SubmissionStatus::Accepted], array_map(static fn ($r) => $r->result?->status, $report->routes));
            same(0, count($sms->sent));
            same(1, count($app->sent));
        },
        'definitive rejection and unavailability allow ordered fallback' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::rejected('invalid_address'));
            $sms = new SpyChannel('sms', SubmissionResult::unavailable('offline'));
            $app = new SpyChannel('app', SubmissionResult::accepted());
            $plan = new DeliveryPlan(new DeliveryGroup(route('a', 'mail'), route('b', 'sms'), route('c', 'app')));
            $report = notifier($plan, $mail, $sms, $app)->send(notification(), recipient());
            same([SubmissionStatus::Rejected, SubmissionStatus::Unavailable, SubmissionStatus::Accepted], array_map(static fn ($r) => $r->result?->status, $report->routes));
            same([1, 1, 1], [count($mail->sent), count($sms->sent), count($app->sent)]);
        },
        'unknown acceptance never activates fallback but independent delivery continues' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::unknown('timeout', 'request-9'));
            $sms = new SpyChannel('sms', SubmissionResult::accepted());
            $app = new SpyChannel('app', SubmissionResult::accepted());
            $plan = new DeliveryPlan(new DeliveryGroup(route('a', 'mail'), route('b', 'sms')), new DeliveryGroup(route('c', 'app')));
            $report = notifier($plan, $mail, $sms, $app)->send(notification(), recipient());
            same([SubmissionStatus::Unknown, null, SubmissionStatus::Accepted], array_map(static fn ($r) => $r->result?->status, $report->routes));
            same('request-9', $report->routes[0]->result?->providerReference);
            same(0, count($sms->sent));
        },
        'unregistered channel rejects the entire plan before submission' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            $plan = new DeliveryPlan(new DeliveryGroup(route('a', 'mail')), new DeliveryGroup(route('b', 'missing')));
            throws(InvalidArgumentException::class, static fn () => notifier($plan, $mail)->send(notification(), recipient()));
            same([], $mail->sent);
        },
        'unsupported message even on a fallback prevents all external effects' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            $sms = new SpyChannel('sms', SubmissionResult::accepted(), false);
            $plan = new DeliveryPlan(new DeliveryGroup(route('a', 'mail'), route('b', 'sms')));
            throws(InvalidArgumentException::class, static fn () => notifier($plan, $mail, $sms)->send(notification(), recipient()));
            same([], $mail->sent);
            same([], $sms->sent);
        },
        'duplicate route identity is rejected across independent groups' => static function (): void {
            throws(InvalidArgumentException::class, static fn () => new DeliveryPlan(new DeliveryGroup(route('0', 'mail')), new DeliveryGroup(route('0', 'sms'))));
        },
        'duplicate channel registrations are rejected instead of silently overwritten' => static function (): void {
            $a = new SpyChannel('mail', SubmissionResult::accepted());
            $b = new SpyChannel('mail', SubmissionResult::rejected('no'));
            throws(InvalidArgumentException::class, static fn () => notifier(new DeliveryPlan(), $a, $b));
        },
        'unexpected channel exception exposes partial results and stops all remaining sends' => static function (): void {
            $error = new RuntimeException('external detail');
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            $sms = new SpyChannel('sms', $error);
            $app = new SpyChannel('app', SubmissionResult::accepted());
            $plan = new DeliveryPlan(new DeliveryGroup(route('a', 'mail')), new DeliveryGroup(route('b', 'sms'), route('c', 'app')), new DeliveryGroup(route('d', 'app')));
            $e = throws(DispatchException::class, static fn () => notifier($plan, $mail, $sms, $app)->send(notification(), recipient()));
            if (!$e instanceof DispatchException) { throw new LogicException('Wrong exception type.'); }
            same($error, $e->getPrevious());
            same('b', $e->failedRouteId);
            same([SubmissionStatus::Accepted, SubmissionStatus::Unknown, null, null], array_map(static fn ($r) => $r->result?->status, $e->partialReport->routes));
            same([], $app->sent);
        },
        'report identifies independent groups and notification type' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            $plan = new DeliveryPlan(new DeliveryGroup(route('a', 'mail'), route('b', 'mail')), new DeliveryGroup(route('c', 'mail')));
            $report = notifier($plan, $mail)->send(notification(), recipient());
            same('order.created', $report->notificationType);
            same([0, 0, 1], array_map(static fn ($r) => $r->groupIndex, $report->routes));
        },
        'group outcomes distinguish acceptance uncertainty and exhausted alternatives' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            $sms = new SpyChannel('sms', SubmissionResult::unknown('timeout'));
            $push = new SpyChannel('push', SubmissionResult::rejected('invalid'));
            $app = new SpyChannel('app', SubmissionResult::unavailable('offline'));
            $plan = new DeliveryPlan(
                new DeliveryGroup(route('a', 'mail'), route('b', 'app')),
                new DeliveryGroup(route('c', 'sms'), route('d', 'mail')),
                new DeliveryGroup(route('e', 'push'), route('f', 'app')),
            );
            $report = notifier($plan, $mail, $sms, $push, $app)->send(notification(), recipient());
            same(['accepted', 'unknown', 'exhausted'], array_map(static fn ($g) => $g->status->value, $report->groups));
            same([0, 1, 2], array_map(static fn ($g) => $g->index, $report->groups));
            same([$report->routes[2], $report->routes[3]], $report->groups[1]->routes);
        },
        'public group reports reject impossible attempt sequences' => static function (): void {
            $make = static fn (int $group, string $id, ?SubmissionResult $result) => new \Componenta\Notification\RouteResult($group, $id, 'mail', str_repeat('a', 64), $result);
            $accepted = $make(0, 'a', SubmissionResult::accepted());
            $unknown = $make(0, 'a', SubmissionResult::unknown('timeout'));
            $rejected = $make(0, 'a', SubmissionResult::rejected('invalid'));
            $skipped = $make(0, 'a', null);
            $later = $make(0, 'b', SubmissionResult::accepted());
            foreach ([[$accepted, $later], [$unknown, $later], [$skipped, $later], [$rejected, $make(0, 'b', null)], [$accepted, $make(1, 'b', null)], [$accepted, $make(0, 'a', null)]] as [$first, $second]) {
                throws(InvalidArgumentException::class, static fn () => new \Componenta\Notification\DeliveryGroupResult($first, $second));
            }
        },
        'public route results reject malformed identifiers' => static function (): void {
            $make = static fn (int $group, string $id, string $channel, string $deliveryId) => new \Componenta\Notification\RouteResult($group, $id, $channel, $deliveryId, null);
            foreach ([[-1, 'a', 'mail', str_repeat('a', 64)], [256, 'a', 'mail', str_repeat('a', 64)], [0, '', 'mail', str_repeat('a', 64)], [0, 'a', 'Mail', str_repeat('a', 64)], [0, 'a', 'mail', str_repeat('A', 64)], [0, 'a', 'mail', 'invalid']] as $args) {
                throws(InvalidArgumentException::class, static fn () => $make(...$args));
            }
        },
        'reports reject wrong identity and noncontiguous or inconsistent groups' => static function (): void {
            $make = static function (int $group, string $id, ?SubmissionResult $result): \Componenta\Notification\RouteResult {
                $delivery = new Delivery('order-42', 'order.created', recipient(), route($id, 'mail'));
                return new \Componenta\Notification\RouteResult($group, $id, 'mail', $delivery->id, $result);
            };
            $report = static fn (...$routes) => new \Componenta\Notification\DeliveryReport('order-42', 'order.created', 'tenant:1:user:7', ...$routes);
            $accepted = $make(0, 'a', SubmissionResult::accepted());
            $unknown = $make(0, 'b', SubmissionResult::unknown('timeout'));
            $skipped = $make(1, 'c', null);
            foreach ([[$make(1, 'a', SubmissionResult::accepted())], [$accepted, $make(2, 'b', SubmissionResult::accepted())], [$accepted, $make(1, 'a', SubmissionResult::accepted())], [$accepted, $skipped], [$unknown, $skipped, $make(2, 'd', SubmissionResult::accepted())], [$unknown, $make(1, 'e', SubmissionResult::accepted()), $make(2, 'f', null)], [new \Componenta\Notification\RouteResult(0, 'a', 'mail', str_repeat('0', 64), SubmissionResult::accepted())]] as $routes) {
                throws(InvalidArgumentException::class, static fn () => $report(...$routes));
            }
            throws(InvalidArgumentException::class, static fn () => new \Componenta\Notification\DeliveryReport('', 'type', 'recipient'));
            same(['unknown', 'not_attempted'], array_map(static fn ($g) => $g->status->value, $report(new \Componenta\Notification\RouteResult(0, 'b', 'mail', $unknown->deliveryId, SubmissionResult::unknown('channel_exception'), interrupted: true), $skipped)->groups));
        },
        'ordinary uncertainty cannot justify an interrupted report' => static function (): void {
            $a = new Delivery('order-42', 'order.created', recipient(), route('a', 'mail'));
            $b = new Delivery('order-42', 'order.created', recipient(), route('b', 'mail'));
            $unknown = new \Componenta\Notification\RouteResult(0, 'a', 'mail', $a->id, SubmissionResult::unknown('channel_exception'));
            $skipped = new \Componenta\Notification\RouteResult(1, 'b', 'mail', $b->id, null);
            throws(InvalidArgumentException::class, static fn () => new \Componenta\Notification\DeliveryReport('order-42', 'order.created', recipient()->id, $unknown, $skipped));
        },
        'a dispatch exception identifies the explicitly interrupted route' => static function (): void {
            $delivery = new Delivery('order-42', 'order.created', recipient(), route('a', 'mail'));
            $cause = new RuntimeException('external detail');
            $result = new \Componenta\Notification\RouteResult(0, 'a', 'mail', $delivery->id, SubmissionResult::unknown('channel_exception'));
            $completed = new \Componenta\Notification\DeliveryReport('order-42', 'order.created', recipient()->id, $result);
            throws(InvalidArgumentException::class, static fn () => new DispatchException('a', $completed, $cause));
            $interrupted = new \Componenta\Notification\RouteResult(0, 'a', 'mail', $delivery->id, SubmissionResult::unknown('channel_exception'), interrupted: true);
            $report = new \Componenta\Notification\DeliveryReport('order-42', 'order.created', recipient()->id, $interrupted);
            throws(InvalidArgumentException::class, static fn () => new DispatchException('b', $report, $cause));
            $exception = new DispatchException('a', $report, $cause);
            same($report, $exception->partialReport);
            same($cause, $exception->getPrevious());
        },
        'an explicit interruption requires an unknown result and forbids later attempts' => static function (): void {
            $a = new Delivery('order-42', 'order.created', recipient(), route('a', 'mail'));
            $b = new Delivery('order-42', 'order.created', recipient(), route('b', 'mail'));
            foreach ([null, SubmissionResult::accepted(), SubmissionResult::rejected('no'), SubmissionResult::unavailable('offline')] as $outcome) {
                throws(InvalidArgumentException::class, static fn () => new \Componenta\Notification\RouteResult(0, 'a', 'mail', $a->id, $outcome, interrupted: true));
            }
            $interrupted = new \Componenta\Notification\RouteResult(0, 'a', 'mail', $a->id, SubmissionResult::unknown('channel_exception'), interrupted: true);
            foreach ([SubmissionResult::accepted(), SubmissionResult::unknown('timeout')] as $outcome) {
                $later = new \Componenta\Notification\RouteResult(1, 'b', 'mail', $b->id, $outcome);
                throws(InvalidArgumentException::class, static fn () => new \Componenta\Notification\DeliveryReport('order-42', 'order.created', recipient()->id, $interrupted, $later));
            }
            $skipped = new \Componenta\Notification\RouteResult(0, 'a', 'mail', $a->id, null);
            $lateInterrupt = new \Componenta\Notification\RouteResult(1, 'b', 'mail', $b->id, SubmissionResult::unknown('channel_exception'), interrupted: true);
            throws(InvalidArgumentException::class, static fn () => new \Componenta\Notification\DeliveryReport('order-42', 'order.created', recipient()->id, $skipped, $lateInterrupt));
        },
        'standalone groups reject more routes than can occur in a plan or report' => static function (): void {
            $routes = [];
            $results = [];
            for ($i = 0; $i < 257; ++$i) {
                $route = route('r' . $i, 'mail');
                $routes[] = $route;
                $delivery = new Delivery('order-42', 'order.created', recipient(), $route);
                $results[] = new \Componenta\Notification\RouteResult(0, $route->id, 'mail', $delivery->id, SubmissionResult::rejected('no'));
            }
            same(256, count((new DeliveryGroup(...array_slice($routes, 0, 256)))->routes));
            same(256, count((new \Componenta\Notification\DeliveryGroupResult(...array_slice($results, 0, 256)))->routes));
            throws(InvalidArgumentException::class, static fn () => new DeliveryGroup(...$routes));
            throws(InvalidArgumentException::class, static fn () => new \Componenta\Notification\DeliveryGroupResult(...$results));
        },
        'reports enforce the same route bound as plans' => static function (): void {
            $routes = [];
            for ($i = 0; $i < 257; ++$i) {
                $delivery = new Delivery('order-42', 'order.created', recipient(), route('r' . $i, 'mail'));
                $routes[] = new \Componenta\Notification\RouteResult(0, $delivery->route->id, 'mail', $delivery->id, SubmissionResult::rejected('invalid'));
            }
            $make = static fn (...$routes) => new \Componenta\Notification\DeliveryReport('order-42', 'order.created', 'tenant:1:user:7', ...$routes);
            $report = $make(...array_slice($routes, 0, 256));
            same(256, count($report->routes));
            same('exhausted', $report->groups[0]->status->value);
            throws(InvalidArgumentException::class, static fn () => $make(...$routes));
        },
        'all two-group outcome combinations preserve the dispatch contract' => static function (): void {
            $outcomes = [
                'a' => SubmissionResult::accepted(),
                'r' => SubmissionResult::rejected('invalid'),
                'v' => SubmissionResult::unavailable('offline'),
                'u' => SubmissionResult::unknown('timeout'),
                'x' => new RuntimeException('provider exception'),
            ];
            // Rows: attempted route statuses, group status, failing offset (if any).
            $table = [
                'a' => ['*' => [['accepted', null], 'accepted', null]],
                'u' => ['*' => [['unknown', null], 'unknown', null]],
                'x' => ['*' => [['unknown', null], 'unknown', 0]],
                'r' => [
                    'a' => [['rejected', 'accepted'], 'accepted', null],
                    'r' => [['rejected', 'rejected'], 'exhausted', null],
                    'v' => [['rejected', 'unavailable'], 'exhausted', null],
                    'u' => [['rejected', 'unknown'], 'unknown', null],
                    'x' => [['rejected', 'unknown'], 'unknown', 1],
                ],
                'v' => [
                    'a' => [['unavailable', 'accepted'], 'accepted', null],
                    'r' => [['unavailable', 'rejected'], 'exhausted', null],
                    'v' => [['unavailable', 'unavailable'], 'exhausted', null],
                    'u' => [['unavailable', 'unknown'], 'unknown', null],
                    'x' => [['unavailable', 'unknown'], 'unknown', 1],
                ],
            ];
            foreach ($outcomes as $a => $first) {
                foreach ($outcomes as $b => $second) {
                    foreach ($outcomes as $c => $third) {
                        foreach ($outcomes as $d => $fourth) {
                            $left = $table[$a][$b] ?? $table[$a]['*'];
                            $right = $left[2] !== null ? [[null, null], 'not_attempted', null] : ($table[$c][$d] ?? $table[$c]['*']);
                            $failure = $left[2] ?? ($right[2] !== null ? 2 + $right[2] : null);
                            $channels = [new SpyChannel('a', $first), new SpyChannel('b', $second), new SpyChannel('c', $third), new SpyChannel('d', $fourth)];
                            $plan = new DeliveryPlan(new DeliveryGroup(route('a', 'a'), route('b', 'b')), new DeliveryGroup(route('c', 'c'), route('d', 'd')));
                            $notifier = notifier($plan, ...$channels);
                            if ($failure === null) {
                                $report = $notifier->send(notification(), recipient());
                            } else {
                                $e = throws(DispatchException::class, static fn () => $notifier->send(notification(), recipient()));
                                if (!$e instanceof DispatchException) { throw new LogicException('Wrong exception type.'); }
                                same(['a', 'b', 'c', 'd'][$failure], $e->failedRouteId);
                                same([$first, $second, $third, $fourth][$failure], $e->getPrevious());
                                $report = $e->partialReport;
                            }
                            same($failure === null ? null : ['a', 'b', 'c', 'd'][$failure], $report->interruptedRouteId);
                            same(array_map(static fn (int $offset): bool => $offset === $failure, [0, 1, 2, 3]), array_map(static fn ($r): bool => $r->interrupted, $report->routes));
                            $expected = [...$left[0], ...$right[0]];
                            same($expected, array_map(static fn ($r) => $r->result?->status->value, $report->routes));
                            same([$left[1], $right[1]], array_map(static fn ($g) => $g->status->value, $report->groups));
                            foreach ($channels as $i => $channel) {
                                same($expected[$i] === null ? 0 : 1, count($channel->sent));
                            }
                        }
                    }
                }
            }
        },
        'routing is bounded at 256 routes' => static function (): void {
            $routes = [];
            for ($i = 0; $i < 257; ++$i) {
                $routes[] = new DeliveryGroup(route('r' . $i, 'mail'));
            }
            same(256, count((new DeliveryPlan(...array_slice($routes, 0, 256)))->groups));
            throws(InvalidArgumentException::class, static fn () => new DeliveryPlan(...$routes));
        },
        'delivery identity is stable and separates channel recipient type and route' => static function (): void {
            $first = new Delivery('order-42', 'order.created', recipient(), route('primary', 'mail'));
            same('1cdf5390e758c1d9523fab07b43efd9b2627540ab104720d1bd7d8d523770c02', $first->id);
            same($first->id, (new Delivery('order-42', 'order.created', recipient(), route('primary', 'mail')))->id);
            $other = [
                new Delivery('order-43', 'order.created', recipient(), route('primary', 'mail')),
                new Delivery('order-42', 'order.paid', recipient(), route('primary', 'mail')),
                new Delivery('order-42', 'order.created', new Recipient('other'), route('primary', 'mail')),
                new Delivery('order-42', 'order.created', recipient(), route('other', 'mail')),
                new Delivery('order-42', 'order.created', recipient(), route('primary', 'sms')),
            ];
            same(6, count(array_unique([$first->id, ...array_map(static fn (Delivery $d) => $d->id, $other)])));
        },
        'callback resolver personalizes routing and explicit plan overrides it' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            $resolver = new \Componenta\Notification\CallbackRouteResolver(static function (\Componenta\Notification\NotificationInterface $n, Recipient $r): DeliveryPlan {
                return new DeliveryPlan(new DeliveryGroup(new Route('email', new FixtureMessage('mail', $n->type . ':' . $r->locale))));
            });
            $notifier = new Notifier($resolver, $mail);
            $notifier->send(notification(), recipient());
            same('order.created:ru-RU', $mail->sent[0]->route->message->body);
            $report = $notifier->send(notification(), recipient(), new DeliveryPlan());
            same([], $report->routes);
            same(1, count($mail->sent));
        },
        'empty resolved plan is not a successful submission' => static function (): void {
            $report = notifier(new DeliveryPlan())->send(notification(), recipient());
            same([], $report->routes);
            same('order-42', $report->notificationId);
            same('tenant:1:user:7', $report->recipientId);
        },
        'invalid identity and channel tokens are rejected without submission' => static function (): void {
            foreach (['', 'a b', "a\n", "a\0b", str_repeat('a', 129)] as $id) {
                throws(InvalidArgumentException::class, static fn () => new BasicNotification($id, 'type'));
                throws(InvalidArgumentException::class, static fn () => new Recipient($id));
                throws(InvalidArgumentException::class, static fn () => route($id, 'mail'));
            }
            foreach (['', 'Mail', '9mail', 'mail/other', str_repeat('a', 65)] as $channel) {
                throws(InvalidArgumentException::class, static fn () => route('a', $channel));
            }
            same('0', (new Recipient('0'))->id);
            same(str_repeat('a', 128), (new BasicNotification(str_repeat('a', 128), 'type'))->id);
        },
        'result factories preserve closed outcome semantics and reject invalid diagnostics' => static function (): void {
            $result = SubmissionResult::accepted('0');
            same(SubmissionStatus::Accepted, $result->status);
            same(null, $result->code);
            same('0', $result->providerReference);
            same('offline', SubmissionResult::unavailable('offline')->code);
            same(null, SubmissionResult::rejected('invalid')->providerReference);
            throws(InvalidArgumentException::class, static fn () => SubmissionResult::unknown('bad error'));
            throws(InvalidArgumentException::class, static fn () => SubmissionResult::accepted(''));
            throws(InvalidArgumentException::class, static fn () => SubmissionResult::accepted(str_repeat('r', 1025)));
        },
        'all known non-acceptance results are retained if alternatives are exhausted' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::rejected('invalid'));
            $sms = new SpyChannel('sms', SubmissionResult::unavailable('offline'));
            $report = notifier(new DeliveryPlan(new DeliveryGroup(route('a', 'mail'), route('b', 'sms'))), $mail, $sms)->send(notification(), recipient());
            same([SubmissionStatus::Rejected, SubmissionStatus::Unavailable], array_map(static fn ($r) => $r->result?->status, $report->routes));
            same(['a', 'b'], array_map(static fn ($r) => $r->routeId, $report->routes));
        },
        'resolver errors leave channels untouched and retain the original exception' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            $failure = new RuntimeException('routing failed');
            $resolver = new \Componenta\Notification\CallbackRouteResolver(static fn () => throw $failure);
            $n = new Notifier($resolver, $mail);
            same($failure, throws(RuntimeException::class, static fn () => $n->send(notification(), recipient())));
            same([], $mail->sent);
        },
        'a resolver returning the wrong type fails before channel submission' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            // Deliberately violate the extension return contract; PHP checks the
            // result at the CallbackRouteResolver boundary before preflight.
            $resolver = new \Componenta\Notification\CallbackRouteResolver(static fn () => null);
            $n = new Notifier($resolver, $mail);
            throws(\TypeError::class, static fn () => $n->send(notification(), recipient()));
            same([], $mail->sent);
        },
        'an invalid channel return after an effect preserves prior acceptance and stops dispatch' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted('receipt'));
            $invalid = new class implements ChannelInterface {
                public string $name = 'invalid';
                public int $calls = 0;
                public function supports(ChannelMessageInterface $message): bool { return true; }
                public function send(Delivery $delivery): SubmissionResult
                {
                    ++$this->calls;
                    // A provider effect may already have occurred when PHP
                    // rejects the return value at this boundary.
                    return null;
                }
            };
            $later = new SpyChannel('sms', SubmissionResult::accepted());
            $plan = new DeliveryPlan(
                new DeliveryGroup(route('first', 'mail')),
                new DeliveryGroup(route('bad', 'invalid'), route('fallback', 'sms')),
                new DeliveryGroup(route('later', 'sms')),
            );
            $n = notifier($plan, $mail, $invalid, $later);
            $error = throws(DispatchException::class, static fn () => $n->send(notification(), recipient()));
            if (!$error instanceof DispatchException) { throw new LogicException('Wrong exception type.'); }
            same(true, $error->getPrevious() instanceof \TypeError);
            same('bad', $error->failedRouteId);
            same(1, count($mail->sent));
            same(1, $invalid->calls);
            same([], $later->sent);
            same(['accepted', 'unknown', null, null], array_map(static fn ($r) => $r->result?->status->value, $error->partialReport->routes));
            same('receipt', $error->partialReport->routes[0]->result?->providerReference);
            same('channel_exception', $error->partialReport->routes[1]->result?->code);
            same(true, $error->partialReport->routes[1]->interrupted);
        },
        'a preflight exception never submits an earlier group' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            $failure = new RuntimeException('preflight failed');
            $bad = new class($failure) implements ChannelInterface {
                public string $name = 'bad';
                public function __construct(private readonly Throwable $failure) {}
                public function supports(ChannelMessageInterface $message): bool { throw $this->failure; }
                public function send(Delivery $delivery): SubmissionResult { throw new LogicException('Submission must not run.'); }
            };
            $plan = new DeliveryPlan(new DeliveryGroup(route('a', 'mail')), new DeliveryGroup(route('b', 'bad')));
            same($failure, throws(RuntimeException::class, static fn () => notifier($plan, $mail, $bad)->send(notification(), recipient())));
            same([], $mail->sent);
        },
        'an unexpected error preserves the cause without exposing it in the dispatch message' => static function (): void {
            $cause = new \TypeError('private-provider-detail');
            $mail = new SpyChannel('mail', $cause);
            $sms = new SpyChannel('sms', SubmissionResult::accepted());
            $plan = new DeliveryPlan(new DeliveryGroup(route('a', 'mail'), route('b', 'sms')));
            $error = throws(DispatchException::class, static fn () => notifier($plan, $mail, $sms)->send(notification(), recipient()));
            if (!$error instanceof DispatchException) { throw new LogicException('Wrong exception type.'); }
            same($cause, $error->getPrevious());
            same(false, str_contains($error->getMessage(), 'private-provider-detail'));
            same('a', $error->partialReport->interruptedRouteId);
            same([], $sms->sent);
        },
        'channel or message identity drift before preflight is rejected' => static function (): void {
            $channel = new class implements ChannelInterface {
                public string $name = 'mail';
                public int $calls = 0;
                public function supports(ChannelMessageInterface $message): bool { return true; }
                public function send(Delivery $delivery): SubmissionResult { ++$this->calls; return SubmissionResult::accepted(); }
            };
            $message = new class implements ChannelMessageInterface { public string $channel = 'mail'; };
            $plan = new DeliveryPlan(new DeliveryGroup(new Route('a', $message)));
            $n = notifier($plan, $channel);
            $channel->name = 'sms';
            throws(InvalidArgumentException::class, static fn () => $n->send(notification(), recipient()));
            same(0, $channel->calls);
            $channel->name = 'mail';
            $message->channel = 'sms';
            throws(InvalidArgumentException::class, static fn () => $n->send(notification(), recipient()));
            same(0, $channel->calls);
            $message->channel = 'mail';
            same(SubmissionStatus::Accepted, $n->send(notification(), recipient())->routes[0]->result?->status);
            same(1, $channel->calls);
        },
        'locale and opaque reference validation preserve their specified byte boundaries' => static function (): void {
            foreach (['', '-en', 'en-', 'en--US', 'en_US', "en\n", str_repeat('a', 129)] as $locale) {
                throws(InvalidArgumentException::class, static fn () => new Recipient('user', $locale));
            }
            same(null, (new Recipient('user'))->locale);
            same(str_repeat('a', 128), (new Recipient('user', str_repeat('a', 128)))->locale);
            $reference = str_repeat("\x00\xff", 512);
            same($reference, SubmissionResult::accepted($reference)->providerReference);
            same($reference, SubmissionResult::unknown('timeout', $reference)->providerReference);
        },
        'named variadic keys preserve ordered list semantics' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            $group = new DeliveryGroup(route('0', 'mail'), alt: route('00', 'mail'));
            $plan = new DeliveryPlan(first: $group, second: new DeliveryGroup(route('b', 'mail')));
            $report = notifier($plan, provider: $mail)->send(notification(), recipient());
            same(['0', '00', 'b'], array_map(static fn ($r) => $r->routeId, $report->routes));
            same([0, 1, 2], array_keys($report->routes));
            same([SubmissionStatus::Accepted, null, SubmissionStatus::Accepted], array_map(static fn ($r) => $r->result?->status, $report->routes));
        },
        ...auditCases(),
        ...boundaryCases(),
    ];
}
