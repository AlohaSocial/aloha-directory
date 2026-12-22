<?php

declare(strict_types=1);

namespace App\Twig;

use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Languages;
use Twig\Attribute\AsTwigFilter;

/**
 * English names for the language tags and country codes in the lists. The names are for people; the
 * lists themselves keep the codes. A code without a name is shown as it is.
 */
final class PlaceNames
{
    #[AsTwigFilter('language_name')]
    public static function language(string $tag): string
    {
        $parts = explode('-', $tag);
        $language = strtolower($parts[0]);
        $rest = implode('-', \array_slice($parts, 1));
        $isCountry = 2 === \strlen($rest);
        if (!Languages::exists($language)) {
            return $tag;
        }
        $name = Languages::getName($language, 'en');
        if ('' === $rest) {
            return $name;
        }
        // Some forms have a name of their own, such as "Brazilian Portuguese". For the others, Intl
        // answers with the name of the language alone.
        $own = Languages::getName($language.'_'.($isCountry ? strtoupper($rest) : ucfirst(strtolower($rest))), 'en');

        return $own !== $name ? $own : $name.' ('.($isCountry ? self::country(strtoupper($rest)) : $rest).')';
    }

    #[AsTwigFilter('country_name')]
    public static function country(string $code): string
    {
        return Countries::exists($code) ? Countries::getName($code, 'en') : $code;
    }
}
