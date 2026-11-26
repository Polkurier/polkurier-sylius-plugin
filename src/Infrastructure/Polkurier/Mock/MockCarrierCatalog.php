<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Port\CarrierCatalog;
use Polkurier\SyliusPlugin\Application\Port\Result\CarrierListResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Carrier\AdditionalFieldDefinition;
use Polkurier\SyliusPlugin\Domain\Carrier\AdditionalFieldType;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;
use Polkurier\SyliusPlugin\Domain\Carrier\PickupRules;
use Polkurier\SyliusPlugin\Domain\Carrier\PointRequirement;
use Polkurier\SyliusPlugin\Domain\Carrier\ServiceCapabilities;
use Polkurier\SyliusPlugin\Domain\Carrier\ServiceOptions;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;

/**
 * CarrierCatalog of the default `mock` transport: a fixed list, without any network traffic.
 *
 * The list mirrors `tests/Fixtures/polkurier/available_carriers.success.json`, capabilities included
 * (ADR-0011 D10; DPD and DPD Pickup take cash on delivery only with insurance, UPS has none): a courier
 * with neither recipient nor sender point, two services delivering to a pickup point, a point-to-courier service (sender point
 * only, so not mappable) a foreign courier and a freight carrier with a required field, so the mapping panel can be tried
 * end to end on a fresh installation. Label address (`COVER_ADDRESS_SENDER`, P11a): offered by DPD, DPD Pickup and
 * Pocztex, not by the InPost parcel locker and UPS, so a draft can show `not_available` in tests.
 * Pickup rules (P10): DPD needs date and hours and allows
 * self-service (`nocourierorder`), the parcel locker defaults to it, the other services report a block with nothing required. The result is flagged `simulated`; it is the same for every
 * profile, because the mock has no accounts.
 *
 * Service options (P13): DPD offers COURIER_WITH_LABEL and refuses SATURDAY_DELIVERY, the parcel locker offers
 * WEEK_COLLECTION, the others list no flags; SMS is listed nowhere. The only service with a required
 * additional field is RABEN (`external_transport_security`, as in the real catalog); no Behat scenario uses it, so
 * the other mock services stay quotable.
 *
 * @internal
 */
final class MockCarrierCatalog implements CarrierCatalog
{
    public function listCarriers(ApiProfile $profile): CarrierListResult
    {
        return new CarrierListResult([
            new Carrier('DPD', 'DPD Classic', false, PointRequirement::None, PointRequirement::None, [], new ServiceCapabilities(true, true, true, true, [ShipmentType::Palette], true), new PickupRules(true, true, true, true, false), new ServiceOptions(true, [
                'COURIER_WITH_LABEL' => ['available' => true, 'default' => false],
                'SATURDAY_DELIVERY' => ['available' => false, 'default' => false],
            ])),
            new Carrier('INPOST_PACZKOMAT', 'InPost Paczkomat', false, PointRequirement::Required, PointRequirement::Optional, ['INPOST_PACZKOMAT'], new ServiceCapabilities(true, true, false, true, [], false), new PickupRules(true, false, false, true, true), new ServiceOptions(true, [
                'WEEK_COLLECTION' => ['available' => true, 'default' => false],
            ])),
            new Carrier('DPD_POINT', 'DPD Pickup', false, PointRequirement::Required, PointRequirement::None, ['DPD_POINT'], new ServiceCapabilities(true, true, true, true, [], true), new PickupRules(true), new ServiceOptions(true)),
            new Carrier('POCZTEX_PUNKT', 'Pocztex Punkt-Kurier', false, PointRequirement::None, PointRequirement::Required, ['POCZTEX_PUNKT'], new ServiceCapabilities(true, true, false, true, [], true), new PickupRules(true), new ServiceOptions(true)),
            new Carrier('UPS', 'UPS Standard', true, PointRequirement::None, PointRequirement::None, [], new ServiceCapabilities(true, false, false, true, [], false), new PickupRules(true), new ServiceOptions(true)),
            new Carrier('RABEN', 'Raben', false, PointRequirement::None, PointRequirement::None, [], new ServiceCapabilities(true, false, false, true, [], false), new PickupRules(true, true), new ServiceOptions(true, [], [
                new AdditionalFieldDefinition('external_transport_security', 'Zabezpieczenie transportowe', AdditionalFieldType::Select, true, [
                    'TAPE' => 'Taśma',
                    'TRANSPARENT_FOIL' => 'Folia przezroczysta',
                    'SHRINK_FILM' => 'Folia termokurczliwa',
                ]),
            ])),
        ], true);
    }
}
