<?php
declare(strict_types=1);

namespace Componenta\Notification\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContractTest extends TestCase
{
    /** @return iterable<string, array{Closure(): void}> */
    public static function cases(): iterable
    {
        require_once __DIR__ . '/cases.php';
        foreach (contractCases() as $name => $case) {
            yield $name => [$case];
        }
    }

    #[DataProvider('cases')]
    public function testContract(Closure $case): void
    {
        $case();
    }
}
