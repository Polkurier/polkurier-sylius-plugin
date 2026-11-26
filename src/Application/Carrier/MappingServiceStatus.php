<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

/**
 * Status of the service of one shipping method mapping (ADR-0008, decisions 4 and 9): the map widget
 * provider derived from PointServiceRegistry and the availability on each account of the channel.
 *
 * @internal
 */
final class MappingServiceStatus
{
    /**
     * @param string|null                $provider map widget provider; null when the registry no longer knows the service,
     *                                             which blocks checkout of the method (decision 12)
     * @param list<AccountServiceStatus> $accounts      one entry per environment, sandbox first
     * @param bool                       $requiresPoint whether the mapping is a pickup point mapping (false: courier, ADR-0011 P8)
     */
    public function __construct(
        public readonly ?string $provider,
        public readonly array $accounts,
        public readonly bool $requiresPoint = true,
    ) {
    }

    /** Whether at least one account of the channel can ship the service. */
    public function isAvailableAnywhere(): bool
    {
        foreach ($this->accounts as $account) {
            if (ServiceAvailability::Ok === $account->availability) {
                return true;
            }
        }

        return false;
    }
}
