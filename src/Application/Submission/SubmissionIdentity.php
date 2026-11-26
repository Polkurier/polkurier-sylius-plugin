<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * The `external_application_id` / `external_order_id` pair sent with one `create_order` attempt (R6).
 *
 * Polkurier offers no idempotency key, so the plugin marks every attempt with a fresh UUID (the order
 * id) next to the installation's constant application id and stores both before the request is sent.
 * The same pair is the only way to find the order with `get_orders` when the answer was lost
 * (docs/api-contracts.md §7). The service does not check either value, so the 50-character limit and
 * the shape are enforced here.
 *
 * @internal
 */
final class SubmissionIdentity
{
    public const MAX_LENGTH = 50;

    /** Shape accepted for the configured application id: letters, digits and dashes. */
    public const APPLICATION_ID_PATTERN = '/^[A-Za-z0-9-]{1,50}\z/';

    /** Shape of an order id generated here: a lowercase UUID version 4. */
    public const ORDER_ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    /**
     * @throws \InvalidArgumentException when either value breaks the shapes above
     */
    public function __construct(
        public readonly string $applicationId,
        public readonly string $orderId,
    ) {
        if (1 !== preg_match(self::APPLICATION_ID_PATTERN, $applicationId)) {
            throw new \InvalidArgumentException('The external application id must be 1-50 letters, digits or dashes.');
        }
        if (1 !== preg_match(self::ORDER_ID_PATTERN, $orderId)) {
            throw new \InvalidArgumentException('The external order id must be a lowercase UUID version 4.');
        }
    }

    /**
     * Starts a new attempt: the installation's application id with a fresh random order id.
     *
     * @param string $applicationId the configured `polkurier_sylius.order_submission.application_id`
     *
     * @throws \InvalidArgumentException when the application id has the wrong shape
     */
    public static function generate(string $applicationId): self
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return new self($applicationId, sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        ));
    }
}
