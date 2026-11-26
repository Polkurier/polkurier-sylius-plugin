<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

/**
 * Translated outcome of an admin action on a saved profile, shown either as a flash message (POST
 * fallback) or inline in the live card (ADR-0010, decision 4). Holds no credentials or personal data.
 *
 * @internal
 */
final class ActionResult
{
    /**
     * @param 'success'|'info'|'warning'|'error' $type flash type of the Sylius admin
     */
    public function __construct(
        public readonly string $type,
        public readonly string $message,
    ) {
    }

    /** Bootstrap alert modifier of the inline message ("error" is "danger" there). */
    public function alertClass(): string
    {
        return 'error' === $this->type ? 'danger' : $this->type;
    }
}
