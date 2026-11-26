<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Polkurier API URL entered in the admin panel must be structurally valid (ApiUrl) and allowed
 * by the deployment's ApiUrlPolicy (host allowlist, https unless plain http is enabled).
 *
 * Checked when the URL is saved, under every transport, so a stored URL can never become an SSRF
 * target after the installation switches from the mock to the http transport.
 *
 * @internal
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class AllowedApiUrl extends Constraint
{
    public string $invalidMessage = 'polkurier_sylius.api_url.invalid';

    public string $hostNotAllowedMessage = 'polkurier_sylius.api_url.host_not_allowed';

    public string $insecureSchemeMessage = 'polkurier_sylius.api_url.insecure_scheme';

    public function validatedBy(): string
    {
        return AllowedApiUrlValidator::class;
    }
}
