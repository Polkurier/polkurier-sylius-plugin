<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Security;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Id of the administrator who triggers an admin action, recorded with the operation attempt (ADR-0018).
 *
 * A static helper like ExecutionTimeLimit, so the controllers keep their TokenStorageInterface dependency and
 * no service has to be wired: the actions only need the id, never the user object.
 *
 * @internal
 */
final class AdminActor
{
    private function __construct()
    {
    }

    /**
     * Id of the user of the current security token.
     *
     * @param TokenStorageInterface $tokenStorage token storage of the current request
     *
     * @return int|null the user id, or null without a token, without a user with an id, or with a non-integer id
     */
    public static function idFrom(TokenStorageInterface $tokenStorage): ?int
    {
        $user = $tokenStorage->getToken()?->getUser();
        if (null === $user || !method_exists($user, 'getId')) {
            return null;
        }
        $id = $user->getId();

        return \is_int($id) ? $id : null;
    }
}
