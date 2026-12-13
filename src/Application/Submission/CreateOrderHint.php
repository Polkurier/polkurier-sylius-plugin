<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;

/**
 * A short, specific hint for a create_order failure whose cause the API names precisely enough to say what to change.
 *
 * Shared by CreateShipmentPresenter (single flow) and BulkResultsMemory / BulkCreatePresenter (bulk rows, which keep
 * only the hint code, never the field paths). Classification uses the sanitized `error_code` and field paths only,
 * never the API text. Shape confirmed by the API owner from the API code (2026-12-13, production 1.18.0 and 1.19.0):
 * a missing or invalid Raben goods-security type is VALIDATION_ERROR (26) with the bare key
 * `external_transport_security`. The weekend delivery refusal (23) is not a hint: it carries its own RefusalReason.
 *
 * @internal
 */
enum CreateOrderHint: string
{
    /** Field of the Raben carriers that the API reports with this bare key (the plugin sends it in additional_fields). */
    public const TRANSPORT_SECURITY_FIELD = 'external_transport_security';

    /** Raben refused the goods-security type, almost always because the plugin's option list is out of date. */
    case ExternalTransportSecurity = 'external_transport_security';

    /**
     * The hint for a failed create_order attempt, or null when the failure has none.
     *
     * The Raben hint needs a validation failure that names the field itself; any other validation error gets no hint.
     *
     * @param AttemptFailure|null $failure stored failure of the attempt; null when there is none
     *
     * @return self|null the hint to show, if any
     */
    public static function ofFailure(?AttemptFailure $failure): ?self
    {
        if (null === $failure) {
            return null;
        }
        if (ApiErrorCategory::Validation === $failure->category) {
            foreach ($failure->fieldPaths as $path) {
                if (self::TRANSPORT_SECURITY_FIELD === $path || 'additional_fields.' . self::TRANSPORT_SECURITY_FIELD === $path) {
                    return self::ExternalTransportSecurity;
                }
            }
        }

        return null;
    }

    /** Translation key (domain "flashes"); the key predates this enum and stays, because shops may override it. */
    public function translationKey(): string
    {
        return 'polkurier_sylius.shipment_create.hint.' . match ($this) {
            self::ExternalTransportSecurity => 'code_26',
        };
    }
}
