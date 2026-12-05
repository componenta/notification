<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class SubmissionResult
{
    private function __construct(
        public SubmissionStatus $status,
        public ?string $code,
        #[\SensitiveParameter] public ?string $providerReference,
    ) {
        if ($code !== null) {
            Identifier::channel($code);
        }
        if ($providerReference !== null && ($providerReference === '' || strlen($providerReference) > 1024)) {
            throw new \InvalidArgumentException('Invalid provider reference.');
        }
    }

    public static function accepted(#[\SensitiveParameter] ?string $reference = null): self
    {
        return new self(SubmissionStatus::Accepted, null, $reference);
    }

    public static function rejected(string $code): self
    {
        return new self(SubmissionStatus::Rejected, $code, null);
    }

    public static function unavailable(string $code): self
    {
        return new self(SubmissionStatus::Unavailable, $code, null);
    }

    public static function unknown(string $code, #[\SensitiveParameter] ?string $reference = null): self
    {
        return new self(SubmissionStatus::Unknown, $code, $reference);
    }
}
