<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CodPaymentMethodInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * Cash on delivery payment methods per channel (ADR-0011 D6, P7).
 *
 * @template T of CodPaymentMethodInterface
 * @extends RepositoryInterface<T>
 *
 * @internal
 */
interface CodPaymentMethodRepositoryInterface extends RepositoryInterface
{
    /**
     * Whether the payment method with this code is marked as cash on delivery in the channel with this
     * code; one query joined on the channel and the payment method, by codes.
     */
    public function existsForChannelAndPaymentMethodCodes(string $channelCode, string $paymentMethodCode): bool;

    /** Grid query: mappings with their channel and payment method joined (no N+1 in the list). */
    public function createListQueryBuilder(): QueryBuilder;
}
