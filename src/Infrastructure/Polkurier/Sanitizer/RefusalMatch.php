<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sanitizer;

use Polkurier\SyliusPlugin\Application\Api\RefusalReason;

/**
 * Result of RefusalTextClassifier: which allow-listed refusal a text is, whether the API raises it before storing
 * anything, and the values the template named.
 *
 * @internal
 */
final readonly class RefusalMatch
{
    /**
     * @param RefusalReason         $reason          the recognised reason
     * @param bool                  $provenNotStored whether the API raises this refusal before it saves the order
     * @param array<string, string> $parameters      values captured from the text (`postcode`, `city`)
     */
    public function __construct(
        public RefusalReason $reason,
        public bool $provenNotStored,
        #[\SensitiveParameter]
        public array $parameters = [],
    ) {
    }
}
