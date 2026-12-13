<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationAvailability;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\BankAccountInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationStarter;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationSubjectResolver;
use Psr\Log\LoggerInterface;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Offers the payout account verification right after the admin saved a new bank account or changed its number
 * (ADR-0022 D1, D6): the admin is redirected to the statement page instead of the list, "Cancel" there leaves the
 * saved account as it is.
 *
 * Sits on the pre_update, post_create and post_update events of the `polkurier_sylius.bank_account` resource, after
 * ChannelDefaultListener (lower priority), and hands over to VerificationStarter in quiet mode, which also lifts
 * the execution time limit and releases the session before its API reads. pre_update remembers the canonical number
 * from the original Doctrine data; a renamed account, a changed `default` flag or the same number in another notation
 * start nothing. The account is already saved at this point, so nothing here may fail the request: every Throwable
 * is logged (exception class and account id only, never the number) and the default redirect stays. Outside an
 * HTTP request with a session (CLI, fixtures) the listener does nothing.
 *
 * @internal
 */
final class BankAccountVerificationOnSaveListener
{
    /**
     * Canonical number the account had when the form was opened (null when it had none).
     *
     * @var \WeakMap<BankAccountInterface, string|null>
     */
    private \WeakMap $originalNumbers;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStack $requestStack,
        private readonly VerificationAvailability $availability,
        private readonly VerificationSubjectResolver $resolver,
        private readonly VerificationStarter $starter,
        private readonly LoggerInterface $logger,
    ) {
        $this->originalNumbers = new \WeakMap();
    }

    /**
     * Remembers the stored number before the flush overwrites it.
     */
    public function onPreUpdate(ResourceControllerEvent $event): void
    {
        $account = $this->accountOf($event);
        if (null === $account) {
            return;
        }

        try {
            $original = $this->entityManager->getUnitOfWork()->getOriginalEntityData($account)['number'] ?? null;
            $this->originalNumbers[$account] = \is_string($original) ? self::canonical($original) : null;
        } catch (\Throwable $e) {
            $this->logFailure($e, $account);
        }
    }

    /**
     * A new account always gets the offer.
     */
    public function onPostCreate(ResourceControllerEvent $event): void
    {
        $this->offer($event, true);
    }

    /**
     * An edit gets the offer only when the canonical number changed.
     */
    public function onPostUpdate(ResourceControllerEvent $event): void
    {
        $this->offer($event, false);
    }

    private function offer(ResourceControllerEvent $event, bool $created): void
    {
        $account = $this->accountOf($event);
        $request = $this->requestStack->getMainRequest();
        if (null === $account || null === $request || !$request->hasSession()) {
            return;
        }

        try {
            $channelCode = $account->getChannel()?->getCode();
            $id = $account->getId();
            if (!$created) {
                if (!$this->originalNumbers->offsetExists($account)) {
                    return;
                }
                $original = $this->originalNumbers[$account];
                unset($this->originalNumbers[$account]);
                if ($original === self::canonical((string) $account->getNumber())) {
                    return;
                }
            }
            if (null === $channelCode || null === $id || !$this->availability->shouldOfferOnSave($channelCode)) {
                return;
            }

            $response = $this->starter->start($request, $this->resolver->forRead($id), quiet: true);
            if (null !== $response) {
                $event->setResponse($response);
            }
        } catch (\Throwable $e) {
            $this->logFailure($e, $account);
        }
    }

    private function accountOf(ResourceControllerEvent $event): ?BankAccountInterface
    {
        $subject = $event->getSubject();

        return $subject instanceof BankAccountInterface ? $subject : null;
    }

    private static function canonical(string $number): string
    {
        return WireFormat::polishBankAccount($number) ?? trim($number);
    }

    private function logFailure(\Throwable $e, BankAccountInterface $account): void
    {
        $this->logger->error('Bank account verification could not be offered after the save.', [
            'exception_class' => $e::class,
            'bank_account_id' => $account->getId(),
        ]);
    }
}
