<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AuditLogEntry;
use App\Entity\Heartbeat;
use App\Enum\PauseKind;
use App\Enum\ServerState;
use App\Media\MediaFetcher;
use App\Service\ServerLifecycle;
use App\Tests\Support\Fixtures;
use App\Tests\Support\FunctionalTestCase;

/**
 * What a server's profile updates and heartbeats change (concept 6.2–6.4).
 */
final class ProfileAndHeartbeatRulesTest extends FunctionalTestCase
{
    private const DOMAIN = 'social.example.org';

    public function testRemovingTheLogoForgetsTheFetchedImage(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        // The minute job queues it, a worker fetches it.
        self::assertSame(1, static::getContainer()->get(MediaFetcher::class)->queuePending());
        $this->runJobs();
        $server = $this->server(self::DOMAIN);
        self::assertNotNull($server->logoHash, 'the logo was fetched');
        self::assertNull($server->mediaPending);

        $profile = Fixtures::profile(self::DOMAIN);
        unset($profile['identity']['logo_url']);
        $this->api('PUT', '/api/v1/servers/social.example.org/profile', $profile, $fake);

        $server = $this->server(self::DOMAIN);
        self::assertNull($server->logoHash);
        self::assertNull($server->mediaPending);
        self::assertNull($server->profile['identity']['logo_url'] ?? null);
    }

    public function testRemovingABannerBeforeItWasFetchedCancelsTheFetch(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        $profile = Fixtures::profile(self::DOMAIN);
        $profile['identity']['banner_url'] = 'https://social.example.org/banner.png';
        $this->api('PUT', '/api/v1/servers/social.example.org/profile', $profile, $fake);
        self::assertSame(['logo' => 'https://social.example.org/logo.png', 'banner' => 'https://social.example.org/banner.png'], $this->server(self::DOMAIN)->mediaPending);

        // The banner goes again; the logo still waits to be fetched.
        unset($profile['identity']['banner_url']);
        $this->api('PUT', '/api/v1/servers/social.example.org/profile', $profile, $fake);
        $server = $this->server(self::DOMAIN);
        self::assertSame(['logo' => 'https://social.example.org/logo.png'], $server->mediaPending);
        self::assertNull($server->bannerHash);

        // Without logo and banner nothing is left to fetch.
        unset($profile['identity']['logo_url']);
        $this->api('PUT', '/api/v1/servers/social.example.org/profile', $profile, $fake);
        $server = $this->server(self::DOMAIN);
        self::assertNull($server->mediaPending);
        self::assertNull($server->logoHash);
    }

    public function testProfileUpdateCanReplaceTheContactAddress(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        $profile = Fixtures::profile(self::DOMAIN) + ['contact_email' => 'Operator@Example.org'];
        $this->api('PUT', '/api/v1/servers/social.example.org/profile', $profile, $fake);

        self::assertSame('operator@example.org', $this->server(self::DOMAIN)->adminEmail);
    }

    public function testProfileUpdateWithAnInvalidContactAddressIsRefusedAsAWhole(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        $profile = Fixtures::profile(self::DOMAIN);
        $profile['identity']['name'] = 'Renamed Social';
        foreach (['not-an-address', str_repeat('a', 250).'@example.org'] as $contact) {
            $this->clock->sleep(1);
            $result = $this->api('PUT', '/api/v1/servers/social.example.org/profile', $profile + ['contact_email' => $contact], $fake, 422);
            self::assertSame('invalid_contact', $result['error']);
            self::assertSame('contact_email must be an e-mail address.', $result['message']);
        }

        $server = $this->server(self::DOMAIN);
        self::assertSame('admin@social.example.org', $server->adminEmail);
        self::assertSame('Example Social', $server->profile['identity']['name'], 'nothing of the refused update was stored');
    }

