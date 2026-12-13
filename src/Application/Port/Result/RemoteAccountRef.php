<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;

/**
 * One entry of the Polkurier account book (`get_bank_accounts`) that matches a local payout account (ADR-0021 W3).
 *
 * `save_bank_account` with `id` must carry the number and name unchanged, so they are kept exactly as the API
 * returned them. The number is masked in dumps and the object is not serialized.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class RemoteAccountRef
{
    /**
     * @param string $id     account id in Polkurier (e.g. "BA1")
     * @param string $number number exactly as returned by the API
     * @param string $name   name exactly as returned by the API
     */
    public function __construct(
        public readonly string $id,
        #[\SensitiveParameter]
        public readonly string $number,
        public readonly string $name,
    ) {
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'number' => BankAccountMask::mask($this->number), 'name' => $this->name];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('A bank account must not be serialized.');
    }
}
