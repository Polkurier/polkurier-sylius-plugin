<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * The account holder statement the admin accepts before a payout account is verified (`get_system_info`, API 1.18.0).
 *
 * The text is shown verbatim, never translated or rewritten (contract 1.18.0). `supported` is false on a server
 * before 1.18.0 or with the verification switched off (`features.bank_account_verification`); text and version are
 * then null. The version is logged with the accepted statement for information only (owner decision, ADR-0021).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class OwnershipStatement
{
    /**
     * @param bool        $supported whether the server reports the bank account verification feature
     * @param string|null $text      sanitized statement text; null when unsupported
     * @param int|null    $version   statement version; null when unsupported
     */
    public function __construct(
        public readonly bool $supported,
        public readonly ?string $text = null,
        public readonly ?int $version = null,
    ) {
        if ($supported !== (null !== $text && null !== $version)) {
            throw new \InvalidArgumentException('A supported statement has a text and a version, an unsupported one has neither.');
        }
    }
}
