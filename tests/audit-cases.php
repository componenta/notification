<?php
declare(strict_types=1);

namespace Componenta\Notification\Tests;

use Componenta\Notification\{CallbackRouteResolver, ChannelInterface, ChannelMessageInterface, Delivery, DeliveryGroup, DeliveryGroupResult, DeliveryPlan, DeliveryReport, DispatchException, Notifier, Route, RouteResult, SubmissionResult};
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameterValue;
use Throwable;

/** @param list<int> $positions */
function assertSensitiveTraceArguments(Throwable $error, string $class, string $method, array $positions): void
{
    foreach ($error->getTrace() as $frame) {
        if (($frame['class'] ?? null) !== $class || $frame['function'] !== $method) {
            continue;
        }
        foreach ($positions as $position) {
            same(true, ($frame['args'][$position] ?? null) instanceof SensitiveParameterValue);
        }
        return;
    }
    throw new LogicException("Expected trace frame {$class}::{$method}.");
}

/** @param \Closure(): void $check */
function withTraceArguments(\Closure $check): void
{
    $previous = ini_set('zend.exception_ignore_args', '0');
    if ($previous === false || ini_get('zend.exception_ignore_args') !== '0') {
        throw new LogicException('Unable to enable exception trace arguments for the test.');
    }
    try {
        $check();
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }
}

