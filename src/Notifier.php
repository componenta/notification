<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class Notifier implements NotifierInterface
{
    /** @var array<string, ChannelInterface> */
    private array $channels;

    public function __construct(private RouteResolverInterface $resolver, ChannelInterface ...$channels)
    {
        $registry = [];
        foreach ($channels as $channel) {
            $name = $channel->name;
            Identifier::channel($name);
            if (isset($registry[$name])) {
                throw new \InvalidArgumentException('Duplicate channel registration.');
            }
            $registry[$name] = $channel;
        }
        $this->channels = $registry;
    }

    public function send(NotificationInterface $notification, Recipient $recipient, ?DeliveryPlan $plan = null): DeliveryReport
    {
        $id = $notification->id;
        $type = $notification->type;
        Identifier::validate($id);
        Identifier::validate($type);
        $plan ??= $this->resolver->resolve($notification, $recipient);
        $prepared = [];
        $results = [];
        foreach ($plan->groups as $groupIndex => $group) {
            $deliveries = [];
            foreach ($group->routes as $route) {
                $channel = $this->channels[$route->channel] ?? throw new \InvalidArgumentException('Channel is not registered.');
                if ($channel->name !== $route->channel || $route->message->channel !== $route->channel || !$channel->supports($route->message)) {
                    throw new \InvalidArgumentException('Channel does not support the planned message.');
                }
                $delivery = new Delivery($id, $type, $recipient, $route);
                $index = count($results);
                $results[] = new RouteResult($groupIndex, $route->id, $route->channel, $delivery->id, null);
                $deliveries[] = [$channel, $delivery, $index];
            }
            $prepared[] = $deliveries;
        }
        foreach ($prepared as $groupIndex => $group) {
            foreach ($group as [$channel, $delivery, $index]) {
                try {
                    $submission = $channel->send($delivery);
                } catch (\Throwable $failure) {
                    $results[$index] = new RouteResult($groupIndex, $delivery->route->id, $delivery->route->channel, $delivery->id, SubmissionResult::unknown('channel_exception'), interrupted: true);
                    throw new DispatchException($delivery->route->id, new DeliveryReport($id, $type, $recipient->id, ...$results), $failure);
                }
                $results[$index] = new RouteResult($groupIndex, $delivery->route->id, $delivery->route->channel, $delivery->id, $submission);
                if ($submission->status === SubmissionStatus::Accepted || $submission->status === SubmissionStatus::Unknown) {
                    break;
                }
            }
        }
        return new DeliveryReport($id, $type, $recipient->id, ...$results);
    }
}
