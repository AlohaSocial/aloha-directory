<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Command\LoadtestSeedCommand;
use App\Lists\MirrorPusher;
use App\Service\AuditLogger;
use App\Service\DirectorySettings;
use App\Service\SystemStateStore;
use App\Tests\Support\ConsoleCommandTestCase;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:loadtest:seed refuses to run where fake servers could reach real clients, checks its seed and
 * options, and can be run again to top up the fake servers.
 */
final class LoadtestSeedCommandTest extends ConsoleCommandTestCase
{
    private const SEED = 'loadtest-seed-0123456789';
    private const SUFFIX = '.loadtest.directory.test-aloha.social';

    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['LOADTEST_SEED'] = self::SEED;
    }

    protected function tearDown(): void
    {
        unset($_SERVER['LOADTEST_SEED']);
        parent::tearDown();
    }

    public function testSeedingIsRefusedWhenLoadTestingIsDisabled(): void
    {
        $tester = new CommandTester($this->command(enabled: false, mirrorDir: null));

        self::assertSame(2, $tester->execute(['--servers' => 3, '--not-production' => true]));
        self::assertStringContainsString("Load testing is disabled. Set 'loadtest_enabled' => true in config.php, on a staging copy only.", self::flatten($tester->getDisplay()));
        self::assertSame(0, $this->fakeServers());
    }

    public function testSeedingIsRefusedWhileThePublicMirrorIsConfigured(): void
    {
        $tester = new CommandTester($this->command(enabled: true, mirrorDir: $this->scratchDir()));

        self::assertSame(2, $tester->execute(['--servers' => 3, '--not-production' => true]));
        self::assertStringContainsString('The public Git mirror is configured (mirror_repo_dir): fake servers would be published. Disable it on staging.', self::flatten($tester->getDisplay()));
        self::assertSame(0, $this->fakeServers());
    }

    public function testPurgingIsRefusedWhileThePublicMirrorIsConfiguredToo(): void
    {
        $tester = new CommandTester($this->command(enabled: true, mirrorDir: $this->scratchDir()));

        self::assertSame(2, $tester->execute(['--purge' => true, '--not-production' => true]));
        self::assertSame([], $this->auditEntries('loadtest.purged'));
    }

    public function testASeedShorterThanSixteenCharactersIsRefused(): void
    {
        $_SERVER['LOADTEST_SEED'] = 'fifteen-chars-x';

        [$exit, $output] = $this->console('app:loadtest:seed', ['--servers' => 3, '--not-production' => true]);
        self::assertSame(2, $exit);
        self::assertStringContainsString('Set LOADTEST_SEED to a secret of at least 16 characters.', $output);
        self::assertSame(0, $this->fakeServers());
    }

    public function testTheNumberOfServersMustBeBetweenOneAndOneHundredThousand(): void
    {
        foreach ([0, -5, 100_001] as $servers) {
            [$exit, $output] = $this->console('app:loadtest:seed', ['--servers' => $servers, '--not-production' => true]);
            self::assertSame(2, $exit, (string) $servers);
            self::assertStringContainsString('--servers must be between 1 and 100000.', $output);
        }
        self::assertSame(0, $this->fakeServers());
    }

    public function testRunningAgainOnlyAddsTheMissingServers(): void
    {
        // More than one batch of 500: the first batch is written and detached half way.
        [$exit, $output] = $this->console('app:loadtest:seed', ['--servers' => 501, '--not-production' => true]);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Created 501 fake servers (lt00001'.self::SUFFIX.' … lt00501'.self::SUFFIX.').', $output);
        self::assertSame(501, $this->fakeServers());
        $firstKey = $this->server('lt00001'.self::SUFFIX)->publicKey;

        [$exit, $output] = $this->console('app:loadtest:seed', ['--servers' => 503, '--not-production' => true]);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Created 2 fake servers (lt00001'.self::SUFFIX.' … lt00503'.self::SUFFIX.').', $output);
        self::assertStringContainsString('-e SERVERS=503 -e SUFFIX='.self::SUFFIX, $output);
        self::assertSame(503, $this->fakeServers());
        self::assertSame($firstKey, $this->server('lt00001'.self::SUFFIX)->publicKey, 'existing servers are left alone');

        $seeded = $this->auditEntries('loadtest.seeded');
        self::assertSame([501, 2], array_map(static fn ($e): int => $e->details['servers'], $seeded));
        self::assertSame(self::SUFFIX, $seeded[1]->details['suffix']);
    }

    private function command(bool $enabled, ?string $mirrorDir): LoadtestSeedCommand
    {
        $container = static::getContainer();

        return new LoadtestSeedCommand(
            $this->em,
            $container->get(Connection::class),
            $container->get(DirectorySettings::class),
            new MirrorPusher($mirrorDir, $container->get(SystemStateStore::class), new NullLogger()),
            $this->clock,
            $container->get(AuditLogger::class),
            $enabled,
        );
    }

    private function fakeServers(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM server WHERE domain LIKE ?', ['lt%'.self::SUFFIX]);
    }
}
