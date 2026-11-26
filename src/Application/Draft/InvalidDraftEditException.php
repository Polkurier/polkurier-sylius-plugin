<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * A draft edit refers to something the order may not use, e.g. a sender of another channel
 * (ADR-0011, decision 6). Nothing was saved. `$field` names the form field; the message holds no data.
 *
 * @internal
 */
final class InvalidDraftEditException extends \RuntimeException
{
    public function __construct(public readonly string $field)
    {
        parent::__construct(sprintf('The draft edit of "%s" was rejected.', $field));
    }
}
