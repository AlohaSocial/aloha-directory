<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Curation\CurationService;
use App\Entity\AuditLogEntry;
use App\Entity\ListState;
use App\Lists\KeySetService;
use App\Lists\ListBuilder;
use App\Tests\Support\FunctionalTestCase;
use App\Tests\Support\TestKeys;

/**
 * Lists are only published when clients can verify them, and a held change that disappears again
 * leaves no hold behind.
 */
final class ListPublishingSafeguardsTest extends FunctionalTestCase
{
    public function testAHeldAdditionThatCuratorsUndoBeforeTheReleaseClearsTheHold(): void
    {
        $this->installKeySet();
        $this->listServer($this->enrolServer('s0.example.org'));
        $this->tick();
        for ($i = 1; $i <= 4; ++$i) {
            $this->listServer($this->enrolServer("s{$i}.example.org"));
        }
        $this->tick();
        $state = $this->listState('servers');
        self::assertNotNull($state->heldSince, 'four additions at once are held');
        $serial = $this->publishedList('servers')['serial'];

        // Before anyone releases it, the curators pause the four new servers again: the list content
        // is back to what was published, so there is nothing left to hold.
        $curation = static::getContainer()->get(CurationService::class);
        for ($i = 1; $i <= 4; ++$i) {
            $curation->pause($this->curator('alice@nextcloud.test'), $this->server("s{$i}.example.org"), 'Listed by mistake.');
        }
        $this->tick();

        $state = $this->listState('servers');
        self::assertNull($state->heldSince);
        self::assertNull($state->heldHash);
        self::assertNull($state->heldSummary);
        self::assertNull($state->changePendingSince);
        $cleared = array_values(array_filter(
            $this->em->getRepository(AuditLogEntry::class)->findBy(['action' => 'list.hold_cleared']),
            static fn (AuditLogEntry $e): bool => 'servers' === ($e->details['list'] ?? null),
        ));
        self::assertCount(1, $cleared);
        self::assertSame(AuditLogEntry::ACTOR_SYSTEM, $cleared[0]->actorType);
        self::assertSame(['list' => 'servers'], $cleared[0]->details);
        self::assertSame($serial, $this->publishedList('servers')['serial'], 'nothing changed, so nothing was re-published');
        self::assertSame(['s0.example.org'], array_column($this->publishedList('servers')['entries'], 'domain'));
    }

    public function testListsAreNotPublishedWithoutAnInstalledKeySet(): void
    {
        $this->listServer($this->enrolServer('social.example.org'));

        $this->assertPublishingRefused();
    }

    public function testACorruptKeySetFileCountsAsNotInstalled(): void
    {
        $this->installKeySet();
        file_put_contents($this->keysFile(), '{"payload":"truncated');

        self::assertNull(static::getContainer()->get(KeySetService::class)->installed());
        $this->listServer($this->enrolServer('social.example.org'));
        $this->assertPublishingRefused();
    }

    public function testAKeySetSignedByAnotherRootKeyCountsAsNotInstalled(): void
    {
        $this->installKeySet();
        [$foreignRoot] = TestKeys::random();
        [, $listPublic] = TestKeys::list();
        file_put_contents($this->keysFile(), KeySetService::sign([['kid' => TestKeys::LIST_KID, 'public_key' => TestKeys::encode($listPublic), 'status' => 'active']], 2, TestKeys::ROOT_KID, $foreignRoot, $this->clock->now(), 365));

        self::assertNull(static::getContainer()->get(KeySetService::class)->installed());
        $this->listServer($this->enrolServer('social.example.org'));
        $this->assertPublishingRefused();
    }

    public function testKeySetsOnlyCarryActiveOrRevokedKeys(): void
    {
        [$rootSecret] = TestKeys::root();
        [, $listPublic] = TestKeys::list();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Key status must be active or revoked.');
        KeySetService::sign([['kid' => TestKeys::LIST_KID, 'public_key' => TestKeys::encode($listPublic), 'status' => 'retired']], 1, TestKeys::ROOT_KID, $rootSecret, $this->clock->now(), 365);
    }

    private function assertPublishingRefused(): void
    {
        $builder = static::getContainer()->get(ListBuilder::class);
        try {
            $builder->buildDue();
            self::fail('A list was published that clients could not verify.');
        } catch (\RuntimeException $e) {
            self::assertSame('No valid keys.json is installed; install the root-signed key set before publishing lists (bin/console app:keys:install).', $e->getMessage());
        }
        self::assertFileDoesNotExist($builder->path(\App\Enum\ListName::Servers));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM list_build WHERE list IN ('servers', 'search')"));
    }

    private function keysFile(): string
    {
        return static::getContainer()->getParameter('kernel.project_dir').'/var/test-output/lists/v1/keys.json';
    }

    private function listState(string $list): ListState
    {
        $state = $this->em->find(ListState::class, $list);
        self::assertNotNull($state);
        $this->em->refresh($state);

        return $state;
    }
}
