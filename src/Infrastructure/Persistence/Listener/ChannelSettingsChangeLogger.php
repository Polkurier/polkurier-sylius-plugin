<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Listener;

use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettings;
use Psr\Log\LoggerInterface;

/**
 * Doctrine entity listener writing an operational trail of channel settings changes to the
 * "polkurier" log channel (ADR-0007, decision 7): creation, environment switches (with both
 * values) and which profile fields changed. It never logs URLs, logins or tokens, only field
 * names. A persistent audit with the acting administrator is planned in R9.
 *
 * Updates are logged in postUpdate, after the UPDATE succeeded: a write refused by the optimistic lock
 * (SEC-07) throws before postUpdate, so it leaves no "changed" entry for a change that never happened.
 * postUpdate still runs inside the flush transaction, before the commit (DB-15): an entry can therefore
 * remain for an update whose commit fails afterwards, which is accepted for an operational log.
 *
 * @internal
 */
final class ChannelSettingsChangeLogger
{
    private const PROFILE_FIELDS = [
        'sandboxProfile.apiUrl', 'sandboxProfile.login', 'sandboxProfile.encryptedToken',
        'productionProfile.apiUrl', 'productionProfile.login', 'productionProfile.encryptedToken',
    ];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function prePersist(ChannelSettings $settings, PrePersistEventArgs $event): void
    {
        $this->logger->notice('Polkurier channel settings created.', [
            'channel' => $settings->getChannel()?->getCode(),
            'environment' => $settings->getActiveEnvironment()->value,
        ]);
    }

    /**
     * Logs an environment switch and the changed profile field names of a settings update that has just been
     * written. The changeset of the running flush is still held by the unit of work at this point.
     */
    public function postUpdate(ChannelSettings $settings, PostUpdateEventArgs $event): void
    {
        $changeSet = $event->getObjectManager()->getUnitOfWork()->getEntityChangeSet($settings);
        $context = ['channel' => $settings->getChannel()?->getCode()];

        if (isset($changeSet['activeEnvironment'])) {
            // The changeset holds the enum's backing value (Doctrine's EnumPropertyAccessor), not the case.
            $old = $changeSet['activeEnvironment'][0];
            $context['environment_from'] = match (true) {
                $old instanceof ApiEnvironment => $old->value,
                \is_string($old) => ApiEnvironment::tryFrom($old)?->value,
                default => null,
            };
            $context['environment_to'] = $settings->getActiveEnvironment()->value;
            $this->logger->warning('Polkurier active environment changed.', $context);
        }

        $changed = array_values(array_filter(self::PROFILE_FIELDS, static fn (string $field): bool => isset($changeSet[$field])));
        if ([] !== $changed) {
            $this->logger->notice('Polkurier channel credentials changed.', [
                'channel' => $context['channel'],
                'fields' => implode(',', $changed),
            ]);
        }
    }
}
