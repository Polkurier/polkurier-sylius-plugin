<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\DependencyInjection;

use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard\CacheApiHostGuard;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Installation-wide configuration of the plugin (`polkurier_sylius` in the application config).
 *
 * Only transport-level settings live here: which transport answers (mock by default, so a fresh
 * installation never contacts Polkurier), timeouts, the local request budget, the stores shared by
 * the rate-limit guard and the API hosts the plugin may talk to. Per-channel accounts (login, token,
 * active environment) are merchant data kept in the database, not in this tree.
 */
final class Configuration implements ConfigurationInterface
{
    public const TRANSPORT_MOCK = 'mock';

    public const TRANSPORT_HTTP = 'http';

    public const DEFAULT_SANDBOX_URL = 'https://api-sandbox.polkurier.pl';

    public const DEFAULT_PRODUCTION_URL = 'https://api.polkurier.pl';

    private const HOST_PATTERN = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/';

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('polkurier_sylius');
        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['timeouts']['connect'] > $config['timeouts']['total'])
                ->thenInvalid('polkurier_sylius.timeouts.connect must not exceed timeouts.total.')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => !$config['allow_insecure_http'] && self::hasInsecureUrl($config['default_urls']))
                ->thenInvalid('polkurier_sylius.default_urls must use https:// unless allow_insecure_http is enabled.')
            ->end()
            ->children()
                ->enumNode('transport')
                    ->info('"mock" answers locally without network traffic; "http" talks to the real Polkurier API.')
                    ->values([self::TRANSPORT_MOCK, self::TRANSPORT_HTTP])
                    ->defaultValue(self::TRANSPORT_MOCK)
                ->end()
                ->arrayNode('timeouts')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->floatNode('connect')->info('Seconds to establish the connection.')->min(0.1)->max(30)->defaultValue(5.0)->end()
                        ->floatNode('total')
                            ->info(sprintf('Seconds for the whole request; must stay below the %d s probe lease of the rate-limit guard.', CacheApiHostGuard::PROBE_LEASE_SECONDS))
                            ->min(1)->max(CacheApiHostGuard::PROBE_LEASE_SECONDS - 5)->defaultValue(30.0)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('rate_limit')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('limit')->info('Requests per host allowed by the local budget within one interval.')->min(1)->max(500)->defaultValue(250)->end()
                        ->integerNode('interval')->info('Length of the sliding window in seconds.')->min(1)->max(3600)->defaultValue(60)->end()
                        ->scalarNode('cache_pool')
                            ->info('PSR-6 pool holding the guard state; use a pool shared by all application servers.')
                            ->cannotBeEmpty()->defaultValue('cache.app')
                        ->end()
                        ->scalarNode('lock_factory')
                            ->info('Symfony LockFactory service guarding the state; its store must be shared by all application servers.')
                            ->cannotBeEmpty()->defaultValue('lock.factory')
                        ->end()
                    ->end()
                ->end()
                ->append($this->defaultUrlsNode())
                ->arrayNode('additional_allowed_hosts')
                    ->info('Extra API host names (no scheme, no port) a channel profile may point to, e.g. a staging server.')
                    ->scalarPrototype()
                        ->beforeNormalization()->ifString()->then(static fn (string $host): string => strtolower(trim($host)))->end()
                        ->validate()
                            ->ifTrue(static fn (mixed $host): bool => !is_string($host) || 1 !== preg_match(self::HOST_PATTERN, $host))
                            ->thenInvalid('%s is not a valid host name (expected e.g. "api.example.com", without scheme or port).')
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('allow_insecure_http')
                    ->info('Allows http:// API URLs. Only for a local development server; never in production.')
                    ->defaultFalse()
                ->end()
            ->end()
        ;

        return $treeBuilder;
    }

    private function defaultUrlsNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('default_urls'))->getRootNode();
        $node
            ->info('API URL proposed for a new channel profile per environment; their hosts are always allowed.')
            ->addDefaultsIfNotSet()
            ->children()
                ->scalarNode('sandbox')->cannotBeEmpty()->defaultValue(self::DEFAULT_SANDBOX_URL)
                    ->validate()->ifTrue(static fn (mixed $url): bool => !self::isApiUrl($url))->thenInvalid('%s is not an absolute http(s) URL without credentials, query or fragment.')->end()
                ->end()
                ->scalarNode('production')->cannotBeEmpty()->defaultValue(self::DEFAULT_PRODUCTION_URL)
                    ->validate()->ifTrue(static fn (mixed $url): bool => !self::isApiUrl($url))->thenInvalid('%s is not an absolute http(s) URL without credentials, query or fragment.')->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    private static function isApiUrl(mixed $url): bool
    {
        if (!is_string($url)) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts) &&
            in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) &&
            '' !== ($parts['host'] ?? '') &&
            !isset($parts['user']) &&
            !isset($parts['query']) &&
            !isset($parts['fragment']);
    }

    /**
     * @param array<string, string> $urls
     */
    private static function hasInsecureUrl(array $urls): bool
    {
        foreach ($urls as $url) {
            if (!str_starts_with(strtolower($url), 'https://')) {
                return true;
            }
        }

        return false;
    }
}
