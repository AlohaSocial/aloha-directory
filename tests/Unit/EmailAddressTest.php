<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Validation\EmailAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

final class EmailAddressTest extends TestCase
{
    #[DataProvider('accepted')]
    public function testOrdinaryAddressesAreAcceptedAndTheMailerTakesThem(string $address): void
    {
        self::assertTrue(EmailAddress::isValid($address));
        self::assertSame($address, (new Email())->to($address)->getTo()[0]->getAddress());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function accepted(): iterable
    {
        yield 'plain' => ['admin@social.example.org'];
        yield 'tag and dots' => ['first.last+directory@example.org'];
        yield 'symbols' => ["o'neil_{x}=1@example.org"];
        yield 'internationalised domain as punycode' => ['kontakt@xn--mnchen-3ya.example'];
    }

    #[DataProvider('refused')]
    public function testAddressesTheMailerCouldNotSendToAreRefused(string $address): void
    {
        self::assertFalse(EmailAddress::isValid($address));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        // PHP's own filter accepts this one; Symfony's mailer throws an exception for it.
        yield 'quoted atom inside the local part' => ['a."b".c@example.org'];
        yield 'quoted local part' => ['"a b"@example.org'];
        yield 'second address in angle brackets' => ['"<x@evil.example>"@example.org'];
        yield 'line break' => ["admin@example.org\nBcc: x@evil.example"];
        yield 'trailing line break' => ["admin@example.org\n"];
        yield 'address literal' => ['admin@[127.0.0.1]'];
        yield 'no domain' => ['admin'];
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('a', 60).'@'.str_repeat(str_repeat('b', 60).'.', 4).'org'];
    }
}
