<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class Notifier implements NotifierInterface
{
    /** @var array<string, ChannelInterface> */
    private array $channels;

    public function __construct(
        #[\SensitiveParameter] private RouteResolverInterface $resolver,
        #[\SensitiveParameter] ChannelInterface ...$channels,
    )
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

    public function send(
        #[\SensitiveParameter] NotificationInterface $notification,
        #[\SensitiveParameter] Recipient $recipient,
        #[\SensitiveParameter] ?DeliveryPlan $plan = null,
    ): DeliveryReport
    {
        $id = $notification->id;
        $type = $notification->type;
        Identifier::validate($id);
        Identifier::validate($type);
        $plan ??= $this->resolver->resolve($notification, $recipient);
        $prepared = [];
        foreach ($plan->groups as $groupIndex => $group) {
            foreach ($group->routes as $route) {
                $channel = $this->channels[$route->channel] ?? throw new \InvalidArgumentException('Channel is not registered.');
                if ($channel->name !== $route->channel || $route->message->channel !== $route->channel || !$channel->supports($route->message)) {
                    throw new \InvalidArgumentException('Channel does not support the planned message.');
                }
                $prepared[] = [$groupIndex, $channel, new Delivery($id, $type, $recipient, $route)];
            }
        }

        $results = [];
        $terminalGroup = null;
        $failure = null;
        foreach ($prepared as [$groupIndex, $channel, $delivery]) {
            $submission = null;
            $interrupted = false;
            if ($failure === null && $terminalGroup !== $groupIndex) {
                try {
                    $submission = $channel->send($delivery);
                } catch (\Throwable $cause) {
                    $failure = [$delivery->route->id, $cause];
                    $submission = SubmissionResult::unknown('channel_exception');
                    $interrupted = true;
                }
                if ($submission->status === SubmissionStatus::Accepted || $submission->status === SubmissionStatus::Unknown) {
                    $terminalGroup = $groupIndex;
                }
            }
            $results[] = new RouteResult($groupIndex, $delivery->route->id, $delivery->route->channel, $delivery->id, $submission, $interrupted);
        }

        $report = new DeliveryReport($id, $type, $recipient->id, ...$results);
        if ($failure !== null) {
            throw new DispatchException($failure[0], $report, $failure[1]);
        }
        return $report;
    }
}
