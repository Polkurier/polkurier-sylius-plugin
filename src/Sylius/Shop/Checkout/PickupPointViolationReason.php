<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Checkout;

/**
 * Why a shipment's pickup point does not satisfy its point method (ADR-0009, decision 10). The value is
 * the suffix of the translation key of the message shown to the customer.
 *
 * @internal
 */
enum PickupPointViolationReason: string
{
    /** No point chosen, or the stored row is unreadable. */
    case Missing = 'missing';

    /** The point belongs to another network than the method's service. */
    case ProviderMismatch = 'provider_mismatch';

    /** The point lies in another country than the shipping address (or there is no address yet). */
    case CountryMismatch = 'country_mismatch';

    /** The point was confirmed by the account of the other API environment. */
    case EnvironmentMismatch = 'environment_mismatch';

    /** A simulated point of the `mock` transport while the installation runs the `http` transport. */
    case SimulatedPoint = 'simulated_point';

    /** The method is mapped to a service whose map provider this installation does not know. */
    case UnsupportedService = 'unsupported_service';

    /** The channel has no usable Polkurier configuration, so no point can be valid. */
    case NotConfigured = 'not_configured';
}
