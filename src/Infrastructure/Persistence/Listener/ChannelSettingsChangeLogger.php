<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Listener;

use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettings;
use Psr\Log\LoggerInterface;

/**
 * Doctrine entity listener writing an operational trail of channel settings changes to the
 * "polkurier" log channel (ADR-0007, decision 7): creation, environment switches (with both
 * values) and which profile fields changed. It never logs URLs, logins or tokens, only field
 * names. A persistent audit with the acting administrator is planned in R9.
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

    public function preUpdate(ChannelSettings $settings, PreUpdateEventArgs $event): void
    {
        $context = ['channel' => $settings->getChannel()?->getCode()];

        if ($event->hasChangedField('activeEnvironment')) {
            $old = $event->getOldValue('activeEnvironment');
            $context['environment_from'] = $old instanceof ApiEnvironment ? $old->value : null;
            $context['environment_to'] = $settings->getActiveEnvironment()->value;
            $this->logger->warning('Polkurier active environment changed.', $context);
        }

        $changed = array_values(array_filter(self::PROFILE_FIELDS, $event->hasChangedField(...)));
        if ([] !== $changed) {
            $this->logger->notice('Polkurier channel credentials changed.', [
                'channel' => $context['channel'],
                'fields' => implode(',', $changed),
            ]);
        }
    }
}
