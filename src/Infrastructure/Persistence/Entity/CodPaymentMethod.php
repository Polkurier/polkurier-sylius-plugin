<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Resource\Model\TimestampableTrait;

/**
 * Persistent mark "this payment method is cash on delivery in this channel" (table
 * polkurier_cod_payment_method, ADR-0011 D6).
 *
 * Both associations are foreign keys with ON DELETE CASCADE, so the mark disappears with the channel
 * or the payment method; once saved neither of them changes. Written by the admin panel, read by the
 * shipment draft through the repository.
 *
 * @internal
 */
class CodPaymentMethod implements CodPaymentMethodInterface
{
    use TimestampableTrait;

    private ?int $id = null;

    private ?ChannelInterface $channel = null;

    private ?PaymentMethodInterface $paymentMethod = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getChannel(): ?ChannelInterface
    {
        return $this->channel;
    }

    public function setChannel(ChannelInterface $channel): void
    {
        // Only a saved mapping is fixed; an unsaved one is a draft the admin form may re-target.
        if (null !== $this->id && null !== $this->channel && $this->channel !== $channel) {
            throw new \LogicException('A cash on delivery payment method cannot be moved to another channel.');
        }

        $this->channel = $channel;
    }

    public function getPaymentMethod(): ?PaymentMethodInterface
    {
        return $this->paymentMethod;
    }

    public function setPaymentMethod(PaymentMethodInterface $paymentMethod): void
    {
        if (null !== $this->id && null !== $this->paymentMethod && $this->paymentMethod !== $paymentMethod) {
            throw new \LogicException('A cash on delivery payment method cannot be changed to another payment method.');
        }

        $this->paymentMethod = $paymentMethod;
    }
}
