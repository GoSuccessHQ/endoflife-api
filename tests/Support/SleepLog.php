<?php

declare(strict_types=1);

namespace GoSuccess\EndOfLife\Tests\Support;

/**
 * The waits recorded by tests/Support/usleep.php.
 */
final class SleepLog
{
    /** @var list<int> */
    public static array $microseconds = [];
}
