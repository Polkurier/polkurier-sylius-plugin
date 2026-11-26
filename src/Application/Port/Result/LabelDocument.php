<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * Label of one Polkurier order as returned by LabelProvider (R7, ADR-0015): the PDF bytes, held in memory only.
 *
 * The bytes carry the recipient's personal data, so the object refuses serialization (no session, cache or message
 * queue can keep it by accident) and dumps show only the size. Built only by a LabelProvider after it checked the PDF
 * signature and the size limit; the admin action streams content() to the administrator and drops the object.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class LabelDocument
{
    /** Upper bound for the decoded file (ADR-0015 Q8): 16 MiB of base64 decode to about 12 MiB. */
    public const MAX_BYTES = 12 * 1024 * 1024;

    /** Signature every accepted label starts with, at offset 0. */
    public const PDF_SIGNATURE = '%PDF-';

    /**
     * @param string $content   the PDF bytes; non-empty, starting with PDF_SIGNATURE, at most MAX_BYTES
     * @param bool   $simulated whether the label comes from the mock transport (a synthetic file, no real shipment)
     *
     * @throws \InvalidArgumentException when the bytes are empty, too large or not a PDF
     */
    public function __construct(
        private readonly string $content,
        public readonly bool $simulated = false,
    ) {
        if ('' === $content || \strlen($content) > self::MAX_BYTES || !str_starts_with($content, self::PDF_SIGNATURE)) {
            throw new \InvalidArgumentException('A label document must be a non-empty PDF within the size limit.');
        }
    }

    /** The PDF bytes, to be sent to the administrator as they are. */
    public function content(): string
    {
        return $this->content;
    }

    /** Size of the file in bytes, for the Content-Length header and the logs. */
    public function size(): int
    {
        return \strlen($this->content);
    }

    /**
     * @return array{size: int, simulated: bool}
     */
    public function __debugInfo(): array
    {
        return ['size' => $this->size(), 'simulated' => $this->simulated];
    }

    /**
     * @return array<never>
     *
     * @throws \LogicException always: a label must not be stored anywhere
     */
    public function __serialize(): array
    {
        throw new \LogicException('A label document cannot be serialized.');
    }

    /**
     * @param array<mixed> $data
     *
     * @throws \LogicException always: a label must not be stored anywhere
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('A label document cannot be unserialized.');
    }
}
