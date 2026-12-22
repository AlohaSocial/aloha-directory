<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Curation\CurationService;
use App\Entity\Complaint;
use App\Enum\PauseKind;
use App\Enum\ServerState;
use App\Tests\Support\ConsoleBrowsing;
use App\Tests\Support\FakeAlohaServer;
use App\Tests\Support\Fixtures;
use App\Tests\Support\FunctionalTestCase;
use Symfony\Component\Mime\Email;

/**
 * What waits for a curator, and the mails that tell a server's admin what a curator did.
 */
final class QueueTest extends FunctionalTestCase
{
    use ConsoleBrowsing;

    private const DOMAIN = 'social.example.org';
    private const PAGE = '/console/servers/'.self::DOMAIN;

    private FakeAlohaServer $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = $this->enrolServer(self::DOMAIN);
    }

    public function testANewNameOrImageOfAListedServerWaitsInTheQueueUntilACuratorHasSeenIt(): void
    {
        $this->listServer($this->fake);
        $this->consoleLogin('bob@nextcloud.test');
        self::assertStringContainsString('New names and images 0', $this->page('/console')->filter('nav.tabs')->text());

        $this->sendProfile(name: 'Free Crypto Giveaway');
        self::assertSame(['alice@nextcloud.test', 'bob@nextcloud.test'], $this->mailedTo('changed its name, description or images'));
        self::assertNotNull($this->server(self::DOMAIN)->identityChangedAt);

        // Another change is no second mail, and does not move the server back in the queue.
        $since = $this->server(self::DOMAIN)->identityChangedAt;
        $this->clock->sleep(60);
        $this->sendProfile(name: 'Free Crypto Giveaway 2');
        self::assertSame([], $this->mailedTo('changed its name, description or images'));
        self::assertEquals($since, $this->server(self::DOMAIN)->identityChangedAt);

        $crawler = $this->page('/console');
        self::assertStringContainsString('New names and images 1', $crawler->filter('nav.tabs')->text());
        self::assertSelectorTextContains('table tbody', 'Free Crypto Giveaway 2');

        // Accepting shows what was seen; a change in between is refused.
        $crawler = $this->page(self::PAGE);
        self::assertSelectorTextContains('section.highlight', 'Free Crypto Giveaway 2');
        $this->clock->sleep(60);
        $this->sendProfile(name: 'Example Social Hamburg');
        $this->submitForm($crawler, 'form[action$="/profile/accept-live"]');
        $this->followFlash('error', 'The server changed its profile again in the meantime.', self::PAGE);
        self::assertSame('Example Social', $this->server(self::DOMAIN)->approvedProfile['identity']['name'] ?? null);

        $this->submitForm($this->page(self::PAGE), 'form[action$="/profile/accept-live"]');
        $crawler = $this->followFlash('success', 'Marked as seen', self::PAGE);
        self::assertStringNotContainsString('Changes since the approved version', $crawler->filter('main')->text());
        $server = $this->server(self::DOMAIN);
        self::assertSame('Example Social Hamburg', $server->approvedProfile['identity']['name'] ?? null);
        self::assertNull($server->identityChangedAt);
        self::assertSame('bob@nextcloud.test', $this->lastAudit('profile.live_changes_accepted', self::DOMAIN)->actorLabel);
        self::assertStringContainsString('New names and images 0', $this->page('/console')->filter('nav.tabs')->text());
    }

    public function testAcceptingLiveChangesLeavesPendingOnesWaiting(): void
    {
        $this->listServer($this->fake);
        $this->sendProfile(name: 'New name', moderators: 9);
        $this->consoleLogin('bob@nextcloud.test');
        $this->submitForm($this->page(self::PAGE), 'form[action$="/profile/accept-live"]');
        $this->followFlash('success', 'Marked as seen');
        $server = $this->server(self::DOMAIN);
        self::assertSame(['New name', 4], [$server->approvedProfile['identity']['name'] ?? null, $server->approvedProfile['moderation']['moderators'] ?? null]);
        self::assertSame(9, $server->pendingProfile['moderation']['moderators'] ?? null);
    }

    public function testRevertingOrChangingBackEmptiesTheQueue(): void
    {
        $this->listServer($this->fake);
        $this->sendProfile(name: 'Other');
        $this->clock->sleep(60);
        $this->sendProfile(name: 'Example Social');
        self::assertNull($this->server(self::DOMAIN)->identityChangedAt, 'the server changed it back itself');

        $this->clock->sleep(60);
        $this->sendProfile(name: 'Other');
        self::assertNotNull($this->server(self::DOMAIN)->identityChangedAt);
        $this->curation()->revertLiveChanges($this->curator('bob@nextcloud.test'), $this->server(self::DOMAIN), 'Misleading name.');
        self::assertNull($this->server(self::DOMAIN)->identityChangedAt);
        self::assertSame(['admin@'.self::DOMAIN], $this->mailedTo('Changes to your listing were reverted', 'Misleading name.'));
    }

    public function testApplicationsAndSmallChangesAreNoReasonToLookAgain(): void
    {
        $this->sendProfile(name: 'Before the review');
        self::assertNull($this->server(self::DOMAIN)->identityChangedAt);
        $this->clock->sleep(60);
        $this->sendProfile(name: 'Example Social');
        $this->listServer($this->fake);
        $this->sendProfile(storage: 4096);
        self::assertNull($this->server(self::DOMAIN)->identityChangedAt, 'other live groups are shown on the page only');
        self::assertSame([], $this->mailedTo('changed its name, description or images'));
    }

    public function testServersPausedByACuratorStayVisibleInTheQueue(): void
    {
        $this->listServer($this->fake);
        $this->curation()->pause($this->curator('alice@nextcloud.test'), $this->server(self::DOMAIN), 'Investigating a report.');
        self::assertSame(PauseKind::Curator, $this->server(self::DOMAIN)->pauseKind);
        $this->consoleLogin('bob@nextcloud.test');
        $crawler = $this->page('/console?tab=on_hold');
        self::assertStringContainsString('Paused automatically 0', $crawler->filter('nav.tabs')->text());
        self::assertStringContainsString('Paused by curators 1', $crawler->filter('nav.tabs')->text());
        self::assertSelectorTextContains('table tbody', 'Investigating a report.');
    }

    public function testTheAdminHearsAboutTheWaitingList(): void
    {
        $this->bringToReview($this->fake);
        $this->createCurator('bob@nextcloud.test');
        $this->curation()->waitlist($this->curator('bob@nextcloud.test'), $this->server(self::DOMAIN), 'We list a few servers a week.');
        self::assertSame(ServerState::Waitlisted, $this->server(self::DOMAIN)->state);
        self::assertSame(['admin@'.self::DOMAIN], $this->mailedTo('Your application is on the waiting list', 'We list a few servers a week.'));
    }

    public function testTheAdminHearsAboutDecisionsOnProfileChanges(): void
    {
        $this->listServer($this->fake);
        $this->sendProfile(moderators: 1);
        $this->curation()->rejectProfileChanges($this->curator('bob@nextcloud.test'), $this->server(self::DOMAIN), 'One moderator is not enough.');
        self::assertSame(['admin@'.self::DOMAIN], $this->mailedTo('Your profile changes were not accepted', 'One moderator is not enough.'));

        $this->clock->sleep(60);
        $this->sendProfile(moderators: 8);
        $server = $this->server(self::DOMAIN);
        $this->curation()->approveProfileChanges($this->curator('bob@nextcloud.test'), $server, (string) $server->pendingProfileFingerprint());
        self::assertSame(['admin@'.self::DOMAIN], $this->mailedTo('Your profile changes were accepted'));
    }

    public function testTheAdminHearsAboutARepliedComplaint(): void
    {
        $this->listServer($this->fake);
        $this->api('POST', '/api/v1/reports', ['domain' => self::DOMAIN, 'category' => 'moderation', 'text' => 'My reports about harassment were ignored for three weeks.'], null, 202);
        $complaint = $this->em->getRepository(Complaint::class)->findOneBy([]);
        self::assertInstanceOf(Complaint::class, $complaint);
        $bob = $this->curator('bob@nextcloud.test');
        $this->curation()->shareComplaint($bob, $complaint);
        $this->curation()->replyToComplaint($bob, $complaint, 'Thank you, that settles it.');
        self::assertSame(['admin@'.self::DOMAIN], $this->mailedTo('A reply about a complaint', 'Thank you, that settles it.'));
    }

    private function sendProfile(string $name = 'Example Social', int $moderators = 4, int $storage = 2048): void
    {
        $profile = Fixtures::profile(self::DOMAIN);
        $profile['identity']['name'] = $name;
        $profile['moderation']['moderators'] = $moderators;
        $profile['account']['storage_mb'] = $storage;
        $this->api('PUT', '/api/v1/servers/'.self::DOMAIN.'/profile', $profile, $this->fake);
        $this->em->clear();
    }

    /**
     * @return list<string> who got a mail with this subject (and text) since the last call for it
     */
    private function mailedTo(string $subject, string $text = ''): array
    {
        static $seen = null;
        $seen ??= new \WeakMap();
        $to = [];
        foreach (self::getMailerMessages() as $mail) {
            if ($mail instanceof Email && !isset($seen[$mail]) && str_contains((string) $mail->getSubject(), $subject)) {
                $seen[$mail] = true;
                self::assertStringContainsString($text, (string) $mail->getTextBody());
                $to[] = $mail->getTo()[0]->getAddress();
            }
        }
        sort($to);

        return $to;
    }

    private function curation(): CurationService
    {
        return static::getContainer()->get(CurationService::class);
    }
}
