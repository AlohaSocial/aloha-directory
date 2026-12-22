<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * A failed console sign-in while the per-account limit is used up (ConsoleLoginRateLimiter).
 * It replaces the real reason, so a failure never says which part of the sign-in was wrong.
 */
final class AccountThrottledException extends AuthenticationException
{
    public function getMessageKey(): string
    {
        return 'Too many failed sign-ins for this account.';
    }
}
