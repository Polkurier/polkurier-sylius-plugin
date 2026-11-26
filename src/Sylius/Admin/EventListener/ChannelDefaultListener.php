<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\EventListener;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\BankAccountInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ParcelTemplateInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\SenderInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ChannelDefaultRepositoryInterface;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;

/**
 * Keeps "exactly one default per channel that has records" for senders, parcel templates and COD
 * bank accounts (ADR-0011 D4, D5, D6) when the admin creates, edits or deletes them.
 *
 * Sits on the pre_create, pre_update, post_create, post_update and post_delete events of the Sylius
 * resource controller and works through the three channel default repositories. The default is never
 * switched in a pre_* event: the controller fires those outside the save transaction, so a bulk
 * UPDATE there would autocommit and a failing flush (unique name race, concurrent default, any DB
 * error) would leave the channel without a default. Instead pre_* only decides whether the record
 * should become the default and, when it must take the flag over, withholds the marker from the
 * flush; the switch itself runs after the save through ChannelDefaultRepositoryInterface::makeDefault(),
 * which clears the old default and sets the new one in a single transaction. The unique
 * (channel, default marker) index stays the last line of defence.
 *
 * @internal
 */
final class ChannelDefaultListener
{
    /**
     * Records that must become the channel default once their save has succeeded.
     *
     * @var \WeakMap<SenderInterface|ParcelTemplateInterface|BankAccountInterface, true>
     */
    private \WeakMap $pending;

    /**
     * @param ChannelDefaultRepositoryInterface<SenderInterface>         $senderRepository
     * @param ChannelDefaultRepositoryInterface<ParcelTemplateInterface> $parcelTemplateRepository
     * @param ChannelDefaultRepositoryInterface<BankAccountInterface>    $bankAccountRepository
     */
    public function __construct(
        private readonly ChannelDefaultRepositoryInterface $senderRepository,
        private readonly ChannelDefaultRepositoryInterface $parcelTemplateRepository,
        private readonly ChannelDefaultRepositoryInterface $bankAccountRepository,
    ) {
        $this->pending = new \WeakMap();
    }

    /**
     * The first record of a channel is a default candidate, and so is a record saved with the flag.
     */
    public function onPreCreate(ResourceControllerEvent $event): void
    {
        $this->prepare($event);
    }

    /**
     * A record saved as default is a candidate; unchecking the flag of the channel's only default is
     * reverted.
     */
    public function onPreUpdate(ResourceControllerEvent $event): void
    {
        $this->prepare($event);
    }

    /**
     * Switches the default of the channel after the insert has been committed.
     */
    public function onPostCreate(ResourceControllerEvent $event): void
    {
        $this->promotePending($event);
    }

    /**
     * Switches the default of the channel after the update has been committed.
     */
    public function onPostUpdate(ResourceControllerEvent $event): void
    {
        $this->promotePending($event);
    }

    /**
     * Promotes the oldest remaining record when the deleted one was the default of its channel.
     */
    public function onPostDelete(ResourceControllerEvent $event): void
    {
        $subject = $this->subjectOf($event);
        $channel = $subject?->getChannel();
        if (null === $subject || null === $channel || !$subject->isDefault()) {
            return;
        }
        $repository = $this->repositoryFor($subject);
        $successor = $repository->findOldestInChannel($channel);
        if (null !== $successor) {
            $repository->makeDefault($successor);
        }
    }

    private function prepare(ResourceControllerEvent $event): void
    {
        $subject = $this->subjectOf($event);
        $channel = $subject?->getChannel();
        if (null === $subject || null === $channel) {
            return;
        }
        $repository = $this->repositoryFor($subject);
        $id = $subject->getId();

        $wantsDefault = $subject->isDefault() || !$repository->hasDefaultInChannel($channel, $id);
        if (!$wantsDefault) {
            return;
        }
        if (null !== $id && $repository->findDefaultForChannel($channel)?->getId() === $id) {
            $subject->setDefault(true);

            return;
        }

        $subject->setDefault(false);
        $this->pending[$subject] = true;
    }

    private function promotePending(ResourceControllerEvent $event): void
    {
        $subject = $this->subjectOf($event);
        if (null === $subject || !isset($this->pending[$subject])) {
            return;
        }
        unset($this->pending[$subject]);

        $this->repositoryFor($subject)->makeDefault($subject);
    }

    private function subjectOf(ResourceControllerEvent $event): SenderInterface|ParcelTemplateInterface|BankAccountInterface|null
    {
        $subject = $event->getSubject();

        return $subject instanceof SenderInterface || $subject instanceof ParcelTemplateInterface || $subject instanceof BankAccountInterface ? $subject : null;
    }

    /**
     * @return ChannelDefaultRepositoryInterface<SenderInterface>|ChannelDefaultRepositoryInterface<ParcelTemplateInterface>|ChannelDefaultRepositoryInterface<BankAccountInterface>
     */
    private function repositoryFor(SenderInterface|ParcelTemplateInterface|BankAccountInterface $subject): ChannelDefaultRepositoryInterface
    {
        return match (true) {
            $subject instanceof SenderInterface => $this->senderRepository,
            $subject instanceof ParcelTemplateInterface => $this->parcelTemplateRepository,
            default => $this->bankAccountRepository,
        };
    }
}
