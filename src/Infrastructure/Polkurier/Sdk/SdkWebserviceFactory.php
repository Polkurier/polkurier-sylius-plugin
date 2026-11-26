<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Composer\InstalledVersions;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http\ProfileClientFactory;
use Polkurier\Webservice\Config;
use Polkurier\Webservice\Dto\Request\AuthorizationMessage;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\NullLogger;

/**
 * Creates one SDK facade per API profile.
 *
 * A facade is bound to exactly one profile (URL and credentials) and cached per profile object in
 * a WeakMap, so a long-running worker serving several channels can never send one channel's
 * request with another channel's account. The SDK always gets an explicit URL (its built-in
 * production default is never used), its own logging disabled and a NullLogger: SDK log records
 * contain response texts with personal data, so logging is done by the plugin from sanitized data.
 *
 * @internal
 */
final class SdkWebserviceFactory
{
    public const PLATFORM = 'polkurier-sylius-plugin';

    private const PACKAGE = 'polkurier/sylius-plugin';

    /** @var \WeakMap<ApiProfile, SdkConnection> */
    private \WeakMap $connections;

    public function __construct(
        private readonly ProfileClientFactory $clientFactory,
    ) {
        $this->connections = new \WeakMap();
    }

    public function connect(ApiProfile $profile): SdkConnection
    {
        if (isset($this->connections[$profile])) {
            return $this->connections[$profile];
        }

        $client = $this->clientFactory->create($profile);
        $config = new Config(
            new AuthorizationMessage($profile->getToken(), $profile->getLogin()),
            self::PLATFORM,
            self::pluginVersion(),
            apiUrl: $profile->getApiUrl(),
            apiTimeout: (int) ceil($this->clientFactory->getTotalTimeoutSeconds()),
            sandbox: ApiEnvironment::Sandbox === $profile->getEnvironment(),
            loggingEnabled: false,
        );
        $webservice = new PolkurierWebservice($config, new NullLogger(), clientFactory: new FixedClientFactory($client));

        return $this->connections[$profile] = new SdkConnection($webservice, $client);
    }

    private static function pluginVersion(): string
    {
        try {
            return InstalledVersions::getPrettyVersion(self::PACKAGE) ?? 'unknown';
        } catch (\OutOfBoundsException) {
            return 'unknown';
        }
    }
}
