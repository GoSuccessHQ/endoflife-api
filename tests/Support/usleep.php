<?php

declare(strict_types=1);

namespace GoSuccess\EndOfLife\Internal;

use GoSuccess\EndOfLife\Tests\Support\SleepLog;

/**
 * Stands in for usleep() inside the namespace, in a test that runs in its own
 * process: records the wait instead of waiting.
 */
function usleep(int $microseconds): void
{
    SleepLog::$microseconds[] = $microseconds;
}
