<?php

declare(strict_types=1);

namespace App\Validation;

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;

/**
 * The one rule for e-mail addresses that the directory accepts and later writes to.
 *
 * PHP's filter also accepts forms that the mailer refuses with an exception, such as a."b".c@example.org.
 * An address accepted here must be one the mailer can send to, so it has to pass both. Quoted local
 * parts are refused altogether: no real contact uses them, and they are where header and command
 * injection hides.
 */
final class EmailAddress
{
    public const MAX_LENGTH = 254;

    public static function isValid(string $address): bool
    {
        if (\strlen($address) > self::MAX_LENGTH
            || false === filter_var($address, \FILTER_VALIDATE_EMAIL)
            || 1 !== preg_match('/\A[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9.-]+\z/', $address)) {
            return false;
        }
        try {
            new Address($address);
        } catch (MimeException) {
            return false;
        }

        return true;
    }
}
