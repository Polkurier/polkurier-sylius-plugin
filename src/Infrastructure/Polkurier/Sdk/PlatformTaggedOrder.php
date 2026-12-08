<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\Webservice\Entity\Order;
use Symfony\Component\Serializer\Attribute\SerializedName;

/**
 * SDK order sent by `create_order`, tagged with the platform that placed it (ADR-0013, change 2026-11-27).
 *
 * The service records the source of an order from the top-level `platform` field of `create_order` and maps
 * `pl.polkurier.sylius` to its "Sylius Plugin" source (docs/api-contracts.md §6.5). The SDK order has no such field, but
 * it is meant to be subclassed: the SDK serializer sends its own fields plus any field a subclass names with
 * SerializedName, at the root of `data`, and its validation and request quirks (the `cover_address` trimming) apply to
 * the subclass unchanged. SdkShipmentMessageFactory::createForSubmission() builds it; valuation keeps the plain SDK order.
 *
 * The value names the software, not the installation, so it is a constant (unlike `external_application_id`). It is
 * not the User-Agent token SdkWebserviceFactory::PLATFORM. Not part of the request fingerprint: it never changes.
 *
 * @internal
 */
final class PlatformTaggedOrder extends Order
{
    public const FIELD_PLATFORM = 'platform';

    /** Platform id of this plugin on the Polkurier service. */
    public const PLATFORM_ID = 'pl.polkurier.sylius';

    /** The `platform` value sent with the order. */
    #[SerializedName(self::FIELD_PLATFORM)]
    public function getPlatform(): string
    {
        return self::PLATFORM_ID;
    }
}
