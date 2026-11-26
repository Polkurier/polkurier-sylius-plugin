<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

/**
 * Raises the PHP execution time limit for admin actions that wait for the Polkurier API.
 *
 * The SDK executor may take up to 55 s per call; a request killed by a short web limit would
 * leave a shipment in an intermediate state. The limit is only ever raised: an unlimited
 * process (CLI, workers, the Behat kernel that serves many requests in one process) stays
 * unlimited, and a limit already above the requested value is kept.
 *
 * @internal
 */
final class ExecutionTimeLimit
{
    /**
     * Makes sure the current process may run for at least the given number of seconds.
     *
     * @param positive-int $seconds minimum limit the action needs
     */
    public static function ensureAtLeast(int $seconds): void
    {
        $current = (int) \ini_get('max_execution_time');
        if (0 === $current || $current >= $seconds || !\function_exists('set_time_limit')) {
            return;
        }

        @set_time_limit($seconds);
    }
}
