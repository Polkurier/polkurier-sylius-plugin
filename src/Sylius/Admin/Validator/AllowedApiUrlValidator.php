<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Validator;

use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Domain\Api\ApiUrl;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http\ApiUrlPolicy;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * Applies the same URL rules as the runtime: ApiUrl for structure, ApiUrlPolicy for host and
 * scheme. Empty values are left to the profile completeness rule.
 *
 * @internal
 */
final class AllowedApiUrlValidator extends ConstraintValidator
{
    public function __construct(
        private readonly ApiUrlPolicy $apiUrlPolicy,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof AllowedApiUrl) {
            throw new UnexpectedTypeException($constraint, AllowedApiUrl::class);
        }
        if (null === $value || '' === $value) {
            return;
        }
        if (!\is_string($value)) {
            throw new UnexpectedValueException($value, 'string');
        }

        $message = match (true) {
            null === ApiUrl::hostOf($value) => $constraint->invalidMessage,
            default => match ($this->apiUrlPolicy->violation($value)) {
                null => null,
                ConfigurationProblem::InsecureScheme => $constraint->insecureSchemeMessage,
                default => $constraint->hostNotAllowedMessage,
            },
        };

        if (null !== $message) {
            $this->context->buildViolation($message)->addViolation();
        }
    }
}
