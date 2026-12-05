<?php
declare(strict_types=1);

namespace Componenta\Notification;

final readonly class Recipient
{
    public function __construct(public string $id, public ?string $locale = null)
    {
        Identifier::validate($id);
        if ($locale !== null && (strlen($locale) > 128 || preg_match('/\A[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*\z/D', $locale) !== 1)) {
            throw new \InvalidArgumentException('Invalid locale token.');
        }
    }
}
