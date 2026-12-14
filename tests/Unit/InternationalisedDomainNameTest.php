<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Net\DomainName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Non-ASCII domains go through UTS #46 with the strict IDNA 2008 checks (STD3, Bidi, ContextJ):
 * names that browsers would refuse or show differently are not accepted.
 */
final class InternationalisedDomainNameTest extends TestCase
{
    #[DataProvider('invalidIdns')]
    public function testInvalidInternationalisedDomainsAreRejected(string $domain): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid internationalised domain.');
        DomainName::normalize($domain);
    }

    public static function invalidIdns(): iterable
    {
        yield 'zero-width joiner outside its allowed context' => ["a\u{200D}b.example.org"];
        yield 'Hebrew letter followed by Latin (Bidi rule)' => ["\u{05D0}a.example.org"];
        yield 'label starting with a combining mark' => ["\u{0301}a.example.org"];
        yield 'fullwidth solidus (STD3)' => ["exa\u{FF0F}mple.org"];
        yield 'no-break space' => ["a\u{00A0}b.example.org"];
    }

    public function testValidInternationalisedDomainsBecomePunycode(): void
    {
        self::assertSame('xn--mnchen-3ya.de', DomainName::normalize("M\u{00DC}NCHEN\u{3002}de"));
        self::assertSame('xn--fa-hia.de', DomainName::normalize("fa\u{00DF}.de"), 'nontransitional: ß stays ß');
    }
}
