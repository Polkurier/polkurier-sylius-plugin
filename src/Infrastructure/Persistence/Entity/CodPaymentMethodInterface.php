<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Resource\Model\ResourceInterface;
use Sylius\Resource\Model\TimestampableInterface;

/**
 * Marks a Sylius payment method as cash on delivery in one channel (ADR-0011 D6; slice P7). Sylius
 * has no COD flag (cash and bank transfer share the `offline` gateway), so the shipment draft takes
 * cash on delivery only from this mapping. Registered as the Sylius resource
 * "polkurier_sylius.cod_payment_method"; one row per (channel, payment method).
 *
 * @internal
 */
interface CodPaymentMethodInterface extends ResourceInterface, TimestampableInterface
{
    public function getChannel(): ?ChannelInterface;

    /**
     * @throws \LogicException when a saved mapping would move to another channel
     */
    public function setChannel(ChannelInterface $channel): void;

    public function getPaymentMethod(): ?PaymentMethodInterface;

    /**
     * @throws \LogicException when a saved mapping would change its payment method
     */
    public function setPaymentMethod(PaymentMethodInterface $paymentMethod): void;
}
