<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredBankAccount;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredCoverAddress;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredParcelTemplate;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredSender;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredService;
use Polkurier\SyliusPlugin\Application\Port\Result\ShippingDefaults;
use Polkurier\SyliusPlugin\Application\Port\ShippingConfiguration;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Request-scoped memo in front of the ShippingConfiguration port (ADR-0011 decision 12, ADR-0028 W9).
 *
 * Infrastructure decorator of DoctrineShippingConfiguration. The shipment draft (PrepareShipmentDraft) reads the same
 * per-channel configuration (shipping method mapping, default sender, default parcel template, channel shipping
 * defaults, ...) for every shipment it builds; on the bulk shipping page that was one query per read and row. This
 * remembers every answer, null and `false` included, per channel code and argument, so each distinct read costs one
 * query per request whatever the number of drafts.
 *
 * The memo lives for one request only: kernel.reset clears it (between HTTP requests, and between messages of a
 * long-running worker). Within a request the configuration is assumed not to change; no code path writes the
 * channel configuration and then builds a draft in the same request (the admin configuration forms and the sender point
 * confirmation redirect after the write, and the bank account verification only writes columns this port does not
 * return). The results are immutable objects, so sharing them between drafts is safe.
 *
 * @internal
 */
final class MemoizedShippingConfiguration implements ShippingConfiguration, ResetInterface
{
    /** @var array<string, ConfiguredSender|null> */
    private array $defaultSenders = [];

    /** @var array<string, ConfiguredParcelTemplate|null> */
    private array $defaultParcelTemplates = [];

    /** @var array<string, array<string, ConfiguredService|null>> */
    private array $services = [];

    /** @var array<string, array<int, ConfiguredSender|null>> */
    private array $senders = [];

    /** @var array<string, array<string, bool>> */
    private array $cashOnDelivery = [];

    /** @var array<string, ConfiguredBankAccount|null> */
    private array $defaultBankAccounts = [];

    /** @var array<string, array<int, ConfiguredBankAccount|null>> */
    private array $bankAccounts = [];

    /** @var array<string, ShippingDefaults> */
    private array $shippingDefaults = [];

    /** @var array<string, array<int, ConfiguredCoverAddress|null>> */
    private array $coverAddresses = [];

    public function __construct(private readonly ShippingConfiguration $inner)
    {
    }

    public function defaultSender(string $channelCode): ?ConfiguredSender
    {
        if (!array_key_exists($channelCode, $this->defaultSenders)) {
            $this->defaultSenders[$channelCode] = $this->inner->defaultSender($channelCode);
        }

        return $this->defaultSenders[$channelCode];
    }

    public function defaultParcelTemplate(string $channelCode): ?ConfiguredParcelTemplate
    {
        if (!array_key_exists($channelCode, $this->defaultParcelTemplates)) {
            $this->defaultParcelTemplates[$channelCode] = $this->inner->defaultParcelTemplate($channelCode);
        }

        return $this->defaultParcelTemplates[$channelCode];
    }

    public function serviceFor(string $channelCode, string $shippingMethodCode): ?ConfiguredService
    {
        if (!array_key_exists($shippingMethodCode, $this->services[$channelCode] ?? [])) {
            $this->services[$channelCode][$shippingMethodCode] = $this->inner->serviceFor($channelCode, $shippingMethodCode);
        }

        return $this->services[$channelCode][$shippingMethodCode];
    }

    public function senderOf(string $channelCode, int $senderId): ?ConfiguredSender
    {
        if (!array_key_exists($senderId, $this->senders[$channelCode] ?? [])) {
            $this->senders[$channelCode][$senderId] = $this->inner->senderOf($channelCode, $senderId);
        }

        return $this->senders[$channelCode][$senderId];
    }

    public function isCashOnDelivery(string $channelCode, string $paymentMethodCode): bool
    {
        return $this->cashOnDelivery[$channelCode][$paymentMethodCode] ??= $this->inner->isCashOnDelivery($channelCode, $paymentMethodCode);
    }

    public function defaultBankAccount(string $channelCode): ?ConfiguredBankAccount
    {
        if (!array_key_exists($channelCode, $this->defaultBankAccounts)) {
            $this->defaultBankAccounts[$channelCode] = $this->inner->defaultBankAccount($channelCode);
        }

        return $this->defaultBankAccounts[$channelCode];
    }

    public function bankAccountOf(string $channelCode, int $bankAccountId): ?ConfiguredBankAccount
    {
        if (!array_key_exists($bankAccountId, $this->bankAccounts[$channelCode] ?? [])) {
            $this->bankAccounts[$channelCode][$bankAccountId] = $this->inner->bankAccountOf($channelCode, $bankAccountId);
        }

        return $this->bankAccounts[$channelCode][$bankAccountId];
    }

    public function shippingDefaults(string $channelCode): ShippingDefaults
    {
        return $this->shippingDefaults[$channelCode] ??= $this->inner->shippingDefaults($channelCode);
    }

    public function coverAddressOf(string $channelCode, int $coverAddressId): ?ConfiguredCoverAddress
    {
        if (!array_key_exists($coverAddressId, $this->coverAddresses[$channelCode] ?? [])) {
            $this->coverAddresses[$channelCode][$coverAddressId] = $this->inner->coverAddressOf($channelCode, $coverAddressId);
        }

        return $this->coverAddresses[$channelCode][$coverAddressId];
    }

    /** Forgets every remembered answer, so the next request reads the current configuration (kernel.reset). */
    public function reset(): void
    {
        $this->defaultSenders = [];
        $this->defaultParcelTemplates = [];
        $this->services = [];
        $this->senders = [];
        $this->cashOnDelivery = [];
        $this->defaultBankAccounts = [];
        $this->bankAccounts = [];
        $this->shippingDefaults = [];
        $this->coverAddresses = [];
    }
}
