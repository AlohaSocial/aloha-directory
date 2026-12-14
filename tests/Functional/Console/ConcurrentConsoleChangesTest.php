<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Curation\CurationException;
use App\Entity\Comment;
use App\Enum\ServerState;
use App\Security\CuratorAccounts;
use App\Tests\Support\ConsoleBrowsing;
use App\Tests\Support\FunctionalTestCase;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Two changes at the same moment: a curator's action never overwrites a change that happened
 * after the server was loaded, and two admins cannot leave the directory without an admin.
 */
final class ConcurrentConsoleChangesTest extends FunctionalTestCase
{
    use ConsoleBrowsing;

    public function testAnActionOnAServerChangedMeanwhileSavesNothingAndSaysSo(): void
    {
        $this->createCurator('alice@nextcloud.test', true);
        $fake = $this->enrolServer('social.example.org');
        $server = $this->bringToReview($fake);
        $version = $server->version;
        $this->signInAs('alice@nextcloud.test');
        $crawler = $this->page('/console/servers/social.example.org');

        // While the curator's request runs, the server (or another curator) changes the row.
        $this->changeServerBeforeTheNextSave('social.example.org');
        $this->submitForm($crawler, 'form[action$="/console/servers/social.example.org/waitlist"]', ['note' => 'Too many servers in this region right now.']);
        $this->followFlash('error', 'Someone else (or the server itself) changed this at the same moment. Nothing was saved; please look again and retry.', '/console/servers/social.example.org');

        $server = $this->server('social.example.org');
        self::assertSame(ServerState::InReview, $server->state);
        self::assertSame($version + 1, $server->version, 'only the other change was saved');
        self::assertSame([], $this->audit('server.waitlisted'));
        self::assertSame([], $this->em->getRepository(Comment::class)->findBy(['server' => $server]));

        // Looking again and retrying works.
        $crawler = $this->page('/console/servers/social.example.org');
        $this->submitForm($crawler, 'form[action$="/console/servers/social.example.org/waitlist"]', ['note' => 'Too many servers in this region right now.']);
        $this->followFlash('success', 'The application is on the waiting list.');
        self::assertSame(ServerState::Waitlisted, $this->server('social.example.org')->state);
        self::assertCount(1, $this->audit('server.waitlisted'));
    }

    public function testTwoAdminsDeactivatingEachOtherAtOnceLeaveOneAdmin(): void
    {
        $alice = $this->createCurator('alice@nextcloud.test', true);
        $bob = $this->createCurator('bob@nextcloud.test', true);
        $accounts = static::getContainer()->get(CuratorAccounts::class);

        // Alice deactivates Bob while Bob's request (already past the sign-in check) deactivates Alice.
        $accounts->setActive($alice, $bob, false);
        try {
            $accounts->setActive($bob, $alice, false);
            self::fail('the last active admin was deactivated');
        } catch (CurationException $e) {
            self::assertSame('At least one active admin is required.', $e->getMessage());
        }

        self::assertTrue($this->curator('alice@nextcloud.test')->active);
        self::assertFalse($this->curator('bob@nextcloud.test')->active);
        $entries = $this->audit('curator.deactivated');
        self::assertCount(1, $entries);
        self::assertSame(['curator' => 'bob@nextcloud.test'], $entries[0]->details);

        // A curator without the admin role can still be deactivated by the remaining admin.
        $carol = $this->createCurator('carol@nextcloud.test');
        $accounts->setActive($alice, $carol, false);
        self::assertFalse($this->curator('carol@nextcloud.test')->active);
    }

    /**
     * Bumps the version of the server row in the database right before the next flush, as a
     * concurrent request or background job would.
     */
    private function changeServerBeforeTheNextSave(string $domain): void
    {
        $done = false;
        $listener = new class($domain, $done) {
            public function __construct(private readonly string $domain, private bool &$done)
            {
            }

            public function preFlush(PreFlushEventArgs $args): void
            {
                if ($this->done) {
                    return;
                }
                $this->done = true;
                $args->getObjectManager()->getConnection()->executeStatement('UPDATE server SET version = version + 1 WHERE domain = ?', [$this->domain]);
            }
        };
        $this->em->getEventManager()->addEventListener([Events::preFlush], $listener);
    }
}
