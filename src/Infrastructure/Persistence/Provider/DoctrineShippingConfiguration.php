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
use Polkurier\SyliusPlugin\Application\Sender\PointConfirmationScope;
use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\CodReturn;
use Polkurier\SyliusPlugin\Domain\Shipment\CodSettlement;
use Polkurier\SyliusPlugin\Domain\Shipment\DescriptionTemplate;
use Polkurier\SyliusPlugin\Domain\Shipment\InsuranceDefaultMode;
use Polkurier\SyliusPlugin\Domain\Shipment\Party;
use Polkurier\SyliusPlugin\Domain\Shipment\StreetAddress;
use Polkurier\SyliusPlugin\Domain\Shipment\WeightUnit;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\BankAccountInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelShippingDefaultsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CodPaymentMethodInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CoverAddressInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ParcelTemplateInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\SenderInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShippingMethodMappingInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\BankAccountRepositoryInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ChannelShippingDefaultsRepositoryInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\CodPaymentMethodRepositoryInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\CoverAddressRepositoryInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ParcelTemplateRepositoryInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\SenderRepositoryInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ShippingMethodMappingRepositoryInterface;

/**
 * ShippingConfiguration backed by the sender, parcel template, shipping method mapping, COD payment method,
 * bank account and channel shipping defaults tables.
 *
 * Infrastructure adapter of the shipment draft (ADR-0011): maps the admin resources to the
 * immutable results of the application layer. Each method is exactly one query by channel code,
 * so no channel entity is loaded (a sender with a confirmed drop-off point adds one read of the channel's
 * active environment, see configuredSender()), and missing configuration yields null instead of an exception.
 * The exception is shippingDefaults(), which never yields null: a missing row or an unreadable stored value
 * falls back to the built-in default of that field.
 *
 * @internal
 */
final class DoctrineShippingConfiguration implements ShippingConfiguration
{
    /**
     * @param SenderRepositoryInterface<SenderInterface>                               $senders
     * @param ParcelTemplateRepositoryInterface<ParcelTemplateInterface>               $parcelTemplates
     * @param ShippingMethodMappingRepositoryInterface<ShippingMethodMappingInterface> $mappings
     * @param CodPaymentMethodRepositoryInterface<CodPaymentMethodInterface>           $codPaymentMethods
     * @param BankAccountRepositoryInterface<BankAccountInterface>                     $bankAccounts
     * @param ChannelShippingDefaultsRepositoryInterface<ChannelShippingDefaultsInterface> $shippingDefaults
     * @param CoverAddressRepositoryInterface<CoverAddressInterface>                   $coverAddresses
     */
    public function __construct(
        private readonly SenderRepositoryInterface $senders,
        private readonly ParcelTemplateRepositoryInterface $parcelTemplates,
        private readonly ShippingMethodMappingRepositoryInterface $mappings,
        private readonly CodPaymentMethodRepositoryInterface $codPaymentMethods,
        private readonly BankAccountRepositoryInterface $bankAccounts,
        private readonly ChannelShippingDefaultsRepositoryInterface $shippingDefaults,
        private readonly PointConfirmationScope $pointConfirmationScope,
        private readonly CoverAddressRepositoryInterface $coverAddresses,
    ) {
    }

    public function defaultSender(string $channelCode): ?ConfiguredSender
    {
        $sender = $this->senders->findDefaultForChannelCode($channelCode);

        return $sender instanceof SenderInterface ? $this->configuredSender($sender, $channelCode) : null;
    }

    public function defaultParcelTemplate(string $channelCode): ?ConfiguredParcelTemplate
    {
        $template = $this->parcelTemplates->findDefaultForChannelCode($channelCode);
        if (!$template instanceof ParcelTemplateInterface) {
            return null;
        }

        return new ConfiguredParcelTemplate(
            $template->getName() ?? '',
            $template->getShipmentType(),
            $template->getPackType(),
            $template->getLengthCm() ?? 0,
            $template->getWidthCm() ?? 0,
            $template->getHeightCm() ?? 0,
            $template->getWeightGrams() ?? 0,
        );
    }

    public function serviceFor(string $channelCode, string $shippingMethodCode): ?ConfiguredService
    {
        $service = $this->mappings->findServiceByChannelAndShippingMethodCodes($channelCode, $shippingMethodCode);

        return null === $service ? null : new ConfiguredService($service['code'], $service['name'] ?? '', $service['requires_point']);
    }

    public function senderOf(string $channelCode, int $senderId): ?ConfiguredSender
    {
        $sender = $this->senders->findOneByIdAndChannelCode($senderId, $channelCode);

        return $sender instanceof SenderInterface ? $this->configuredSender($sender, $channelCode) : null;
    }

