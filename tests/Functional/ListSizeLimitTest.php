<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Curation\CurationService;
use App\Lists\ListBuilder;
use App\Monitoring\Metrics;
use App\Service\SystemStateStore;
use App\Tests\Support\ConsoleCommandTestCase;
use App\Tests\Support\Fixtures;

/**
 * A list that reaches its maximum size gets shorter; it never stops being published, because then
 * a paused server could not leave it either.
 */
final class ListSizeLimitTest extends ConsoleCommandTestCase
{
    private const MAX = 50_000;

    protected function setUp(): void
    {
        $_SERVER['DIRECTORY_THRESHOLDS'] = $_ENV['DIRECTORY_THRESHOLDS'] = (string) json_encode(['list_max_bytes' => self::MAX, 'list_change_guard_min' => 1000]);
        parent::setUp();
        $this->installKeySet();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $_SERVER['DIRECTORY_THRESHOLDS'] = $_ENV['DIRECTORY_THRESHOLDS'] = '[]';
    }

    public function testOneServerWithVeryLongTextsDoesNotStopPublication(): void
    {
        $wordy = $this->enrolServer('wordy.example.org');
        $this->listServer($wordy);
        $this->listServer($this->enrolServer('social.example.org'));
        $this->tick();
        self::assertStringNotContainsString('bytes', implode("\n", $this->metrics()->alarms()));

        // Descriptions are a live group: this goes into the list without a review.
        $profile = Fixtures::profile('wordy.example.org');
        $profile['identity']['long_description'] = str_repeat('Lorem "ipsum" ', 350);
        $profile['terms']['rules'] = array_fill(0, 50, str_repeat('No spam. ', 110));
        $this->api('PUT', '/api/v1/servers/wordy.example.org/profile', $profile, $wordy);
        $curation = static::getContainer()->get(CurationService::class);
        $curation->approveProfileChanges($this->curator('alice@nextcloud.test'), $this->server('wordy.example.org'), (string) $this->server('wordy.example.org')->pendingProfileFingerprint());
        $this->tick();

        $entries = array_column($this->publishedList('servers')['entries'], null, 'domain');
        self::assertSame([], $entries['wordy.example.org']['rules']);
        self::assertSame(Fixtures::profile()['terms']['rules'], $entries['social.example.org']['rules'], 'other servers keep theirs');
        self::assertLessThanOrEqual(self::MAX, $this->fileSize());

        // The website still has the whole text.
        $page = (string) file_get_contents($this->outputDir().'/servers/wordy.example.org/index.html');
        self::assertSame(50, substr_count($page, trim(str_repeat('No spam. ', 110))));

        // The published hash is stable: nothing is rebuilt while nothing changes.
        self::assertSame([], $this->tick()['builds']);

        $curation = static::getContainer()->get(CurationService::class);
        $curation->pause($this->curator('alice@nextcloud.test'), $this->server('wordy.example.org'), 'Please shorten this.');
        $this->tick();
        self::assertSame(['social.example.org'], array_column($this->publishedList('servers')['entries'], 'domain'), 'removals always get through');
    }

    public function testFarTooManyServersAreStillPublishedAndTheCuratorsAreTold(): void
    {
        $this->listServer($this->enrolServer('social.example.org'));
        putenv('LOADTEST_SEED=0123456789abcdef0123');
        try {
            [$status] = $this->console('app:loadtest:seed', ['--servers' => 150, '--not-production' => true]);
        } finally {
            putenv('LOADTEST_SEED');
        }
        self::assertSame(0, $status);
        $this->tick();

        $published = \count($this->publishedList('servers')['entries']);
        self::assertGreaterThan(10, $published);
        self::assertLessThan(151, $published);
        self::assertLessThanOrEqual(self::MAX, $this->fileSize());
        $size = json_decode((string) static::getContainer()->get(SystemStateStore::class)->get(SystemStateStore::LIST_SIZE_PREFIX.'servers')?->value, true);
        self::assertSame(151 - $published, $size['omitted']);
        self::assertSame($this->fileSize(), $size['bytes']);

        $alarms = implode("\n", $this->metrics()->alarms());
        self::assertStringContainsString(\sprintf('servers.json is full: %d listed servers are left out.', 151 - $published), $alarms);
        self::assertStringContainsString(\sprintf('aloha_directory_list_entries_reduced{list="servers",how="omitted"} %d', 151 - $published), $this->metrics()->prometheus());
        $subjects = array_map(static fn ($m): string => $m->getSubject(), self::getMailerMessages());
        self::assertCount(2, array_filter($subjects, static fn (string $s): bool => str_contains($s, 'servers.json is full')), 'one mail per curator');

        // Not again with every build.
        $this->clock->sleep(60);
        static::getContainer()->get(ListBuilder::class)->buildDue(true);
        $subjects = array_map(static fn ($m): string => $m->getSubject(), self::getMailerMessages());
        self::assertCount(2, array_filter($subjects, static fn (string $s): bool => str_contains($s, 'servers.json is full')));
    }

    public function testTheAlarmComesBeforeAnythingIsLeftOut(): void
    {
        $fake = $this->enrolServer('social.example.org');
        $this->listServer($fake);
        $this->tick();
        $state = static::getContainer()->get(SystemStateStore::class);
        $state->set(SystemStateStore::LIST_SIZE_PREFIX.'servers', (string) json_encode(['bytes' => 37_501, 'shortened' => 0, 'omitted' => 0]));
        $this->em->flush();
        self::assertStringContainsString('servers.json has 37501 of at most 50000 bytes (docs/lists.md', implode("\n", $this->metrics()->alarms()));

        $state->set(SystemStateStore::LIST_SIZE_PREFIX.'servers', (string) json_encode(['bytes' => 37_500, 'shortened' => 0, 'omitted' => 0]));
        $this->em->flush();
        self::assertStringNotContainsString('of at most', implode("\n", $this->metrics()->alarms()));
    }

    private function metrics(): Metrics
    {
        return static::getContainer()->get(Metrics::class);
    }

    private function fileSize(): int
    {
        clearstatcache();

        return (int) filesize($this->outputDir().'/lists/v1/servers.json');
    }
}