    public function testHeartbeatFromAnotherSoftwareIsRefused(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        $hb = Fixtures::heartbeat(self::DOMAIN, $this->clock->now());
        $hb['software']['name'] = 'Mastodon';

        $result = $this->api('PUT', '/api/v1/servers/social.example.org/heartbeat', $hb, $fake, 422);
        self::assertSame('not_aloha', $result['error']);
        $server = $this->server(self::DOMAIN);
        self::assertNull($server->lastHeartbeatAt);
        self::assertSame([], $this->em->getRepository(Heartbeat::class)->findAll());

        // "Aloha" in any case is accepted.
        $hb['software']['name'] = 'ALOHA';
        $this->api('PUT', '/api/v1/servers/social.example.org/heartbeat', $hb, $fake);
        self::assertEquals($this->clock->now(), $this->server(self::DOMAIN)->lastHeartbeatAt);
    }

    public function testHeartbeatOfAServerWithoutProfileAsksForIt(): void
    {
        $fake = $this->fake(self::DOMAIN);
        $fake->challenge = $this->api('POST', '/api/v1/servers/enrol', ['domain' => self::DOMAIN, 'public_key' => $fake->publicKey()], null, 201)['challenge'];
        $this->verify($fake);
        $server = $this->server(self::DOMAIN);
        $server->profileRequested = false;
        $this->em->flush();

        // A heartbeat without an etag (the server has none to report) still asks for the profile.
        $hb = Fixtures::heartbeat(self::DOMAIN, $this->clock->now());
        unset($hb['profile_etag']);
        $result = $this->api('PUT', '/api/v1/servers/social.example.org/heartbeat', $hb, $fake);
        self::assertTrue($result['profile_requested']);
        self::assertTrue($this->server(self::DOMAIN)->profileRequested);

        // Once the profile arrived, the same heartbeat asks for nothing.
        $this->api('PUT', '/api/v1/servers/social.example.org/profile', Fixtures::profile(self::DOMAIN), $fake);
        $this->clock->sleep(3600);
        $hb = Fixtures::heartbeat(self::DOMAIN, $this->clock->now());
        unset($hb['profile_etag']);
        self::assertFalse($this->api('PUT', '/api/v1/servers/social.example.org/heartbeat', $hb, $fake)['profile_requested']);
    }

    public function testAutomaticPauseFollowsTheCurrentCause(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        $this->listServer($fake);
        for ($i = 0; $i < 25; ++$i) {
            $this->clock->sleep(3600);
            $hb = Fixtures::heartbeat(self::DOMAIN, $this->clock->now());
            $hb['health']['federation_ok'] = false;
            $this->api('PUT', '/api/v1/servers/social.example.org/heartbeat', $hb, $fake);
        }
        $server = $this->server(self::DOMAIN);
        self::assertSame(ServerState::Paused, $server->state);
        self::assertSame(PauseKind::Federation, $server->pauseKind);
        $pausedAt = $server->pausedAt;

        // The server then goes silent: it stays paused, now because it is stale. (The minute job
        // evaluates exactly like this; called directly, so no other test run can hold its lock.)
        $this->clock->sleep(8 * 86400);
        $lifecycle = static::getContainer()->get(ServerLifecycle::class);
        $server = $this->server(self::DOMAIN);
        self::assertTrue($lifecycle->needsEvaluation($server), 'a new cause needs an evaluation');
        $lifecycle->underLock($server, $lifecycle->evaluate(...));
        $server = $this->server(self::DOMAIN);
        self::assertSame(ServerState::Paused, $server->state);
        self::assertSame(PauseKind::Stale, $server->pauseKind);
        self::assertSame('No accepted heartbeat for 7 days.', $server->pauseReason);
        self::assertEquals($pausedAt, $server->pausedAt, 'it is the same pause');
        self::assertCount(1, $this->em->getRepository(AuditLogEntry::class)->findBy(['action' => 'server.paused']), 'a change of cause is not a new pause');
        self::assertSame([], $this->em->getRepository(AuditLogEntry::class)->findBy(['action' => 'server.resumed']));
        self::assertFalse($lifecycle->needsEvaluation($server), 'nothing left to change');
    }
}
