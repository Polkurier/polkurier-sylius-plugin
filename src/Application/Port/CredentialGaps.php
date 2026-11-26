<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\CredentialGap;

/**
 * Shipping method mappings whose channel has no complete API profile for its active environment.
 *
 * Read model behind the admin credentials warning (ADR-0008, change before R6): a mapped shipping method
 * cannot quote, offer pickup points or create Zlecenia in such a channel. Presence is judged from the stored
 * columns only (API URL, login, token ciphertext), the same rule as StoredApiProfile::isComplete(); the token
 * is never decrypted, so an unreadable token or a rejected login is not detected here.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface CredentialGaps
{
    /**
     * @param bool $usableOnly true limits the result to mappings a customer can reach: the shipping method is
     *                         enabled, not archived and assigned to the mapping's enabled channel
     *
     * @return list<CredentialGap> one entry per affected mapping, ordered by channel name
     */
    public function find(bool $usableOnly): array;
}
