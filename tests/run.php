<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/cases.php';
$cases = \Componenta\Notification\Tests\contractCases();
$failures = 0;
foreach ($cases as $name => $case) {
    try {
        $case();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        ++$failures;
        fwrite(STDERR, "FAIL $name: {$e->getMessage()}\n");
    }
}
printf("%d cases, %d failures\n", count($cases), $failures);
exit($failures === 0 ? 0 : 1);
