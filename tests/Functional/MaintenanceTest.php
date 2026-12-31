<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ListBuild;
use App\Lists\KeySetService;
use App\Monitoring\Metrics;
use App\Service\Maintenance;
use App\Service\SystemStateStore;
use App\Tests\Support\ConsoleCommandTestCase;
use App\Tests\Support\Fixtures;
use App\Tests\Support\TestKeys;

/**
 * The daily job: independent steps, and the tables that would otherwise only grow.
 */
final class MaintenanceTest extends ConsoleCommandTestCase
{
    public function testAFailingStepDoesNotStopTheOthers(): void
    {
        $this->installKeySet();
        $this->em->getConnection()->executeStatement('DROP TABLE curator_invite');

        [$exit, $output] = $this->console('app:maintenance', verbose: true);

        self::assertSame(1, $exit, 'cron and systemd see the failure');
        self::assertOutputContains('Failed: invites_purged.', $output);
        self::assertStringNotContainsString('invites_purged ', $output);
        self::assertStringContainsString('fairness_hhi_permille ', $output, 'a later step');
        $runs = $this->auditEntries('maintenance.run');
        self::assertCount(1, $runs);
        self::assertSame(['invites_purged'], $runs[0]->details['failed_steps']);
        self::assertFileExists($this->outputDir().'/transparency/audit/'.$this->clock->now()->format('Y-m-d').'.json');
        self::assertNotNull($this->systemState(SystemStateStore::AUDIT_VERIFICATION), 'the audit chain is still verified');
        self::assertFileExists($this->outputDir().'/index.html', 'the website is still rendered');
        self::assertNull($this->systemState(SystemStateStore::LAST_MAINTENANCE), 'an incomplete run does not count');
        self::assertStringContainsString('The daily job (app:maintenance) has not completed', $this->alarms());
    }

    public function testACompleteRunClearsTheAlarmUntilTheJobStops(): void
    {
        $this->installKeySet();
        self::assertStringContainsString('The daily job (app:maintenance)', $this->alarms());
        self::assertSame([0, ''], $this->console('app:maintenance'));
        self::assertStringNotContainsString('The daily job (app:maintenance)', $this->alarms());
        $this->clock->sleep(2 * 86400 + 1);
        self::assertStringContainsString('The daily job (app:maintenance)', $this->alarms());
    }

    public function testExpiredRateLimitsAndSessionsAreDeleted(): void
    {
        $db = $this->em->getConnection();
        $db->executeStatement('CREATE TABLE cache_items (item_id VARCHAR(255) PRIMARY KEY, item_data BLOB, item_lifetime INTEGER DEFAULT NULL, item_time INTEGER NOT NULL)');
        $db->executeStatement('CREATE TABLE sessions (sess_id VARCHAR(128) PRIMARY KEY, sess_data BLOB, sess_lifetime INTEGER NOT NULL, sess_time INTEGER NOT NULL)');
        try {
            $now = $this->clock->now()->getTimestamp();
            foreach (['expired' => [3600, $now - 3601], 'current' => [3600, $now - 3500], 'permanent' => [null, $now - 999999]] as $id => [$lifetime, $time]) {
                $db->insert('cache_items', ['item_id' => $id, 'item_data' => '', 'item_lifetime' => $lifetime, 'item_time' => $time]);
            }
            $db->insert('sessions', ['sess_id' => 'old', 'sess_data' => '', 'sess_lifetime' => $now - 1, 'sess_time' => $now - 86401]);
            $db->insert('sessions', ['sess_id' => 'live', 'sess_data' => '', 'sess_lifetime' => $now + 60, 'sess_time' => $now - 86340]);

            $result = $this->maintenance()->run();

            self::assertSame(1, $result['rate_limits_purged']);
            self::assertSame(1, $result['sessions_purged']);
            self::assertSame(['current', 'permanent'], $db->fetchFirstColumn('SELECT item_id FROM cache_items ORDER BY item_id'));
            self::assertSame(['live'], $db->fetchFirstColumn('SELECT sess_id FROM sessions'));
        } finally {
            $db->executeStatement('DROP TABLE cache_items');
            $db->executeStatement('DROP TABLE sessions');
        }
    }

