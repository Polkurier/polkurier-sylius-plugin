<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkResultsMemory;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkReturnMemory;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkReviewBuilder;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkSelectedShipment;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkSelectionLoader;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkShipmentsAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\BulkCreatePresenter;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Twig\Environment;

/**
 * Admin page "Bulk shipping" (ADR-0028 K5, K12, K14): review, confirmation and result of a bulk run in one page.
 *
 * GET only, administrators only; reached from the bulk action of the order list (`ids[]` = Sylius order ids) or of the
 * Zlecenia list (`ids[]` = `polkurier_shipment` row ids, `source=shipments`: labels only). Loads the selection with a
 * constant number of queries (BulkSelectionLoader), builds the rows, kinds, fingerprints, account keys and label groups
 * (BulkReviewBuilder) and, with `run=<token>`, the result panel of the admin's last run (BulkResultsMemory); with
 * `rest=1` the rows the run did not start are ticked instead of the default ones ("send the rest", K4). Never calls the
 * Polkurier API, never fetches pickup windows and never writes to the database (invariant 1); it only remembers the
 * selection's ids in the session (BulkReturnMemory) for the way back from the draft pages. Without a valid `run` in orders mode it
 * asks BulkResultsMemory::latestFor() for a recent run of the same shipments, whose redirect may have been lost to a proxy
 * timeout, and offers a link to its result (`recent_run_token`). The page lists orders of customers, so the response is
 * private and no-store.
 *
 * @internal
 */
final class BulkShipmentsPageAction
{
    public function __construct(
        private readonly BulkShipmentsAccess $access,
        private readonly BulkSelectionLoader $loader,
        private readonly BulkReviewBuilder $builder,
        private readonly BulkResultsMemory $memory,
        private readonly BulkReturnMemory $returnMemory,
        private readonly BulkCreatePresenter $presenter,
        private readonly Environment $twig,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws AccessDeniedHttpException when the user is not an administrator
     */
    public function __invoke(Request $request): Response
    {
        $this->access->assertAdministrator();

        $query = $request->query->all();
        $selection = $this->loader->load(BulkShipmentsAccess::ids($query), BulkShipmentsAccess::source($query));
        $token = $request->query->get('run');
        $run = \is_string($token) && '' !== $token ? $this->memory->recall($token) : null;
        $preselect = null !== $run && '1' === $request->query->get('rest') ? $run->notStartedShipmentIds() : null;
        $recentRunToken = null === $run && !$selection->isLabelsMode()
            ? $this->memory->latestFor(array_map(static fn (BulkSelectedShipment $shipment): int => $shipment->shipmentId, $selection->shipments), $this->clock->now())
            : null;
        $review = $this->builder->build($selection, $preselect);
        $this->returnMemory->remember($selection);

        $results = [];
        foreach ($run->rows ?? [] as $row) {
            $results[] = ['row' => $row, 'message' => $this->presenter->row($row)];
        }

        $response = new Response($this->twig->render('@PolkurierSyliusPlugin/admin/bulk_shipments/index.html.twig', [
            'review' => $review,
            'selection' => $selection,
            'run' => $run,
            'run_token' => null !== $run ? $token : null,
            'recent_run_token' => $recentRunToken,
            'results' => $results,
            'stop' => null !== $run ? $this->presenter->stop($run) : null,
            'create_token_id' => BulkShipmentsAccess::CREATE_TOKEN_ID,
            'labels_token_id' => BulkShipmentsAccess::LABELS_TOKEN_ID,
            'protocols_token_id' => BulkShipmentsAccess::PROTOCOLS_TOKEN_ID,
        ]));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
