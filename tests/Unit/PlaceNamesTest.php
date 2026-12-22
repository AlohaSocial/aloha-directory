<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Twig\PlaceNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlaceNamesTest extends TestCase
{
    #[DataProvider('languages')]
    public function testLanguagesHaveNames(string $tag, string $name): void
    {
        self::assertSame($name, PlaceNames::language($tag));
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function languages(): iterable
    {
        yield ['de', 'German'];
        yield ['ckb', 'Central Kurdish'];
        yield ['pt-BR', 'Brazilian Portuguese'];
        yield ['de-LI', 'German (Liechtenstein)'];
        yield ['zh-Hant', 'Traditional Chinese'];
        yield ['sr-Cyrl', 'Serbian (Cyrl)'];
        yield ['qqx', 'qqx'];
    }

    public function testCountriesHaveNames(): void
    {
        self::assertSame('Germany', PlaceNames::country('DE'));
        self::assertSame('XX', PlaceNames::country('XX'));
    }
}
