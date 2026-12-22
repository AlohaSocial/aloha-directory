<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Curation\CurationException;
use App\Curation\CurationService;
use App\Curation\FeaturedEligibility;
use App\Entity\AuditLogEntry;
use App\Entity\CuratorConflict;
use App\Entity\Heartbeat;
use App\Entity\Review;
use App\Entity\Server;
use App\Enum\Decision;
use App\Enum\PauseKind;
use App\Enum\ServerState;
use App\Tests\Support\FunctionalTestCase;

/**
 * Curator rules of concept 7 and 13.4 that the console normally keeps out of reach: review kinds,
 * who may record and remove conflicts of interest, listing without a profile, and featuring.
 */
final class CurationRulesTest extends FunctionalTestCase
{
    private const DOMAIN = 'social.example.org';

    private CurationService $curation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->curation = static::getContainer()->get(CurationService::class);
    }

    public function testAReviewOfAnUnknownKindIsRefused(): void
    {
        $server = $this->bringToReview($this->enrolServer(self::DOMAIN));
        $alice = $this->createCurator('alice@nextcloud.test', true);

        $this->expectCurationError('Unknown review kind.', fn () => $this->curation->recordReview($alice, $server, 'quick', ['operator' => true], 'Looks fine.'));
        self::assertSame([], $this->em->getRepository(Review::class)->findAll());
    }

    public function testANewApplicationDoesNotCarryTheOldDecision(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        $this->listServer($fake);
        $alice = $this->curator('alice@nextcloud.test');
        $this->curation->decide($alice, $this->server(self::DOMAIN), Decision::Delist, ['rule' => 'active_moderation', 'public_reason' => 'Reports went unanswered.'], 'Complaint #1.');
        self::assertSame('Reports went unanswered.', $this->server(self::DOMAIN)->decisionReason);

        $this->clock->sleep(200 * 86400);
        $this->enrolServer(self::DOMAIN);
        $server = $this->server(self::DOMAIN);
        self::assertSame(ServerState::Applied, $server->state);
        self::assertNull($server->decisionReason);
        self::assertNull($server->delistedAt);

        // The contact is kept for a year after it leaves again, not a year after the old decision.
        $this->api('DELETE', '/api/v1/servers/'.self::DOMAIN, null, $this->fake(self::DOMAIN));
        self::assertNotNull($this->server(self::DOMAIN)->withdrawnAt);
    }

    public function testOnlyAdminsRecordConflictsForOtherCurators(): void
    {
        $server = $this->bringToReview($this->enrolServer(self::DOMAIN));
        $alice = $this->createCurator('alice@nextcloud.test', true);
        $bob = $this->createCurator('bob@nextcloud.test');
        $carol = $this->createCurator('carol@nextcloud.test');

        $this->expectCurationError('Only admins can record conflicts for other curators.', fn () => $this->curation->declareConflict($bob, $carol, $server, 'Carol runs it.'));
        self::assertNull($this->curation->conflict($carol, $server));
        self::assertSame([], $this->audit('conflict.declared'));

        // An admin can.
        $this->curation->declareConflict($alice, $carol, $server, 'Carol runs it.');
        self::assertNotNull($this->curation->conflict($carol, $server));
        $declared = $this->audit('conflict.declared');
        self::assertCount(1, $declared);
        self::assertSame('alice@nextcloud.test', $declared[0]->actorLabel);
        self::assertSame(['curator' => 'carol@nextcloud.test', 'note' => 'Carol runs it.'], $declared[0]->details);
    }

    public function testOnlyAdminsRemoveConflicts(): void
    {
        $server = $this->bringToReview($this->enrolServer(self::DOMAIN));
        $alice = $this->createCurator('alice@nextcloud.test', true);
        $bob = $this->createCurator('bob@nextcloud.test');
        $carol = $this->createCurator('carol@nextcloud.test');
        $this->curation->declareConflict($carol, $carol, $server, 'I moderate there.');
        $conflict = $this->curation->conflict($carol, $server);
        self::assertInstanceOf(CuratorConflict::class, $conflict);

        foreach ([$bob, $carol] as $curator) {
            $this->expectCurationError('Only admins can remove a conflict of interest.', fn () => $this->curation->removeConflict($curator, $conflict));
        }
        self::assertNotNull($this->curation->conflict($carol, $server));
        self::assertSame([], $this->audit('conflict.removed'));

        $this->curation->removeConflict($alice, $conflict);
        self::assertNull($this->curation->conflict($carol, $server));
        self::assertSame(['curator' => 'carol@nextcloud.test'], $this->audit('conflict.removed')[0]->details);
    }

    public function testAServerWithoutProfileCannotBeListed(): void
    {
        // Only reachable with a state from before the profile check (or edited by hand): the
        // decision is refused rather than publishing an empty entry.
        $fake = $this->fake(self::DOMAIN);
        $fake->challenge = $this->api('POST', '/api/v1/servers/enrol', ['domain' => self::DOMAIN, 'public_key' => $fake->publicKey()], null, 201)['challenge'];
        $this->verify($fake);
        $server = $this->server(self::DOMAIN);
        $server->state = ServerState::InReview;
        $this->em->flush();
        $alice = $this->createCurator('alice@nextcloud.test', true);

        $this->expectCurationError('The server has not sent a profile yet.', fn () => $this->curation->decide($alice, $server, Decision::List, [], 'Looks good.'));
        self::assertSame(ServerState::InReview, $this->server(self::DOMAIN)->state);
        self::assertSame([], $this->audit('server.listed'));
    }

    public function testAPausedServerIsNotEligibleForFeaturing(): void
    {
        $server = $this->establishedListedServer();
        $eligibility = static::getContainer()->get(FeaturedEligibility::class);
        self::assertSame([], $eligibility->unmet($server), 'a listed server with 98 % availability for 91 days may be featured');

        $this->curation->pause($this->curator('alice@nextcloud.test'), $server, 'Investigating a complaint.');
        $server = $this->server(self::DOMAIN);
        self::assertSame(PauseKind::Curator, $server->pauseKind);
        self::assertSame(['The server is not listed.'], $eligibility->unmet($server));
    }

    public function testALongApprovalBacklogPreventsFeaturing(): void
    {
        $server = $this->establishedListedServer(backlog: 20);
        self::assertSame(['The approval backlog is long.'], static::getContainer()->get(FeaturedEligibility::class)->unmet($server));

        $this->expectCurationError('The server cannot be featured yet: The approval backlog is long.', fn () => $this->curation->decide($this->curator('bob@nextcloud.test'), $server, Decision::Feature, [], 'Popular server.'));
        self::assertFalse($this->server(self::DOMAIN)->featured);
        self::assertSame([], $this->audit('server.featured'));

        // A short backlog is fine.
        $this->clock->sleep(3600);
        $this->heartbeat($this->fake(self::DOMAIN), backlog: 19);
        $this->curation->decide($this->curator('bob@nextcloud.test'), $this->server(self::DOMAIN), Decision::Feature, [], 'Popular server.');
        self::assertTrue($this->server(self::DOMAIN)->featured);
    }

    /**
     * Listed 91 days ago, with a heartbeat in every hour of the last 30 days; the last one reports $backlog.
     */
    private function establishedListedServer(int $backlog = 3): Server
    {
        $fake = $this->enrolServer(self::DOMAIN);
        $this->listServer($fake);
        $this->clock->sleep(91 * 86400);
        $server = $this->server(self::DOMAIN);
        $now = $this->clock->now();
        for ($h = 720; $h >= 1; --$h) {
            $at = $now->modify("-{$h} hours");
            $this->em->persist(new Heartbeat($server, $at, $at, true, 400, 3, 1500, 900, '0.27.0', true, 10, 0.2));
        }
        $this->em->flush();
        $this->heartbeat($fake, backlog: $backlog);

        return $this->server(self::DOMAIN);
    }

    private function expectCurationError(string $message, callable $action): void
    {
        try {
            $action();
            self::fail('Expected: '.$message);
        } catch (CurationException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    /**
     * @return list<AuditLogEntry>
     */
    private function audit(string $action): array
    {
        return $this->em->getRepository(AuditLogEntry::class)->findBy(['action' => $action], ['id' => 'ASC']);
    }
}
