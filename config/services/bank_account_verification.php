<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\BeginBankAccountVerification;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\ConfirmBankAccountVerification;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\RemoteAccountBooks;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\SendVerificationCode;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationAvailability;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationFeatureMemory;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerification;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerificationStore;
use Polkurier\SyliusPlugin\Application\Port\LocalBankAccountVerifications;
use Polkurier\SyliusPlugin\Application\Port\TwoFactorChallenges;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineLocalBankAccountVerifications;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Budget\RateLimiterVerificationBudget;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\BankAccountVerificationSubjects;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\ShipmentVerificationSubjects;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\UseCaseVerificationSteps;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationFlowSession;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationNavigator;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationRoutes;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationStarter;
use Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification\VerificationSteps;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ConfirmBankAccountVerificationAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\SendBankAccountVerificationCodeAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShipmentDraftAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShowBankAccountStatementAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ShowBankAccountVerificationCodeAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\StartBankAccountVerificationAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\EventListener\BankAccountVerificationOnSaveListener;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\BankAccountVerificationPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRequestGuard;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/*
 * Payout account verification after a BANK_ACCOUNT_NOT_VERIFIED refusal (ADR-0021 W3): the three admin steps
 * (statement, two-factor code, confirmation). The ports are bound per transport in config/transport/*.php; the
 * trail lives in the attempt table of the submission store.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();
    $simulated = $builder->getParameter('polkurier_sylius.simulated');
    $lockFactory = $builder->getParameter('polkurier_sylius.rate_limit.lock_factory');

    $services->alias(BankAccountVerificationStore::class, 'polkurier_sylius.shipment_submission_store');

    // Local informational "verified" marker of bank accounts (ADR-0022 step 6): written after a successful verification.
    $services->set(DoctrineLocalBankAccountVerifications::class)
        ->args([
            service('polkurier_sylius.connection'),
            service(ClockInterface::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(LocalBankAccountVerifications::class, DoctrineLocalBankAccountVerifications::class);

    // Memory of the Polkurier verification flag per account (ADR-0022 D4): fed by every statement read, read by admin
    // pages that offer the verification without calling the API.
    $services->set(VerificationFeatureMemory::class)
        ->args([
            service($builder->getParameter('polkurier_sylius.carrier_catalog.cache_pool')),
            service(ClockInterface::class),
            param('polkurier_sylius.transport'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->set(VerificationAvailability::class)
        ->args([
            service(ApiProfileProvider::class),
            service(VerificationFeatureMemory::class),
            service(ClockInterface::class),
            param('polkurier_sylius.order_submission.enabled'),
            service(BankAccountVerification::class),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);

    // The Polkurier account book per channel for the status column of the bank account list (ADR-0021 W2): read only
    // while the flag is on, once per channel and request; a failed read pauses further reads (own marker, same pool).
    $services->set(RemoteAccountBooks::class)
        ->args([
            service(VerificationAvailability::class),
            service(BankAccountVerification::class),
            service($builder->getParameter('polkurier_sylius.carrier_catalog.cache_pool')),
            param('polkurier_sylius.transport'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier'])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set('polkurier_sylius.bank_verification.begin', BeginBankAccountVerification::class)
        ->args([
            service(ApiProfileProvider::class),
            service(BankAccountVerification::class),
            service(BankAccountVerificationStore::class),
            service(ClockInterface::class),
            service('logger'),
            $simulated,
            service(VerificationFeatureMemory::class),
            service(LocalBankAccountVerifications::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(BeginBankAccountVerification::class, 'polkurier_sylius.bank_verification.begin');

    // Installation-wide budgets per Polkurier account (codes and PIN attempts, keyed by SubmissionAccountKey), only where
    // a call can reach Polkurier: the mock transport keeps nothing to protect, and its Behat scenarios share one account
    // in a persistent cache. The code budget fails open, the PIN budget fails closed (the use cases decide, SEC-20).
    $budget = static function (string $name, array $windows) use ($services, $lockFactory): string {
        $limiters = [];
        foreach ($windows as $index => [$limit, $interval]) {
            $limiters[] = inline_service(RateLimiterFactory::class)->args([
                ['id' => sprintf('polkurier_sylius_bank_verification_%s_%d', $name, $index), 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => $interval],
                service('polkurier_sylius.checkout.limiter_storage'),
                service($lockFactory),
            ]);
        }
        $id = 'polkurier_sylius.bank_verification.' . $name . '_budget';
        $services->set($id, RateLimiterVerificationBudget::class)
            ->args(['$budget' => $name, '$limiters' => $limiters, '$logger' => service('logger')])
            ->tag('monolog.logger', ['channel' => 'polkurier']);

        return $id;
    };
    $codeBudget = $simulated ? null : service($budget('code', RateLimiterVerificationBudget::CODE_WINDOWS));
    $pinBudget = $simulated ? null : service($budget('pin', RateLimiterVerificationBudget::PIN_WINDOWS));

    $services->set('polkurier_sylius.bank_verification.send_code', SendVerificationCode::class)
        ->args([
            service(ApiProfileProvider::class),
            service(TwoFactorChallenges::class),
            service($lockFactory),
            service(ClockInterface::class),
            service('logger'),
            $simulated,
            $codeBudget,
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(SendVerificationCode::class, 'polkurier_sylius.bank_verification.send_code');

    $services->set('polkurier_sylius.bank_verification.confirm', ConfirmBankAccountVerification::class)
        ->args([
            service(ApiProfileProvider::class),
            service(BankAccountVerification::class),
            service(BankAccountVerificationStore::class),
            service($lockFactory),
            service(ClockInterface::class),
            service('logger'),
            $simulated,
            $pinBudget,
            service(LocalBankAccountVerifications::class),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(ConfirmBankAccountVerification::class, 'polkurier_sylius.bank_verification.confirm');

    // Admin pages: POST steps with CSRF, GET pages that never call the API (ADR-0010, ADR-0013).
    $services->set(UseCaseVerificationSteps::class)
        ->args([
            service(BeginBankAccountVerification::class),
            service(SendVerificationCode::class),
            service(ConfirmBankAccountVerification::class),
        ]);
    $services->alias(VerificationSteps::class, UseCaseVerificationSteps::class);
    $services->set(VerificationFlowSession::class);
    $services->set(BankAccountVerificationPresenter::class)->args([service('translator')]);

    // The same five actions and two pages serve a shipment draft and a local bank account (ADR-0022 D2): one set of
    // services per kind of subject, differing in the resolver and the routes. The shipment set keeps the class names
    // as ids (the shipment routes name the controllers by class); the bank account set uses `<prefix>.bank_account.*`.
    $services->set(ShipmentVerificationSubjects::class)
        ->args([service(ShipmentDraftAccess::class), service(ShipmentDraftProvider::class), service('router')]);
    $services->set('polkurier_sylius.bank_verification.bank_account.resolver', BankAccountVerificationSubjects::class)
        ->args([service('polkurier_sylius.repository.bank_account'), service(AdminRequestGuard::class)]);
    $kinds = [
        'shipment' => [
            'routes' => 'shipment',
            'ids' => [
                'resolver' => ShipmentVerificationSubjects::class,
                'navigator' => VerificationNavigator::class,
                'guard' => VerificationGuard::class,
                'starter' => VerificationStarter::class,
                'pages' => VerificationPageRenderer::class,
                'start' => StartBankAccountVerificationAction::class,
                'send' => SendBankAccountVerificationCodeAction::class,
                'confirm' => ConfirmBankAccountVerificationAction::class,
                'statement' => ShowBankAccountStatementAction::class,
                'code' => ShowBankAccountVerificationCodeAction::class,
            ],
        ],
        'bank_account' => [
            'routes' => 'bankAccount',
            'ids' => [
                'resolver' => 'polkurier_sylius.bank_verification.bank_account.resolver',
                'navigator' => 'polkurier_sylius.bank_verification.bank_account.navigator',
                'guard' => 'polkurier_sylius.bank_verification.bank_account.guard',
                'starter' => 'polkurier_sylius.bank_verification.bank_account.starter',
                'pages' => 'polkurier_sylius.bank_verification.bank_account.pages',
                'start' => 'polkurier_sylius.bank_verification.bank_account.start_action',
                'send' => 'polkurier_sylius.bank_verification.bank_account.send_action',
                'confirm' => 'polkurier_sylius.bank_verification.bank_account.confirm_action',
                'statement' => 'polkurier_sylius.bank_verification.bank_account.statement_action',
                'code' => 'polkurier_sylius.bank_verification.bank_account.code_action',
            ],
        ],
    ];
    foreach ($kinds as $kind) {
        $ids = $kind['ids'];
        $services->set($ids['navigator'], VerificationNavigator::class)
            ->args([service('router'), inline_service(VerificationRoutes::class)->factory([VerificationRoutes::class, $kind['routes']])]);
        $services->set($ids['guard'], VerificationGuard::class)
            ->args([
                service($ids['resolver']),
                service(VerificationFlowSession::class),
                service(BankAccountVerificationPresenter::class),
                service($ids['navigator']),
                // Verifying sends SMS and writes the account book: it follows the same switch as order creation.
                param('polkurier_sylius.order_submission.enabled'),
            ]);
        $services->set($ids['starter'], VerificationStarter::class)
            ->args([
                service($ids['resolver']),
                service($ids['guard']),
                service(VerificationSteps::class),
                service(VerificationFlowSession::class),
                service(BankAccountVerificationPresenter::class),
                service($ids['navigator']),
                service(LiveSessionRelease::class),
            ]);
        $services->set($ids['pages'], VerificationPageRenderer::class)
            ->args([
                service($ids['resolver']),
                service(VerificationFlowSession::class),
                service(ApiProfileProvider::class),
                service(BankAccountVerificationPresenter::class),
                service($ids['navigator']),
                service('twig'),
                service(ClockInterface::class),
                param('polkurier_sylius.transport'),
            ]);

        $steps = [
            service($ids['resolver']),
            service($ids['guard']),
            service(VerificationSteps::class),
            service(VerificationFlowSession::class),
            service(BankAccountVerificationPresenter::class),
            service($ids['navigator']),
            service(LiveSessionRelease::class),
        ];
        $services->set($ids['start'], StartBankAccountVerificationAction::class)
            ->args([service($ids['resolver']), service($ids['starter'])])
            ->tag('controller.service_arguments');
        $services->set($ids['send'], SendBankAccountVerificationCodeAction::class)->args($steps)->tag('controller.service_arguments');
        // The code and the PIN are request fields: the profiler (dev) must not keep them in var/cache/*/profiler.
        $services->set($ids['confirm'], ConfirmBankAccountVerificationAction::class)
            ->args([...$steps, service('security.token_storage'), service('profiler')->nullOnInvalid()])
            ->tag('controller.service_arguments');
        $services->set($ids['statement'], ShowBankAccountStatementAction::class)
            ->args([service($ids['pages'])])
            ->tag('controller.service_arguments');
        $services->set($ids['code'], ShowBankAccountVerificationCodeAction::class)
            ->args([service($ids['pages'])])
            ->tag('controller.service_arguments');
    }

    // After saving a new bank account or a changed number the admin goes straight to the statement (ADR-0022 D1, D6).
    // Priority -10: after ChannelDefaultListener (0), so the default is already switched when the redirect is chosen.
    $services->set(BankAccountVerificationOnSaveListener::class)
        ->args([
            service('polkurier_sylius.entity_manager'),
            service('request_stack'),
            service(VerificationAvailability::class),
            service('polkurier_sylius.bank_verification.bank_account.resolver'),
            service('polkurier_sylius.bank_verification.bank_account.starter'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier'])
        ->tag('kernel.event_listener', ['event' => 'polkurier_sylius.bank_account.pre_update', 'method' => 'onPreUpdate'])
        ->tag('kernel.event_listener', ['event' => 'polkurier_sylius.bank_account.post_create', 'method' => 'onPostCreate', 'priority' => -10])
        ->tag('kernel.event_listener', ['event' => 'polkurier_sylius.bank_account.post_update', 'method' => 'onPostUpdate', 'priority' => -10]);
};