    /**
     * A point confirmation counts only in the transport and environment it was made in, so one made by
     * the mock transport or in the sandbox is checked again in production (ADR-0011 P10). The channel's
     * active environment is read only for a sender with a confirmed point.
     */
    private function configuredSender(SenderInterface $sender, string $channelCode): ConfiguredSender
    {
        $confirmed = $sender->isPointConfirmed() && $sender->isPointConfirmedIn($this->pointConfirmationScope->current($channelCode));

        return new ConfiguredSender($sender->getName() ?? '', $sender->toParty(), $sender->getPointProvider(), $confirmed);
    }

    public function isCashOnDelivery(string $channelCode, string $paymentMethodCode): bool
    {
        return $this->codPaymentMethods->existsForChannelAndPaymentMethodCodes($channelCode, $paymentMethodCode);
    }

    public function defaultBankAccount(string $channelCode): ?ConfiguredBankAccount
    {
        return $this->configuredAccount($this->bankAccounts->findDefaultForChannelCode($channelCode));
    }

    public function bankAccountOf(string $channelCode, int $bankAccountId): ?ConfiguredBankAccount
    {
        return $this->configuredAccount($this->bankAccounts->findOneByIdAndChannelCode($bankAccountId, $channelCode));
    }

    public function coverAddressOf(string $channelCode, int $coverAddressId): ?ConfiguredCoverAddress
    {
        $address = $this->coverAddresses->findOneByIdAndChannelCode($coverAddressId, $channelCode);
        if (!$address instanceof CoverAddressInterface || null === $address->getId()) {
            return null;
        }

        return new ConfiguredCoverAddress(
            $address->getId(),
            $address->getName() ?? '',
            new Party(
                $address->getPerson() ?? '',
                new StreetAddress($address->getStreet() ?? '', $address->getHouseNumber() ?? '', $address->getFlatNumber() ?? ''),
                $address->getPostcode() ?? '',
                $address->getCity() ?? '',
                'PL',
                $address->getEmail() ?? '',
                $address->getPhone() ?? '',
                $address->getCompany() ?? '',
            ),
        );
    }

    public function shippingDefaults(string $channelCode): ShippingDefaults
    {
        $row = $this->shippingDefaults->findValuesByChannelCode($channelCode);
        if (null === $row) {
            return ShippingDefaults::builtIn();
        }

        $builtIn = ShippingDefaults::builtIn();
        $mode = InsuranceDefaultMode::tryFrom($row['insurance_mode']) ?? $builtIn->insuranceMode;
        $amount = $row['insurance_amount_minor'];
        // A fixed insurance needs a positive amount; without one it cannot be applied, so none is used.
        if (InsuranceDefaultMode::Fixed === $mode && (null === $amount || $amount <= 0)) {
            $mode = InsuranceDefaultMode::None;
        }

        return new ShippingDefaults(
            WeightUnit::tryFrom($row['weight_unit']) ?? $builtIn->weightUnit,
            '' === trim($row['description_template']) ? DescriptionTemplate::DEFAULT : $row['description_template'],
            $mode,
            InsuranceDefaultMode::Fixed === $mode ? $amount : null,
            $row['cover_address_id'],
            self::defaultServicesOf($row['default_services']),
            null === $row['cod_settlement'] ? $builtIn->codSettlement : (CodSettlement::tryFrom($row['cod_settlement']) ?? $builtIn->codSettlement),
            null === $row['cod_return'] ? $builtIn->codReturn : (CodReturn::tryFrom($row['cod_return']) ?? $builtIn->codReturn),
        );
    }

    /**
     * Fails safe like the draft store: a garbled stored value means no default services (nothing paid is
     * ordered), unknown codes, duplicates and services that may not be channel defaults are dropped.
     *
     * @return list<AdditionalService>
     */
    private static function defaultServicesOf(?string $stored): array
    {
        if (null === $stored) {
            return [];
        }

        try {
            $codes = json_decode($stored, true, 3, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($codes) || !array_is_list($codes)) {
            return [];
        }

        $services = [];
        foreach ($codes as $code) {
            $service = is_string($code) ? AdditionalService::tryFrom($code) : null;
            if (null !== $service && $service->isChannelDefaultCandidate() && !in_array($service, $services, true)) {
                $services[] = $service;
            }
        }

        return $services;
    }

    /**
     * An account without an id or a number cannot pay out, so it is reported as missing.
     */
    private function configuredAccount(?object $account): ?ConfiguredBankAccount
    {
        if (!$account instanceof BankAccountInterface || null === $account->getId() || null === $account->getNumber()) {
            return null;
        }

        return new ConfiguredBankAccount($account->getId(), $account->getName() ?? '', $account->getNumber());
    }
}
