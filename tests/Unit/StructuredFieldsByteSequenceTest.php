<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Http\Signature\StructuredFields;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Byte sequences (RFC 8941 3.3.5) whose characters are all from the base64 alphabet but that are
 * still not valid base64, such as the Signature header of a request with a mangled signature.
 */
final class StructuredFieldsByteSequenceTest extends TestCase
{
    #[DataProvider('invalidBase64')]
    public function testByteSequenceWithInvalidBase64IsRejected(string $header): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid base64 in byte sequence.');
        StructuredFields::parseDictionary($header);
    }

    public static function invalidBase64(): iterable
    {
        yield 'padding in the middle' => ['dir=:ab=c:'];
        yield 'padding first' => ['dir=:=abc:'];
        yield 'too much padding' => ['dir=:Zm9v=:'];
        yield 'single character' => ['dir=:a:'];
    }
}
