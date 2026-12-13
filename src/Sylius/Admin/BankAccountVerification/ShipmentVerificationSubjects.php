<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationSubject;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationSubjectKind;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\BankAccountVerificationPresenter;
use Sylius\Component\Core\Model\ShipmentInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * VerificationSubjectResolver for the verification started from a shipment draft refused with
 * BANK_ACCOUNT_NOT_VERIFIED (ADR-0021 W3).
 *
 * Loads the shipment through ShipmentDraftAccess (administrator, CSRF bound to the shipment id, 409 for a submitted
 * shipment), refuses a shipment the Sylius states lock, and takes the payout account from the draft rebuilt from the
 * order (DraftPayoutAccount). The page header is the order number linking to the order.
 *
 * @internal
 */
final class ShipmentVerificationSubjects implements VerificationSubjectResolver
{
    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentDraftProvider $drafts,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function kind(): VerificationSubjectKind
    {
        return VerificationSubjectKind::Shipment;
    }

    public function csrfTokenId(string $prefix, int $id): string
    {
        return $prefix . $id;
    }

    public function forPost(Request $request, int $id, string $csrfPrefix): ResolvedVerificationSubject
    {
        $shipment = $this->access->shipmentForPost($request, $id, $csrfPrefix);

        return new ResolvedVerificationSubject(
            VerificationSubject::shipment($id),
            $this->access->channelCodeOf($shipment),
            ShipmentDraftPageRenderer::isEditable($shipment) ? null : BankAccountVerificationPresenter::REFUSED_NOT_EDITABLE,
            $shipment,
        );
    }

    public function forRead(int $id): ResolvedVerificationSubject
    {
        $shipment = $this->access->shipment($id);
        $locked = $this->access->isSubmitted($id) || !ShipmentDraftPageRenderer::isEditable($shipment);

        return new ResolvedVerificationSubject(
            VerificationSubject::shipment($id),
            $this->access->channelCodeOf($shipment),
            $locked ? BankAccountVerificationPresenter::REFUSED_NOT_EDITABLE : null,
            $shipment,
        );
    }

    public function payoutAccount(ResolvedVerificationSubject $resolved): ?PayoutAccount
    {
        \assert($resolved->source instanceof ShipmentInterface);

        return DraftPayoutAccount::of($this->drafts->forShipment($resolved->source));
    }

    public function header(ResolvedVerificationSubject $resolved): array
    {
        \assert($resolved->source instanceof ShipmentInterface);
        $order = $resolved->source->getOrder();

        return [
            'label' => (string) $order?->getNumber(),
            'url' => null === $order ? null : $this->urlGenerator->generate('sylius_admin_order_show', ['id' => $order->getId()]),
        ];
    }
}
