<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Every shipment of an order with a point method must carry a valid pickup point (ADR-0009, decisions 9
 * and 10). The validation layers of the checkout share this one constraint:
 *
 * - shipping step: on the order, in the group the plugin adds to the shop shipping form, so the message
 *   lands next to the method of the failing shipment;
 * - shop completion: on the order, in the `sylius_checkout_complete` group of the summary form;
 * - API completion: on the `CompleteOrder` command, in the same group, answered with 422.
 *
 * The messages are translation keys `<messagePrefix><reason>` of the `validators` domain, with the
 * shipping method name as `%method%`.
 *
 * @internal
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class PickupPointChosen extends Constraint
{
    /** Group the plugin adds to the validation groups of the checkout shipping step form. */
    public const SHIPPING_STEP_GROUP = 'polkurier_sylius_checkout_select_shipping';

    public string $messagePrefix = 'polkurier_sylius.pickup_point.';

    public function validatedBy(): string
    {
        return PickupPointChosenValidator::class;
    }

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
