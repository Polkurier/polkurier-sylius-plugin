<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api\Exception;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;

/**
 * The plugin refused the call locally because its configuration does not allow it: no profile
 * for the environment, a URL outside the allowlist, plain http, or an unavailable rate-limit store.
 * Nothing is ever sent.
 *
 * @internal
 */
final class ConfigurationException extends PolkurierApiException
{
    public function __construct(
        ?ApiOperation $operation,
        string $correlationId,
        private readonly ConfigurationProblem $problem,
    ) {
        parent::__construct($operation, false, $correlationId);
    }

    public function getCategory(): ApiErrorCategory
    {
        return ApiErrorCategory::Configuration;
    }

    public function getProblem(): ConfigurationProblem
    {
        return $this->problem;
    }

    protected function describeDetails(): array
    {
        return ['problem ' . $this->problem->value];
    }
}
