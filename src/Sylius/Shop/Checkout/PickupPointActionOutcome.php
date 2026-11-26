<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Checkout;

/**
 * How a checkout pickup point action ended. The value is the suffix of the translation key of the
 * message shown in the point block; none of them carries API details.
 *
 * @internal
 */
enum PickupPointActionOutcome: string
{
    /** The point was confirmed and stored for the shipment. */
    case Selected = 'selected';

    /** The map token is ready for the browser. */
    case MapReady = 'map_ready';

    /** The method sent with the action needs no pickup point in the cart's channel. */
    case NotPointMethod = 'not_point_method';

    /** No cart in checkout, the shipment is not part of it, or the order left the cart state. */
    case NotChangeable = 'not_changeable';

    /** The directory does not know the point. */
    case NotFound = 'not_found';

    /** The point id or the directory's answer failed the checks. */
    case Rejected = 'rejected';

    /** The point lies in another country than the shipping address; nothing was stored. */
    case CountryMismatch = 'country_mismatch';

    /** The cart used up its attempts for now. */
    case TooManyAttempts = 'too_many_attempts';

    /** Polkurier cannot be asked right now (configuration, budget, pause or API failure). */
    case Unavailable = 'unavailable';
}
