<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Crypto\JsonCanonicalizer;
use App\Crypto\ListVerifier;
use App\Lists\ListSizeLimiter;
use App\Service\DirectorySettings;
use PHPUnit\Framework\TestCase;

final class ListSizeLimiterTest extends TestCase
{
    public function testAListThatFitsIsNotTouched(): void
    {
        $content = $this->content(10, 1000, 5);
        self::assertSame(['content' => $content, 'shortened' => [], 'omitted' => []], $this->limiter(100_000)->fit($content));
    }

    public function testTheLongestTextsGoFirstWhoeverTheyBelongTo(): void
    {
        $content = $this->content(20, 800, 3);
        // One server uses everything the profile allows.
        $content['entries'][7]['long_description'] = str_repeat('x', 5000);
        $content['entries'][7]['rules'] = array_fill(0, 50, str_repeat('r', 1000));

        $result = $this->limiter(60_000)->fit($content);

        self::assertSame(['s0007.example.org'], $result['shortened'], 'nobody else pays for it');
        self::assertSame([], $result['omitted']);
        self::assertSame([], $result['content']['entries'][7]['rules']);
        self::assertSame($content['entries'][6], $result['content']['entries'][6]);
        self::assertFits(60_000, $result['content']);
    }

    public function testRemovedTextsAreLeftOutTheWayTheFormatAllows(): void
    {
        $result = $this->limiter(100_000)->fit($this->content(60, 2000, 10));

        self::assertSame([], $result['omitted']);
        self::assertNotSame([], $result['shortened']);
        self::assertCount(60, $result['content']['entries']);
        foreach ($result['content']['entries'] as $entry) {
            self::assertArrayHasKey('rules', $entry, 'always a list');
            self::assertNotSame(null, $entry['long_description'] ?? 'left out', 'optional fields are omitted, never null');
        }
        self::assertSame(['min_server_version' => '0.27.0'], $result['content']['static']);
        self::assertFits(100_000, $result['content']);
    }

    public function testWithoutLongTextsTheMostRecentlyListedServersAreLeftOut(): void
    {
        $content = $this->content(400, 0, 0);
        $content['entries'][] = ['kind' => 'atproto_appview', 'url' => 'https://appview.example'];

        $result = $this->limiter(50_000)->fit($content);

        self::assertFits(50_000, $result['content']);
        self::assertNotSame([], $result['omitted']);
        $kept = array_column($result['content']['entries'], 'domain');
        self::assertSame(array_column(\array_slice($content['entries'], 0, \count($kept)), 'domain'), $kept, 'the servers listed first stay');
        self::assertContains('s0399.example.org', $result['omitted']);
        self::assertSame('https://appview.example', $result['content']['entries'][\count($kept)]['url'] ?? null, 'entries that are not servers stay');
        // No more than necessary: one more entry would not fit.
        $size = \strlen(JsonCanonicalizer::canonicalize($result['content']));
        self::assertGreaterThan(intdiv((50_000 - 6144) * 3, 4) - 400, $size);
    }

    public function testTheResultDoesNotDependOnTheOrderOfEqualTexts(): void
    {
        $content = $this->content(60, 2000, 10);
        $limiter = $this->limiter(100_000);
        $expected = $limiter->fit($content)['shortened'];
        $content['entries'] = array_reverse($content['entries']);
        self::assertSame($expected, $limiter->fit($content)['shortened'], 'else the list would be rebuilt every minute');
    }

    public function testTheSettingStaysWithinWhatClientsAccept(): void
    {
        self::assertSame(2_000_000, $this->limiter(null)->maxBytes());
        self::assertSame(ListVerifier::MAX_ENVELOPE_BYTES, $this->limiter(50_000_000)->maxBytes());
        self::assertSame(50_000, $this->limiter(0)->maxBytes());
    }

    /**
     * @param array<string, mixed> $content
     */
    private static function assertFits(int $max, array $content): void
    {
        self::assertLessThanOrEqual(intdiv(($max - 6144) * 3, 4), \strlen(JsonCanonicalizer::canonicalize($content)));
    }

    private function limiter(?int $maxBytes): ListSizeLimiter
    {
        return new ListSizeLimiter(new DirectorySettings('https://d.example.org', 'aloha', '0.27.0', '/tmp', null, null === $maxBytes ? null : (string) json_encode(['list_max_bytes' => $maxBytes])));
    }

    /**
     * @return array{entries: list<array<string, mixed>>, static: array<string, mixed>}
     */
    private function content(int $servers, int $longText, int $rules): array
    {
        $entries = [];
        for ($i = 0; $i < $servers; ++$i) {
            $entry = ['domain' => \sprintf('s%04d.example.org', $i), 'name' => 'Server "'.$i.'"', 'description' => str_repeat('d', 100)];
            if ($longText > 0) {
                $entry['long_description'] = str_repeat('ä', intdiv($longText, 2));
            }
            $entry['rules'] = 0 === $rules ? [] : array_fill(0, $rules, "Be kind.\nAlways.");
            $entry['listed_since'] = (new \DateTimeImmutable('2026-01-01'))->modify("+{$i} days")->format('Y-m-d');
            $entries[] = $entry;
        }

        return ['entries' => $entries, 'static' => ['min_server_version' => '0.27.0']];
    }
}
