# Componenta Notification

Framework-independent synchronous notification routing for PHP 8.4+. The core submits typed messages to replaceable channels, reports individual outcomes and never automatically falls back after uncertain provider acceptance. No runtime Composer dependencies.

**Development preview:** no production transport, persistent delivery tracking or durable duplicate suppression is included. See the [observable contract](docs/contract.md) before implementing a channel. [Русская версия](README.ru.md).

## Installation

```sh
composer require componenta/notification
```

Until a stable tag is published, use an explicit development checkout or an approved VCS dependency rather than assuming a registry release exists.

## Usage

```php
use Componenta\Notification\{BasicNotification, CallbackRouteResolver, DeliveryGroup, DeliveryPlan, NotificationInterface, Notifier, Recipient, Route};

// $mailChannel and $pushChannel implement ChannelInterface.
// MailMessage and PushMessage are immutable message types from the adapters.
// These factories are application code that resolves authorized destinations.
$resolver = new CallbackRouteResolver(
    static fn (NotificationInterface $n, Recipient $r): DeliveryPlan => new DeliveryPlan(
        new DeliveryGroup(new Route('email', $makeMail($n, $r))),
        new DeliveryGroup(new Route('push', $makePush($n, $r))),
    ),
);
$notifier = new Notifier($resolver, $mailChannel, $pushChannel);
$report = $notifier->send(new BasicNotification('order-42', 'order.created'), new Recipient('tenant:1:user:7', 'en'));
```

Separate groups are independent submissions. Put alternative routes in the same group for ordered fallback. An empty plan means nothing was selected, not that a message was accepted. An explicit third argument to `send()` overrides routing; authorize it in the application.

## Public API

- `NotificationInterface` and `BasicNotification`: stable notification id/type.
- `Recipient`: stable recipient id and optional locale.
- `RouteResolverInterface` / `CallbackRouteResolver`: choose a personalized plan.
- `ChannelMessageInterface`, `Route`, `DeliveryGroup`, `DeliveryPlan`: typed messages and immutable routing structure.
- `ChannelInterface`: local compatibility check and one submission; `Delivery` carries correlation identity and route.
- `SubmissionResult`, `SubmissionStatus`, `RouteResult`: acceptance, definitive rejection, definitive unavailability, unknown acceptance and unattempted routes.
- `DeliveryReport`, `DeliveryGroupResult`, `GroupStatus`: validated route and group outcomes; inspect `$report->groups` to distinguish accepted, unknown, exhausted and unattempted groups. `DeliveryReport::$interruptedRouteId` explicitly identifies unexpected dispatch interruption, or is null for normal completion.
- `NotifierInterface`, `Notifier`: synchronous orchestration. `DispatchException` exposes a partial report on unexpected channel failure.

See [contract](docs/contract.md) for precise guarantees, limits and failure handling. Implement mail, queue, database and push adapters in their own packages. An accepted submission is not proof of actual delivery or reading. No automatic retries or exactly-once guarantee.

## Development

```sh
php tests/run.php
composer install
composer check
composer coverage
composer mutate
php benchmarks/run.php 256 accepted
```

The standalone runner and PHPUnit exercise the same contract cases. PHPStan checks production code at maximum level; mutation command targets 90% MSI and 90% covered MSI. These are quality gates, not measured scores. See [verification](docs/verification.md) for actual local evidence and source references.