    public function testListBuildsAreThinnedOutToOnePerDayAndKeySetsStay(): void
    {
        $this->clock->modify('2026-12-22 12:00:00');
        $serial = 0;
        $add = function (string $list, string $at) use (&$serial): void {
            $issued = new \DateTimeImmutable($at);
            $this->em->persist(new ListBuild($list, (string) ++$serial, $issued, $issued->modify('+30 days'), str_repeat('0', 64), str_repeat('0', 64), 0, '{}', $at, [], 'change'));
            $this->em->flush();
        };
        $add('keys', '2014-01-01 08:00');       // verifies old audit heads: always kept
        $add('keys', '2014-01-01 09:00');
        $add('servers', '2015-05-05 10:00');    // older than ten years
        $add('servers', '2026-11-01 08:00');    // not the last one of its day
        $add('search', '2026-11-01 07:00');     // the last search list of that day
        $add('servers', '2026-11-01 20:00');
        $add('servers', '2026-12-08 00:00');    // the 14 days: everything stays
        $add('servers', '2026-12-08 00:01');

        self::assertSame(2, $this->maintenance()->run()['list_builds_purged']);
        self::assertSame(
            ['2014-01-01 08:00', '2014-01-01 09:00', '2026-11-01 07:00', '2026-11-01 20:00', '2026-12-08 00:00', '2026-12-08 00:01'],
            $this->em->getConnection()->fetchFirstColumn('SELECT envelope FROM list_build ORDER BY envelope'),
        );
        self::assertSame(0, $this->maintenance()->run()['list_builds_purged'], 'nothing more on the next day');
    }

    public function testTheLatestBuildOfAListStaysHoweverOldItIs(): void
    {
        $issued = $this->clock->now()->modify('-20 years');
        $this->em->persist(new ListBuild('servers', '1', $issued, $issued, str_repeat('0', 64), str_repeat('0', 64), 0, '{}', '', [], 'change'));
        $this->em->flush();
        self::assertSame(0, $this->maintenance()->run()['list_builds_purged']);
    }

    public function testKeySetExpiryIsAnnouncedInTime(): void
    {
        self::assertStringNotContainsString('keys_expire_in_seconds', $this->metrics()->prometheus(), 'no key set yet');
        $this->installKeySet(); // valid for 365 days
        self::assertStringNotContainsString('keys.json', $this->alarms());
        self::assertStringContainsString("aloha_directory_keys_expire_in_seconds 31536000\n", $this->metrics()->prometheus());
        $this->clock->sleep((365 - 45) * 86400);
        self::assertStringNotContainsString('keys.json', $this->alarms());
        $this->clock->sleep(1);
        self::assertStringContainsString('keys.json or its last list key expires in 44 days.', $this->alarms());
        $this->clock->sleep(45 * 86400);
        self::assertStringContainsString('keys.json or its last list key has expired', $this->alarms());
    }

    public function testTheEndOfTheLastListKeyCountsWhenItIsEarlier(): void
    {
        $now = $this->clock->now();
        $key = ['public_key' => TestKeys::encode(TestKeys::list()[1])];
        $json = KeySetService::sign([
            ['kid' => 'old'] + $key + ['status' => 'revoked'],
            ['kid' => 'a'] + $key + ['status' => 'active', 'not_after' => $now->modify('+10 days')->format(\DATE_ATOM)],
            ['kid' => 'b'] + $key + ['status' => 'active', 'not_after' => $now->modify('+20 days')->format(\DATE_ATOM)],
        ], 1, TestKeys::ROOT_KID, TestKeys::root()[0], $now, 365);
        static::getContainer()->get(KeySetService::class)->install($json);
        self::assertStringContainsString('last list key expires in 20 days.', $this->alarms());
    }

    public function testAKeySetWithoutAnActiveListKeyRaisesTheAlarm(): void
    {
        $json = KeySetService::sign([['kid' => 'old', 'public_key' => TestKeys::encode(TestKeys::list()[1]), 'status' => 'revoked']], 1, TestKeys::ROOT_KID, TestKeys::root()[0], $this->clock->now(), 365);
        static::getContainer()->get(KeySetService::class)->install($json);
        self::assertStringContainsString('every list key is revoked', $this->alarms());
    }

    public function testAServerCanOnlyChangeItsProfileSoOftenADay(): void
    {
        $fake = $this->enrolServer('a.example.org'); // sends the first profile
        $put = fn (string $name, int $expected): array => $this->api('PUT', '/api/v1/servers/a.example.org/profile', self::renamed(Fixtures::profile('a.example.org'), $name), $fake, $expected);
        for ($i = 2; $i <= 50; ++$i) {
            $put('Name '.$i, 200);
        }
        $entries = \count($this->auditEntries('server.profile_updated'));
        self::assertSame('rate_limited', $put('Name 51', 429)['error']);
        $this->em->clear();
        self::assertSame('Name 50', $this->server('a.example.org')->profile['identity']['name'] ?? null);
        self::assertCount($entries, $this->auditEntries('server.profile_updated'));
        $put('Name 50', 200); // the same profile again, as after a lost answer
    }

    /**
     * @param array<string, mixed> $profile
     *
     * @return array<string, mixed>
     */
    private static function renamed(array $profile, string $name): array
    {
        $profile['identity']['name'] = $name;

        return $profile;
    }

    private function maintenance(): Maintenance
    {
        return static::getContainer()->get(Maintenance::class);
    }

    private function metrics(): Metrics
    {
        return static::getContainer()->get(Metrics::class);
    }

    private function alarms(): string
    {
        return implode("\n", $this->metrics()->alarms());
    }
}
