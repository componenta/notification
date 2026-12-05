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

function same(mixed $expected, mixed $actual): void
{
    if (class_exists(\PHPUnit\Framework\Assert::class)) {
        \PHPUnit\Framework\Assert::assertSame($expected, $actual);
        return;
    }
    if ($expected !== $actual) {
        throw new LogicException('Expected ' . var_export($expected, true) . '; got ' . var_export($actual, true));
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
        'named variadic keys preserve ordered list semantics' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            $group = new DeliveryGroup(route('0', 'mail'), alt: route('00', 'mail'));
            $plan = new DeliveryPlan(first: $group, second: new DeliveryGroup(route('b', 'mail')));
            $report = notifier($plan, provider: $mail)->send(notification(), recipient());
            same(['0', '00', 'b'], array_map(static fn ($r) => $r->routeId, $report->routes));
            same([0, 1, 2], array_keys($report->routes));
            same([SubmissionStatus::Accepted, null, SubmissionStatus::Accepted], array_map(static fn ($r) => $r->result?->status, $report->routes));
        },
    ];
}
