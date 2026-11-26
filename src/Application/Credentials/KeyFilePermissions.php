<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Credentials;

/**
 * Detects an encryption key file that group or others can access.
 *
 * Shared by the diagnostics check of the configured key and by the key rotation command for the new key, so both
 * apply the same rule: anyone who can read a key file can decrypt a database dump. Reads only the permission bits,
 * never the file content.
 *
 * @internal
 */
final class KeyFilePermissions
{
    /**
     * The permission bits of a key file when group or others have any access to it.
     *
     * @param string $path key file path
     *
     * @return int|null the mode (for example 0640) when `group` or `other` bits are set; null when the file is private
     *                  to its owner or its mode cannot be read
     */
    public static function exposedMode(string $path): ?int
    {
        $permissions = @fileperms($path);

        return false !== $permissions && 0 !== ($permissions & 0o077) ? $permissions & 0o777 : null;
    }
}
