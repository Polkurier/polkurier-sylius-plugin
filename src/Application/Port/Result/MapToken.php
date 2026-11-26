<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * Token for the Polkurier points map widget, as issued by MapTokenIssuer.
 *
 * The value is kept out of var_dump()/debug output, so an accidental dump or exception context does
 * not print it. `simulated` is true when the mock transport issued it; such a token works on no map host.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class MapToken
{
    /** Upper bound of a token the plugin accepts; the service issues a short HS256 JWT. */
    public const MAX_LENGTH = 4096;

    private const JWT_PATTERN = '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*$/';

    /**
     * @param string $token     compact JWT as issued by the API
     * @param bool   $simulated whether the mock transport issued it
     *
     * @throws \InvalidArgumentException when the value does not have the shape of a compact JWT
     */
    public function __construct(
        #[\SensitiveParameter]
        private readonly string $token,
        public readonly bool $simulated,
    ) {
        if (!self::isWellFormed($token)) {
            throw new \InvalidArgumentException('The map token is not a compact JWT of acceptable length.');
        }
    }

    /** Whether a value has the shape of a compact JWT within MAX_LENGTH; never echoes the value. */
    public static function isWellFormed(#[\SensitiveParameter] string $token): bool
    {
        return strlen($token) <= self::MAX_LENGTH && 1 === preg_match(self::JWT_PATTERN, $token);
    }

    public function getToken(): string
    {
        return $this->token;
    }

    /**
     * @return array{token: string, simulated: bool}
     */
    public function __debugInfo(): array
    {
        return ['token' => '***', 'simulated' => $this->simulated];
    }
}
