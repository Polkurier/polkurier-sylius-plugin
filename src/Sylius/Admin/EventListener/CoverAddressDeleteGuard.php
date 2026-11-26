<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\EventListener;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelShippingDefaultsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CoverAddressInterface;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * Refuses to delete a label address template that its channel uses as the default (P11a).
 *
 * A template orders a paid service on every shipment of the channel, so silently dropping it (the foreign
 * key would only null the column) would change what the channel's shipments cost. Sits on the
 * "polkurier_sylius.cover_address.pre_delete" event of the Sylius resource controller, stops it with an
 * error flash and lets the controller redirect to the list. A template only chosen in drafts may be
 * deleted: those drafts lose the choice and report a blocking error until the admin picks another address.
 *
 * @internal
 */
final class CoverAddressDeleteGuard
{
    /**
     * @param RepositoryInterface<ChannelShippingDefaultsInterface> $shippingDefaultsRepository
     */
    public function __construct(private readonly RepositoryInterface $shippingDefaultsRepository)
    {
    }

    /**
     * Stops the deletion with the "in use" flash when the channel shipping defaults point at the template.
     */
    public function onPreDelete(ResourceControllerEvent $event): void
    {
        $subject = $event->getSubject();
        if (!$subject instanceof CoverAddressInterface) {
            return;
        }
        if (null === $this->shippingDefaultsRepository->findOneBy(['coverAddress' => $subject])) {
            return;
        }

        $event->stop('polkurier_sylius.cover_address.delete_refused_channel_default', ResourceControllerEvent::TYPE_ERROR);
    }
}
