<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

/**
 * Doctrine optimistic-lock version of an admin-editable plugin entity (SEC-07, SEC-19); implements
 * Sylius\Resource\Model\VersionedInterface.
 *
 * Used by the entities of the resources with an admin update route (channel settings, bank accounts, senders, cover
 * addresses, shipping method mappings, channel shipping defaults, parcel templates), each mapping the property as
 * `<field name="version" ... version="true" />`. Doctrine increments the column on every UPDATE and compares it with the
 * in-memory value, which the admin form (OptimisticLockVersionType) sets to the version the page was opened with, so a
 * save based on values another administrator changed meanwhile fails instead of silently overwriting them. A new
 * entity starts at 1, the column default the INSERT leaves to the database.
 *
 * @internal
 */
trait OptimisticLockVersionTrait
{
    private ?int $version = 1;

    /**
     * The version the entity was loaded with, or the one an admin form submitted.
     *
     * @return int|null null only after a form submitted an empty version, which no stored row matches
     */
    public function getVersion(): ?int
    {
        return $this->version;
    }

    /**
     * Sets the version Doctrine compares with the stored one on the next UPDATE; written by the admin form only.
     *
     * @param int|null $version the version the edit form was opened with; null makes a save with changes fail
     */
    public function setVersion(?int $version): void
    {
        $this->version = $version;
    }
}
