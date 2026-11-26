<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor;

/**
 * Outcome of one configuration check of polkurier:diagnose (R9 S6, ADR-0018 D7).
 *
 * Ordered by severity through severity(): `unknown` means the check could not tell and sits between ok and warning,
 * so it never hides a real problem but also never fails the run by itself.
 *
 * @internal
 */
enum CheckStatus: string
{
    case Ok = 'ok';
    case Unknown = 'unknown';
    case Warning = 'warning';
    case Error = 'error';

    /** Position in the severity order, 0 (ok) to 3 (error), for picking the worst status of a list. */
    public function severity(): int
    {
        return match ($this) {
            self::Ok => 0,
            self::Unknown => 1,
            self::Warning => 2,
            self::Error => 3,
        };
    }
}
