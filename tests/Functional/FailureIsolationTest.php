<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Curation\CurationService;
use App\Entity\ListState;
use App\Entity\Server;
use App\Enum\Decision;
use App\Enum\ServerState;
use App\Service\SystemStateStore;
use App\Tests\Support\ConsoleCommandTestCase;
use App\Tests\Support\FakeAlohaServer;
use App\Tests\Support\Fixtures;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * One server, whatever it sends, never stops the directory from working for the others: the minute
 * job goes on, and curators can always pause and delist.
 */
final class FailureIsolationTest extends ConsoleCommandTestCase
{
    /** An address PHP's filter accepts and Symfony's mailer refuses with an exception. */
    private const UNMAILABLE = 'a."b".c@example.org';

    public function testAnUnmailableContactIsRefusedOnEnrolmentAndInTheProfile(): void
    {
        $fake = $this->fake('odd.example.org');
        $result = $this->api('POST', '/api/v1/servers/enrol', ['domain' => 'odd.example.org', 'public_key' => $fake->publicKey(), 'contact_email' => self::UNMAILABLE], null, 422);
        self::assertStringContainsString('invalid_contact', (string) json_encode($result));

        $this->enrolServer('social.example.org');
        $this->api('PUT', '/api/v1/servers/social.example.org/profile', Fixtures::profile() + ['contact_email' => self::UNMAILABLE], $this->fake('social.example.org'), 422);
        self::assertSame('admin@social.example.org', $this->server('social.example.org')->adminEmail);

        $profile = Fixtures::profile();
        $profile['moderation']['abuse_email'] = self::UNMAILABLE;
        $this->api('PUT', '/api/v1/servers/social.example.org/profile', $profile, $this->fake('social.example.org'), 422);
    }

    public function testAnUnmailableContactStoredEarlierDoesNotStopTheMinuteJob(): void
    {
        $this->installKeySet();
        $this->listed('bad.example.org', self::UNMAILABLE);
        $this->tick();
        $good = $this->listed('good.example.org');

        // bad.example.org goes quiet; the automatic pause wants to mail its admin.
        $this->clock->sleep(8 * 86400);
        $this->heartbeat($good);
        $result = $this->tick();

        self::assertSame(0, $result['failed']);
        self::assertSame(ServerState::Paused, $this->server('bad.example.org')->state);
        self::assertSame(['good.example.org'], $this->publishedDomains());
    }

    public function testCuratorsCanPauseAndDelistAServerWithAnUnmailableContact(): void
    {
        $this->installKeySet();
        $this->listed('bad.example.org', self::UNMAILABLE);
        $curation = static::getContainer()->get(CurationService::class);
        $alice = $this->curator('alice@nextcloud.test');

        $curation->pause($alice, $this->server('bad.example.org'), 'It redirects newcomers.');
        self::assertSame(ServerState::Paused, $this->server('bad.example.org')->state);
        $curation->decide($alice, $this->server('bad.example.org'), Decision::Delist, ['rule' => array_key_first(\App\Curation\Covenant::delistingReasons()), 'public_reason' => 'Hostile.'], 'Confirmed.');
        self::assertSame(ServerState::Delisted, $this->server('bad.example.org')->state);
    }

    public function testAServerThatCannotBeProcessedIsSkippedAndTheRestIsPublished(): void
    {
        $this->installKeySet();
        $this->listed('a-broken.example.org');
        $this->listed('b-quiet.example.org');
        $good = $this->listed('c-good.example.org');
        $this->tick();
        $this->clock->sleep(8 * 86400);
        $this->heartbeat($good);

        // The first server's update fails, which also closes the entity manager.
        $breaker = new class {
            public function preUpdate(PreUpdateEventArgs $args): void
            {
                $object = $args->getObject();
                if ($object instanceof Server && 'a-broken.example.org' === $object->domain) {
                    throw new \RuntimeException('Simulated failure.');
                }
            }
        };
        $this->em->getEventManager()->addEventListener(Events::preUpdate, $breaker);
        try {
            [$status, $output] = $this->console('app:tick');
        } finally {
            $this->em->getEventManager()->removeEventListener(Events::preUpdate, $breaker);
        }

        self::assertSame(1, $status, 'cron sees that something went wrong');
        self::assertStringContainsString('1 server(s) could not be evaluated', $output);
        self::assertSame(ServerState::Listed, $this->server('a-broken.example.org')->state);
        self::assertSame(ServerState::Paused, $this->server('b-quiet.example.org')->state, 'the servers after it are processed');
        self::assertSame(['a-broken.example.org', 'c-good.example.org'], $this->publishedDomains());

        // Once the cause is gone, the next run catches up.
        self::assertSame(0, $this->tick()['failed']);
        self::assertSame(ServerState::Paused, $this->server('a-broken.example.org')->state);
        self::assertSame(['c-good.example.org'], $this->publishedDomains());
    }

    public function testAFailedPublicationIsReportedButTheAuditLogIsStillChained(): void
    {
        // No keys.json is installed, so nothing can be published.
        $this->listed('social.example.org');
        $this->clock->sleep(120);
        try {
            $this->tick();
            self::fail('A failed publication must reach cron.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('No valid keys.json', $e->getMessage());
        }
        $state = static::getContainer()->get(SystemStateStore::class);
        self::assertNull($state->get(SystemStateStore::LAST_TICK), 'app:monitor sees that the minute job does not complete');
        self::assertNull($this->em->find(ListState::class, 'servers')?->lastBuiltAt);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE chain_seq IS NULL'));
    }

    private function listed(string $domain, ?string $storedContact = null): FakeAlohaServer
    {
        $fake = $this->enrolServer($domain);
        $this->listServer($fake);
        if (null !== $storedContact) {
            $this->server($domain)->adminEmail = $storedContact;
            $this->em->flush();
        }

        return $fake;
    }

    /**
     * @return list<string>
     */
    private function publishedDomains(): array
    {
        return array_column($this->publishedList('servers')['entries'], 'domain');
    }
}
