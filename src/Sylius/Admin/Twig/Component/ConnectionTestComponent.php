<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component;

use Polkurier\SyliusPlugin\Application\Connection\StoredConnectionCheck;
use Polkurier\SyliusPlugin\Application\Connection\TestConnection;
use Polkurier\SyliusPlugin\Application\Port\ConnectionCheckStore;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ChannelSettingsRepositoryInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ChannelProfileActionGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\TestConnectionAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ActionResult;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ProfileActionResultPresenter;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Sylius\TwigHooks\LiveComponent\HookableLiveComponentTrait;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * "Connection test" card of the channel's Polkurier settings as a live component (ADR-0010, decision 3):
 * the result appears in the card without leaving the page.
 *
 * Works on the saved profile identified by the settings id, a read-only prop signed by the live
 * checksum; the unsaved form is never read. The API is called only by the test() action, after the
 * same administrator and CSRF checks as the POST fallback (TestConnectionAction), which the card's
 * buttons keep using when JavaScript does not run. Rendering never calls the API. The session lock is released
 * (LiveSessionRelease) after those checks and before the API call, so other admin requests do not wait for it.
 *
 * @internal
 */
#[AsLiveComponent]
final class ConnectionTestComponent
{
    use DefaultActionTrait;
    use HookableLiveComponentTrait;

    #[LiveProp]
    public ?int $settingsId = null;

    /** Outcome of the action run in this request; not a prop, so it is gone after the next render. */
    public ?ActionResult $result = null;

    /**
     * @param ChannelSettingsRepositoryInterface<ChannelSettingsInterface> $settingsRepository
     */
    public function __construct(
        private readonly ChannelProfileActionGuard $guard,
        private readonly TestConnection $testConnection,
        private readonly ProfileActionResultPresenter $presenter,
        private readonly ChannelSettingsRepositoryInterface $settingsRepository,
        private readonly ConnectionCheckStore $checkStore,
        private readonly LiveSessionRelease $session,
    ) {
    }

    /**
     * The last stored test result of each environment, shown under the buttons (R9 S8, ADR-0018 D4). Read from the
     * database only; rendering never calls the API. Re-read on every render, so a test run by the action shows at once.
     *
     * @return array<string, StoredConnectionCheck|null> keyed by environment value; null = no current result
     */
    public function lastChecks(): array
    {
        $channelCode = null === $this->settingsId ? null : $this->settingsRepository->find($this->settingsId)?->getChannel()?->getCode();

        $checks = [];
        foreach (ApiEnvironment::cases() as $environment) {
            $checks[$environment->value] = null === $channelCode ? null : $this->checkStore->last($channelCode, $environment);
        }

        return $checks;
    }

    /**
     * Tests the saved profile of the given environment with read-only requests.
     *
     * @param string $environment "sandbox" or "production"
     * @param string $token       CSRF token issued for this settings id
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator or an invalid token
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException     for unknown settings or environment
     */
    #[LiveAction]
    public function test(#[LiveArg] string $environment, #[LiveArg] string $token): void
    {
        [$channelCode, $apiEnvironment] = $this->guard->resolveWithToken((int) $this->settingsId, $environment, $token, TestConnectionAction::CSRF_TOKEN_PREFIX);
        $this->session->release();

        $this->result = $this->presenter->connectionTest(($this->testConnection)($channelCode, $apiEnvironment));
    }
}