/** @return array<string, \Closure(): void> */
function auditCases(): array
{
    return [
        'preflight and resolver failures redact sensitive arguments in core frames' => static function (): void {
            withTraceArguments(static function (): void {
                $plan = new DeliveryPlan(new DeliveryGroup(new Route('a', new FixtureMessage('mail', 'private-body'))));
                $n = notifier(new DeliveryPlan());
                $error = throws(InvalidArgumentException::class, static fn () => $n->send(notification(), recipient(), $plan));
                assertSensitiveTraceArguments($error, Notifier::class, 'send', [0, 1, 2]);

                $n = new Notifier(new CallbackRouteResolver(static fn () => throw new RuntimeException('routing failed')));
                $error = throws(RuntimeException::class, static fn () => $n->send(notification(), recipient(), null));
                assertSensitiveTraceArguments($error, CallbackRouteResolver::class, 'resolve', [0, 1]);
                assertSensitiveTraceArguments($error, Notifier::class, 'send', [0, 1, 2]);
            });
        },
        'rejected configuration and plans redact sensitive variadic arguments' => static function (): void {
            withTraceArguments(static function (): void {
                $resolver = new CallbackRouteResolver(static fn () => new DeliveryPlan());
                $a = new SpyChannel('mail', SubmissionResult::accepted());
                $b = new SpyChannel('mail', SubmissionResult::accepted());
                $error = throws(InvalidArgumentException::class, static fn () => new Notifier($resolver, $a, $b));
                assertSensitiveTraceArguments($error, Notifier::class, '__construct', [0, 1, 2]);

                $first = new DeliveryGroup(route('same', 'mail'));
                $second = new DeliveryGroup(route('same', 'sms'));
                $error = throws(InvalidArgumentException::class, static fn () => new DeliveryPlan($first, $second));
                assertSensitiveTraceArguments($error, DeliveryPlan::class, '__construct', [0, 1]);
            });
        },
        'invalid submission results redact opaque provider references' => static function (): void {
            withTraceArguments(static function (): void {
                $reference = str_repeat('secret', 200);
                $error = throws(InvalidArgumentException::class, static fn () => SubmissionResult::accepted($reference));
                assertSensitiveTraceArguments($error, SubmissionResult::class, 'accepted', [0]);
                assertSensitiveTraceArguments($error, SubmissionResult::class, '__construct', [2]);
                $error = throws(InvalidArgumentException::class, static fn () => SubmissionResult::unknown('timeout', $reference));
                assertSensitiveTraceArguments($error, SubmissionResult::class, 'unknown', [1]);
                assertSensitiveTraceArguments($error, SubmissionResult::class, '__construct', [2]);
            });
        },
        'invalid public report arguments redact submission objects' => static function (): void {
            withTraceArguments(static function (): void {
                $result = SubmissionResult::accepted('opaque-private-reference');
                $error = throws(InvalidArgumentException::class, static fn () => new RouteResult(-1, 'a', 'mail', str_repeat('a', 64), $result));
                assertSensitiveTraceArguments($error, RouteResult::class, '__construct', [4]);
                $route = new RouteResult(0, 'a', 'mail', str_repeat('a', 64), $result);
                $error = throws(InvalidArgumentException::class, static fn () => new DeliveryReport('order-42', 'order.created', recipient()->id, $route));
                assertSensitiveTraceArguments($error, DeliveryReport::class, '__construct', [3]);
            });
        },
        'invalid route, delivery, group and exception construction redacts sensitive object arguments' => static function (): void {
            withTraceArguments(static function (): void {
                $message = new FixtureMessage('mail', 'private-body');
                $error = throws(InvalidArgumentException::class, static fn () => new Route('', $message));
                assertSensitiveTraceArguments($error, Route::class, '__construct', [1]);
                $route = new Route('a', $message);
                $error = throws(InvalidArgumentException::class, static fn () => new Delivery('', 'type', recipient(), $route));
                assertSensitiveTraceArguments($error, Delivery::class, '__construct', [2, 3]);
                $routes = array_fill(0, 257, $route);
                $error = throws(InvalidArgumentException::class, static fn () => new DeliveryGroup(...$routes));
                assertSensitiveTraceArguments($error, DeliveryGroup::class, '__construct', [0, 1, 256]);

                $delivery = new Delivery('order-42', 'order.created', recipient(), $route);
                $result = new RouteResult(0, 'a', 'mail', $delivery->id, SubmissionResult::accepted('opaque-private-reference'));
                $error = throws(InvalidArgumentException::class, static fn () => new DeliveryGroupResult($result, $result));
                assertSensitiveTraceArguments($error, DeliveryGroupResult::class, '__construct', [0, 1]);
                $report = new DeliveryReport('order-42', 'order.created', recipient()->id, $result);
                $cause = new RuntimeException('external detail');
                $error = throws(InvalidArgumentException::class, static fn () => new DispatchException('a', $report, $cause));
                assertSensitiveTraceArguments($error, DispatchException::class, '__construct', [1, 2]);
            });
        },
        'explicit repeated dispatch starts fresh after interruption without changing the prior report' => static function (): void {
            $channel = new class implements ChannelInterface {
                public string $name = 'mail';
                /** @var list<string> */
                public array $attempts = [];
                private bool $failOnce = true;
                public function supports(ChannelMessageInterface $message): bool { return $message instanceof FixtureMessage; }
                public function send(Delivery $delivery): SubmissionResult
                {
                    $id = $delivery->route->id;
                    $this->attempts[] = $id;
                    if ($id === 'first') {
                        return SubmissionResult::rejected('invalid');
                    }
                    if ($id === 'second' && $this->failOnce) {
                        $this->failOnce = false;
                        throw new RuntimeException('interrupted');
                    }
                    return SubmissionResult::accepted();
                }
            };
            $plan = new DeliveryPlan(
                new DeliveryGroup(route('first', 'mail'), route('second', 'mail'), route('third', 'mail')),
                new DeliveryGroup(route('independent', 'mail')),
            );
            $n = notifier($plan, $channel);
            $error = throws(DispatchException::class, static fn () => $n->send(notification(), recipient()));
            if (!$error instanceof DispatchException) { throw new LogicException('Wrong exception type.'); }
            $previous = $error->partialReport;
            same(['first', 'second'], $channel->attempts);
            $current = $n->send(notification(), recipient());
            same(['first', 'second', 'first', 'second', 'independent'], $channel->attempts);
            same('second', $previous->interruptedRouteId);
            same(['rejected', 'unknown', null, null], array_map(static fn ($r) => $r->result?->status->value, $previous->routes));
            same(null, $current->interruptedRouteId);
            same(['rejected', 'accepted', null, 'accepted'], array_map(static fn ($r) => $r->result?->status->value, $current->routes));
            same(array_map(static fn ($r) => $r->deliveryId, $previous->routes), array_map(static fn ($r) => $r->deliveryId, $current->routes));
        },
    ];
}
