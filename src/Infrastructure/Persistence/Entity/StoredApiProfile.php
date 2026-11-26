<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

/**
 * Stored connection data of one environment (sandbox or production) of a channel.
 *
 * Doctrine embeddable of ChannelSettings: the URL and login are kept as entered, the token only
 * as ciphertext produced by the TokenCipher port. Every field may be empty while the merchant is
 * still filling the form; DoctrineApiProfileProvider turns a complete profile into the domain
 * ApiProfile (decrypting the token) and treats an incomplete one as a missing profile.
 *
 * @internal
 */
class StoredApiProfile
{
    private ?string $apiUrl = null;

    private ?string $login = null;

    private ?string $encryptedToken = null;

    public function getApiUrl(): ?string
    {
        return $this->apiUrl;
    }

    public function setApiUrl(?string $apiUrl): void
    {
        $this->apiUrl = self::normalize($apiUrl);
    }

    public function getLogin(): ?string
    {
        return $this->login;
    }

    public function setLogin(?string $login): void
    {
        $this->login = self::normalize($login);
    }

    /** Ciphertext of the token; the plain token never reaches this object. */
    public function getEncryptedToken(): ?string
    {
        return $this->encryptedToken;
    }

    /**
     * Replaces the stored token ciphertext; null removes the token.
     *
     * @param string|null $encryptedToken output of TokenCipher::encrypt(), never a plain token
     */
    public function setEncryptedToken(?string $encryptedToken): void
    {
        $this->encryptedToken = self::normalize($encryptedToken);
    }

    public function hasToken(): bool
    {
        return null !== $this->encryptedToken;
    }

    /** True when URL, login and token are all present, i.e. the profile can be used for API calls. */
    public function isComplete(): bool
    {
        return null !== $this->apiUrl && null !== $this->login && null !== $this->encryptedToken;
    }

    private static function normalize(?string $value): ?string
    {
        $value = null === $value ? null : trim($value);

        return '' === $value ? null : $value;
    }
}
