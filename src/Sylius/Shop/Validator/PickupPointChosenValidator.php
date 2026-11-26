<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Validator;

use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PickupPointRequirement;
use Sylius\Bundle\ApiBundle\Command\Checkout\CompleteOrder;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * Turns the violations of PickupPointRequirement into validation errors, one per failing shipment.
 *
 * On an order the error points at `shipments[<key>].method`: the shipping step form shows it next to the
 * method of that shipment, the summary form (which has no such field) shows it among its own errors.
 * On the API `CompleteOrder` command the order is loaded by its token, as the Sylius API validators do,
 * and the errors stay on the command. Reads the database only, never the Polkurier API.
 *
 * @internal
 */
final class PickupPointChosenValidator extends ConstraintValidator
{
    /**
     * @param OrderRepositoryInterface<OrderInterface> $orders
     */
    public function __construct(
        private readonly PickupPointRequirement $requirement,
        private readonly OrderRepositoryInterface $orders,
    ) {
    }

    /**
     * @param OrderInterface|CompleteOrder $value order of the checkout, or the API command completing it
     *
     * @throws UnexpectedTypeException  for another constraint
     * @throws UnexpectedValueException for a value that is neither an order nor the command
     */
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof PickupPointChosen) {
            throw new UnexpectedTypeException($constraint, PickupPointChosen::class);
        }

        if ($value instanceof CompleteOrder) {
            // A missing order is reported by the Sylius API constraints of the command.
            $order = $this->orders->findOneBy(['tokenValue' => $value->orderTokenValue]);
            $onShipments = false;
        } elseif ($value instanceof OrderInterface) {
            $order = $value;
            $onShipments = true;
        } else {
            throw new UnexpectedValueException($value, OrderInterface::class);
        }
        if (!$order instanceof OrderInterface) {
            return;
        }

        foreach ($this->requirement->violations($order) as $violation) {
            $builder = $this->context
                ->buildViolation($constraint->messagePrefix . $violation->reason->value)
                ->setParameter('%method%', (string) $violation->shipment->getMethod()?->getName())
                ->setCause($violation->reason);

            $key = $onShipments ? $order->getShipments()->indexOf($violation->shipment) : false;
            if (false !== $key) {
                $builder->atPath(sprintf('shipments[%s].method', $key));
            }

            $builder->addViolation();
        }
    }
}
