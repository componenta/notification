<?php
declare(strict_types=1);

namespace Componenta\Notification\Tests;

use Componenta\Notification\{BasicNotification, CallbackRouteResolver, ChannelInterface, ChannelMessageInterface, Delivery, DeliveryGroup, DeliveryGroupResult, DeliveryPlan, DeliveryReport, NotificationInterface, Notifier, Recipient, Route, RouteResult, SubmissionResult, SubmissionStatus};
use Closure;
use InvalidArgumentException;
use LogicException;

/** @param Closure(string): mixed $construct */
function acceptsToken(Closure $construct, string $token, bool $valid): void
{
    $admitted = true;
    try {
        $construct($token);
    } catch (InvalidArgumentException) {
        $admitted = false;
    }
    same($valid, $admitted, 'Token (hex): ' . bin2hex($token));
}

/** @return array<string, Closure(): void> */
function boundaryCases(): array
{
    return [
        'every byte of identifier and channel alphabets is checked in both positions' => static function (): void {
            $letters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
            $lower = 'abcdefghijklmnopqrstuvwxyz';
            $digits = '0123456789';
            $identityFirst = $letters . $digits;
            $identityRest = $identityFirst . '._:-';
            $channelRest = $lower . $digits . '._-';
            $identities = [
                static fn (string $s) => new BasicNotification($s, 'type'),
                static fn (string $s) => new BasicNotification('id', $s),
                static fn (string $s) => new Recipient($s),
                static fn (string $s) => route($s, 'mail'),
            ];
            $channels = [
                static fn (string $s) => route('id', $s),
                static fn (string $s) => new Notifier(new CallbackRouteResolver(static fn () => new DeliveryPlan()), new SpyChannel($s, SubmissionResult::accepted())),
                static fn (string $s) => SubmissionResult::rejected($s),
                static fn (string $s) => SubmissionResult::unavailable($s),
                static fn (string $s) => SubmissionResult::unknown($s),
            ];
            for ($byte = 0; $byte <= 255; ++$byte) {
                $c = chr($byte);
                foreach ($identities as $construct) {
                    acceptsToken($construct, $c . 'a', str_contains($identityFirst, $c));
                    acceptsToken($construct, 'a' . $c, str_contains($identityRest, $c));
                }
                foreach ($channels as $construct) {
                    acceptsToken($construct, $c . 'a', str_contains($lower, $c));
                    acceptsToken($construct, 'a' . $c, str_contains($channelRest, $c));
                }
                acceptsToken(static fn (string $s) => new Recipient('id', $s), $c . 'a', str_contains($identityFirst, $c));
                acceptsToken(static fn (string $s) => new Recipient('id', $s), 'a' . $c . 'b', str_contains($identityFirst . '-', $c));
                acceptsToken(static fn (string $s) => new RouteResult(0, 'id', 'mail', $s, null), str_repeat('0', 63) . $c, str_contains('0123456789abcdef', $c));
            }
        },
        'every public identity owner enforces the specified byte lengths' => static function (): void {
            $recipient = new Recipient('recipient');
            $route = route('route', 'mail');
            $ids = [
                static fn (string $s) => new BasicNotification($s, 'type'),
                static fn (string $s) => new BasicNotification('id', $s),
                static fn (string $s) => new Recipient($s),
                static fn (string $s) => new Delivery($s, 'type', $recipient, $route),
                static fn (string $s) => new Delivery('id', $s, $recipient, $route),
                static fn (string $s) => new DeliveryReport($s, 'type', 'recipient'),
                static fn (string $s) => new DeliveryReport('id', $s, 'recipient'),
                static fn (string $s) => new DeliveryReport('id', 'type', $s),
                static fn (string $s) => new Route($s, $route->message),
                static fn (string $s) => new RouteResult(0, $s, 'mail', str_repeat('a', 64), null),
            ];
            foreach ([0, 1, 2, 127, 128, 129, 4096] as $length) {
                foreach ($ids as $construct) {
                    acceptsToken($construct, str_repeat('a', $length), $length >= 1 && $length <= 128);
                }
                acceptsToken(static fn (string $s) => new Recipient('id', $s), str_repeat('a', $length), $length >= 1 && $length <= 128);
            }
            foreach ([0, 1, 63, 64, 65, 4096] as $length) {
                $s = str_repeat('a', $length);
                foreach ([static fn (string $s) => route('id', $s), static fn (string $s) => SubmissionResult::unknown($s), static fn (string $s) => new RouteResult(0, 'id', $s, str_repeat('a', 64), null)] as $construct) {
                    acceptsToken($construct, $s, $length >= 1 && $length <= 64);
                }
                acceptsToken(static fn (string $s) => new RouteResult(0, 'id', 'mail', $s, null), $s, $length === 64);
            }
            foreach ([0, 1, 1023, 1024, 1025, 4096] as $length) {
                $reference = str_repeat("\x00", $length);
                foreach ([static fn (string $s) => SubmissionResult::accepted($s), static fn (string $s) => SubmissionResult::unknown('timeout', $s)] as $construct) {
                    if ($length >= 1 && $length <= 1024) {
                        same($reference, $construct($reference)->providerReference);
                    } else {
                        throws(InvalidArgumentException::class, static fn () => $construct($reference));
                    }
                }
            }
        },
        'custom notification identities are validated before routing or submission' => static function (): void {
            $mail = new SpyChannel('mail', SubmissionResult::accepted());
            $resolver = new CallbackRouteResolver(static fn () => throw new LogicException('Invalid identity reached routing.'));
            $n = new Notifier($resolver, $mail);
            foreach ([['', 'type'], ['id', ''], ['bad id', 'type'], ['id', "type\0"]] as [$id, $type]) {
                $notification = new class($id, $type) implements NotificationInterface {
                    public function __construct(public readonly string $id, public readonly string $type) {}
                };
                throws(InvalidArgumentException::class, static fn () => $n->send($notification, recipient()));
                throws(InvalidArgumentException::class, static fn () => $n->send($notification, recipient(), new DeliveryPlan(new DeliveryGroup(route('a', 'mail')))));
            }
            same([], $mail->sent);
        },
        'named variadic inputs produce ordered lists at each public route boundary' => static function (): void {
            $firstRoute = route('first', 'mail');
            $secondRoute = route('second', 'mail');
            $group = new DeliveryGroup($firstRoute, alternative: $secondRoute);
            same([$firstRoute, $secondRoute], $group->routes);

            $first = new RouteResult(0, 'first', 'mail', (new Delivery('id', 'type', new Recipient('recipient'), $firstRoute))->id, SubmissionResult::rejected('refused'));
            $second = new RouteResult(0, 'second', 'mail', (new Delivery('id', 'type', new Recipient('recipient'), $secondRoute))->id, SubmissionResult::accepted());
            $result = new DeliveryGroupResult($first, alternative: $second);
            same([$first, $second], $result->routes);

            $report = new DeliveryReport('id', 'type', 'recipient', primary: $first, fallback: $second);
            same([$first, $second], $report->routes);
            same([$first, $second], $report->groups[0]->routes);
        },
        'the global report limit applies even when every individual group is below the limit' => static function (): void {
            $results = [];
            $recipient = new Recipient('recipient');
            for ($i = 0; $i < 257; ++$i) {
                $delivery = new Delivery('id', 'type', $recipient, route('r' . $i, 'mail'));
                $results[] = new RouteResult($i < 128 ? 0 : 1, $delivery->route->id, 'mail', $delivery->id, SubmissionResult::rejected('refused'));
            }
            $report = new DeliveryReport('id', 'type', $recipient->id, ...array_slice($results, 0, 256));
            same(256, count($report->routes));
            same([128, 128], array_map(static fn (DeliveryGroupResult $group): int => count($group->routes), $report->groups));
            throws(InvalidArgumentException::class, static fn () => new DeliveryReport('id', 'type', $recipient->id, ...$results));
        },
        'concrete notification values retain their invariants across public writes and cloning' => static function (): void {
            $notification = notification();
            $recipient = recipient();
            $primary = route('primary', 'mail');
            $alternative = route('alternative', 'mail');
            $group = new DeliveryGroup($primary, $alternative);
            $plan = new DeliveryPlan($group);
            $mail = new SpyChannel('mail', SubmissionResult::accepted('receipt'));
            $n = notifier($plan, $mail);
            $report = $n->send($notification, $recipient);
            $delivery = $mail->sent[0];
            $result = $report->routes[0];
            $submission = $result->result ?? throw new LogicException('Expected an attempted route.');
            $groupResult = $report->groups[0];

            // Values of the correct PHP type, but changing them would invalidate
            // identities, ordering, the submission classification or the report.
            $writes = [
                [$notification, 'id', ''],
                [$notification, 'type', ''],
                [$recipient, 'id', ''],
                [$recipient, 'locale', 'bad locale'],
                [$primary, 'id', ''],
                [$primary, 'channel', 'sms'],
                [$primary, 'message', $alternative->message],
                [$group, 'routes', []],
                [$plan, 'groups', []],
                [$delivery, 'id', str_repeat('0', 64)],
                [$delivery, 'notificationId', 'different'],
                [$delivery, 'notificationType', 'different'],
                [$delivery, 'recipient', new Recipient('different')],
                [$delivery, 'route', $alternative],
                [$submission, 'status', SubmissionStatus::Rejected],
                [$submission, 'code', 'refused'],
                [$submission, 'providerReference', ''],
                [$result, 'groupIndex', 256],
                [$result, 'routeId', 'different'],
                [$result, 'channel', 'sms'],
                [$result, 'deliveryId', str_repeat('0', 64)],
                [$result, 'result', null],
                [$result, 'interrupted', true],
                [$groupResult, 'index', 1],
                [$groupResult, 'routes', []],
                [$groupResult, 'status', \Componenta\Notification\GroupStatus::Unknown],
                [$report, 'notificationId', 'different'],
                [$report, 'notificationType', 'different'],
                [$report, 'recipientId', 'different'],
                [$report, 'routes', []],
                [$report, 'groups', []],
                [$report, 'interruptedRouteId', 'primary'],
            ];
            $cloneWith = PHP_VERSION_ID >= 80500 ? require __DIR__ . '/fixtures/clone-with.php85' : null;
            foreach ($writes as [$object, $property, $replacement]) {
                $before = $object->{$property};
                throws(\Error::class, static function () use ($object, $property, $replacement): void {
                    $object->{$property} = $replacement;
                });
                same($before, $object->{$property});
                throws(\Error::class, static function () use ($object, $property): void {
                    unset($object->{$property});
                });
                same($before, $object->{$property});
                if ($cloneWith !== null) {
                    throws(\Error::class, static fn () => $cloneWith($object, $property, $replacement));
                    same($before, $object->{$property});
                }
            }
            throws(\Error::class, static function () use ($group, $primary): void { $group->routes[] = $primary; });
            throws(\Error::class, static function () use ($plan, $group): void { $plan->groups[] = $group; });
            throws(\Error::class, static function () use ($report, $result): void { $report->routes[1] = $result; });
            throws(\Error::class, static function () use ($report): void { $alias =& $report->groups; });

            // Ordinary clones preserve usable identities and the original graph.
            $copy = $n->send(clone $notification, clone $recipient, clone $plan);
            same([$primary, $alternative], $group->routes);
            same([$group], $plan->groups);
            same([$result, $report->routes[1]], $groupResult->routes);
            same([$result, $report->routes[1]], $report->routes);
            same($report->routes[0]->deliveryId, $copy->routes[0]->deliveryId);
            same($report->routes[1]->deliveryId, $copy->routes[1]->deliveryId);
            same(SubmissionStatus::Accepted, $copy->routes[0]->result?->status);
            same(null, $copy->routes[1]->result);
            same('receipt', $copy->routes[0]->result?->providerReference);
            same(2, count($mail->sent));
        },
        'computed property implementations substitute for stored notification and channel properties' => static function (): void {
            $notification = new class implements NotificationInterface {
                public string $id { get => 'order-42'; }
                public string $type { get => 'order.created'; }
            };
            $message = new class implements ChannelMessageInterface {
                public string $channel { get => 'mail'; }
            };
            $mail = new class implements ChannelInterface {
                public string $name { get => 'mail'; }
                /** @var list<Delivery> */
                public array $sent = [];
                public function supports(ChannelMessageInterface $message): bool { return $message->channel === 'mail'; }
                public function send(Delivery $delivery): SubmissionResult
                {
                    $this->sent[] = $delivery;
                    return SubmissionResult::accepted('receipt');
                }
            };
            $plan = new DeliveryPlan(new DeliveryGroup(new Route('primary', $message)));
            $notifier = new Notifier(new CallbackRouteResolver(static fn () => $plan), $mail);
            $report = $notifier->send($notification, recipient());
            same(1, count($mail->sent));
            same($message, $mail->sent[0]->route->message);
            same('1cdf5390e758c1d9523fab07b43efd9b2627540ab104720d1bd7d8d523770c02', $report->routes[0]->deliveryId);
            same(SubmissionStatus::Accepted, $report->routes[0]->result?->status);
            same('receipt', $report->routes[0]->result?->providerReference);
        },
    ];
}
