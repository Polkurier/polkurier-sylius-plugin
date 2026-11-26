<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * The stored draft changed since the admin loaded it (version mismatch), or another request created
 * the draft of the same shipment at the same time (unique index). Nothing was saved; the admin
 * reloads and edits again. The message holds no draft data.
 *
 * @internal
 */
final class DraftConflictException extends \RuntimeException
{
}
