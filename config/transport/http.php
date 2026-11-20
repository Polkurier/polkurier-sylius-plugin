<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\ConnectionTester;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard\ApiHostGuard;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard\CacheApiHostGuard;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http\ApiUrlPolicy;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http\ProfileClientFactory;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkCallExecutor;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkConnectionTester;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkExceptionMapper;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk\SdkWebserviceFactory;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/*
 * Transport "http": the Polkurier SDK over a dedicated Symfony HttpClient, behind the host
 * allowlist and the shared rate-limit guard. Whether a channel actually sends anything still
 * depends on its own active environment and profile (second opt-in, per channel).
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    // Own client: the application's default http_client options (base URI, headers, proxies) must
    // not leak into API calls; per-profile options are applied by ProfileClientFactory.
    $services->set('polkurier_sylius.http_client')
        ->class(\Symfony\Contracts\HttpClient\HttpClientInterface::class)
        ->factory([HttpClient::class, 'create']);

    $services->set('polkurier_sylius.profile_client_factory', ProfileClientFactory::class)
        ->args([
            service('polkurier_sylius.http_client'),
            param('polkurier_sylius.timeouts.connect'),
            param('polkurier_sylius.timeouts.total'),
        ]);

    $services->set('polkurier_sylius.sdk_webservice_factory', SdkWebserviceFactory::class)
        ->args([service('polkurier_sylius.profile_client_factory')]);

    $services->set('polkurier_sylius.api_url_policy', ApiUrlPolicy::class)
        ->args([
            param('polkurier_sylius.default_urls'),
            param('polkurier_sylius.additional_allowed_hosts'),
            param('polkurier_sylius.allow_insecure_http'),
        ]);

    $services->set('polkurier_sylius.api_guard.budget_storage', CacheStorage::class)
        ->args([service($builder->getParameter('polkurier_sylius.rate_limit.cache_pool'))]);

    $services->set('polkurier_sylius.api_guard.budget', RateLimiterFactory::class)
        ->args([
            [
                'id' => 'polkurier_sylius_api',
                'policy' => 'sliding_window',
                'limit' => param('polkurier_sylius.rate_limit.limit'),
                'interval' => sprintf('%d seconds', $builder->getParameter('polkurier_sylius.rate_limit.interval')),
            ],
            service('polkurier_sylius.api_guard.budget_storage'),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
        ]);

    $services->set('polkurier_sylius.api_guard', CacheApiHostGuard::class)
        ->args([
            service($builder->getParameter('polkurier_sylius.rate_limit.cache_pool')),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service('polkurier_sylius.api_guard.budget'),
            service(ClockInterface::class),
        ]);
    $services->alias(ApiHostGuard::class, 'polkurier_sylius.api_guard');

    $services->set('polkurier_sylius.sdk_exception_mapper', SdkExceptionMapper::class);

    $services->set('polkurier_sylius.sdk_call_executor', SdkCallExecutor::class)
        ->args([
            service('polkurier_sylius.sdk_webservice_factory'),
            service('polkurier_sylius.api_url_policy'),
            service('polkurier_sylius.api_guard'),
            service('polkurier_sylius.sdk_exception_mapper'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set('polkurier_sylius.connection_tester.http', SdkConnectionTester::class)
        ->args([service('polkurier_sylius.sdk_call_executor')]);

    $services->alias(ConnectionTester::class, 'polkurier_sylius.connection_tester.http');
};
