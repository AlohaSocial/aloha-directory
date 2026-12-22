<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Audit\AuditChain;
use App\Lists\KeySetService;
use App\Service\Maintenance;
use App\Tests\Support\ConsoleCommandTestCase;
use App\Tests\Support\TestKeys;
use Symfony\Component\Filesystem\Filesystem;

/**
 * docs/operations.md promises that the output directory can be written again from the database:
 * without the offline root key, and with everything the lists refer to.
 */
final class OutputRecoveryTest extends ConsoleCommandTestCase
{
    public function testALostOutputDirectoryIsWrittenAgainByTheMinuteJob(): void
    {
        $this->publishEverything();
        $before = $this->files();
        $logo = $this->server('social.example.org')->logoHash;
        self::assertContains('media/'.$logo.'.webp', $before);
        $day = $this->clock->now()->format('Y-m-d');
        self::assertContains('transparency/audit/'.$day.'.json', $before);
        $keys = file_get_contents($this->outputDir().'/lists/v1/keys.json');
        $head = file_get_contents($this->outputDir().'/transparency/audit/'.$day.'.json');

        (new Filesystem())->remove($this->outputDir());
        $this->clock->sleep(60);
        self::assertSame(0, $this->console('app:tick')[0]);
        $this->runJobs(); // the images come from the servers again

        self::assertSame($before, $this->files());
        self::assertSame($keys, file_get_contents($this->outputDir().'/lists/v1/keys.json'));
        self::assertSame($head, file_get_contents($this->outputDir().'/transparency/audit/'.$day.'.json'));
        self::assertSame($head, file_get_contents($this->outputDir().'/transparency/audit/latest.json'));
        self::assertSame('sha256:'.$logo, $this->publishedList('servers')['entries'][0]['logo']);
        self::assertTrue(static::getContainer()->get(AuditChain::class)->verify()['ok']);
    }

    public function testSingleMissingFilesComeBackWithForceOrOvernight(): void
    {
        $this->publishEverything();
        $image = $this->outputDir().'/media/'.$this->server('social.example.org')->logoHash.'.webp';
        $head = $this->outputDir().'/transparency/audit/'.$this->clock->now()->format('Y-m-d').'.json';

        unlink($image);
        unlink($head);
        $this->clock->sleep(60);
        $this->tick();
        self::assertFileDoesNotExist($image, 'the minute job does not look for every file');
        $this->clock->sleep(60);
        $this->tickAndFetchImages(true);
        self::assertFileExists($image);
        self::assertFileExists($head);

        unlink($image);
        $this->clock->sleep(86400);
        $this->heartbeat($this->fake('social.example.org'));
        self::assertSame(1, static::getContainer()->get(Maintenance::class)->run()['media_requeued']);
        $this->tickAndFetchImages();
        self::assertFileExists($image);
    }

    public function testADamagedKeySetFileIsReplacedByTheOneOnRecord(): void
    {
        $this->publishEverything();
        $path = $this->outputDir().'/lists/v1/keys.json';
        $keys = (string) file_get_contents($path);
        file_put_contents($path, substr($keys, 0, 100));

        $this->tick();
        self::assertSame($keys, file_get_contents($path));
    }

    public function testInstallingTheSameKeySetAgainWritesItsFileAndNothingElse(): void
    {
        $this->publishEverything();
        $path = $this->outputDir().'/lists/v1/keys.json';
        $keys = (string) file_get_contents($path);
        $copy = $this->outputDir().'/../keys-copy.json';
        file_put_contents($copy, $keys);
        unlink($path);
        try {
            [$status, $output] = $this->console('app:keys:install', ['file' => $copy]);
        } finally {
            unlink($copy);
        }

        self::assertSame(0, $status, $output);
        self::assertStringContainsString('keys.json serial 1 is published', $output);
        self::assertSame($keys, file_get_contents($path));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM list_build WHERE list = 'keys'"));
    }

    public function testAnotherKeySetStillNeedsAHigherSerial(): void
    {
        $this->publishEverything();
        [$rootSecret] = TestKeys::root();
        $other = KeySetService::sign([['kid' => TestKeys::LIST_KID, 'public_key' => TestKeys::encode(TestKeys::list()[1]), 'status' => 'active']], 1, TestKeys::ROOT_KID, $rootSecret, $this->clock->now()->modify('+1 second'), 365);
        $this->expectExceptionMessage('Serial is not higher than the last accepted one (replay).');
        static::getContainer()->get(KeySetService::class)->install($other);
    }

    public function testAForgedKeySetInTheDatabaseIsNotPublished(): void
    {
        $this->publishEverything();
        $path = $this->outputDir().'/lists/v1/keys.json';
        [$secret, $public] = TestKeys::random();
        $forged = KeySetService::sign([['kid' => 'evil', 'public_key' => TestKeys::encode($public), 'status' => 'active']], 1, TestKeys::ROOT_KID, $secret, $this->clock->now(), 365);
        $this->em->getConnection()->executeStatement("UPDATE list_build SET envelope = ?, envelope_sha256 = ? WHERE list = 'keys'", [$forged, hash('sha256', $forged)]);
        $this->em->clear();
        unlink($path);

        try {
            $this->tick(true);
            self::fail('Lists were published without a valid key set.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('No valid keys.json is installed', $e->getMessage());
        }
        self::assertFileDoesNotExist($path);
    }

    private function publishEverything(): void
    {
        $this->installKeySet();
        $this->listServer($this->enrolServer('social.example.org'));
        $this->tickAndFetchImages();
        static::getContainer()->get(Maintenance::class)->run();
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->outputDir(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = substr((string) $file, \strlen($this->outputDir()) + 1);
        }
        sort($files);

        return $files;
    }
}
