<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Crypto\JsonCanonicalizer;
use PHPUnit\Framework\TestCase;

/**
 * Inputs beyond the RFC 8785 examples: string escapes, nesting limits and the PHP types accepted.
 */
final class JsonCanonicalizerInputsTest extends TestCase
{
    public function testControlCharactersUseTheShortEscapesOfEcmaScript(): void
    {
        // RFC 8785 3.2.2.2 serialises strings like ECMAScript JSON.stringify():
        // JSON.stringify("\b\t\f\n\r\u000b\u001f\"\\/é") === '"\\b\\t\\f\\n\\r\\u000b\\u001f\\"\\\\/é"'
        self::assertSame(
            '"\\b\\t\\f\\n\\r\\u000b\\u001f\\"\\\\/é"',
            JsonCanonicalizer::canonicalize("\x08\t\x0c\n\r\x0b\x1f\"\\/é"),
        );
    }

    public function testInvalidUtf8InAStringValueIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('String is not valid UTF-8.');
        JsonCanonicalizer::canonicalize(['name' => "caf\xe9"]);
    }

    public function testNestingUpToTheLimitIsAcceptedAndOneLevelMoreIsRejected(): void
    {
        self::assertSame(str_repeat('[', 64).'1'.str_repeat(']', 64), JsonCanonicalizer::canonicalize(self::nested(64)));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('JSON nesting too deep.');
        JsonCanonicalizer::canonicalize(self::nested(65));
    }

    public function testJsonSerializableObjectsAreCanonicalisedAsWhatTheySerialiseTo(): void
    {
        $value = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['z' => 1, 'a' => [true, null]];
            }
        };

        self::assertSame('{"outer":{"a":[true,null],"z":1}}', JsonCanonicalizer::canonicalize(['outer' => $value]));
    }

    public function testOtherObjectsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported type: DateTimeImmutable');
        JsonCanonicalizer::canonicalize(['at' => new \DateTimeImmutable()]);
    }

    /**
     * @return list<mixed> the number 1 inside $levels nested lists
     */
    private static function nested(int $levels): array
    {
        $value = 1;
        for ($i = 0; $i < $levels; ++$i) {
            $value = [$value];
        }

        return $value;
    }
}
