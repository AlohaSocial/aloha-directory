<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Curation\CurationService;
use App\Entity\Server;
use App\Enum\Decision;
use App\Enum\ServerState;
use App\Tests\Support\FakeAlohaServer;
use App\Tests\Support\Fixtures;
use App\Tests\Support\FunctionalTestCase;

/**
 * What servers.json and search.json publish about a listed server.
 */
final class PublishedListEntriesTest extends FunctionalTestCase
{
    public function testASearchProviderIsLeftOutWhileItsHeartbeatOffersNoneOfItsProfileCapabilities(): void
    {
        $this->installKeySet();
        $fake = $this->enrolServer('search.example.net');
        $server = $this->listServer($fake);
        static::getContainer()->get(CurationService::class)->decide($this->curator('bob@nextcloud.test'), $server, Decision::EnableSearch, [], 'Good index policy.');
        $this->tick();
        self::assertSame(['search.example.net'], $this->searchDomains());

        // The profile offers accounts and hashtags; the server now only has status search switched on.
        $this->searchHeartbeat($fake, ['accounts' => false, 'hashtags' => false, 'statuses' => true]);
        $this->tick();
        self::assertSame([], $this->searchDomains());
        self::assertSame(['atproto_appview'], array_column($this->publishedList('search')['entries'], 'kind'), 'the AppView stays');
        self::assertSame(['search.example.net'], array_column($this->publishedList('servers')['entries'], 'domain'), 'the server itself stays listed');

        // Only the capabilities both sides have are published.
        $this->searchHeartbeat($fake, ['accounts' => false, 'hashtags' => true, 'statuses' => true]);
        $this->tick();
        $entries = $this->publishedList('search')['entries'];
        self::assertSame('search.example.net', $entries[0]['domain']);
        self::assertSame(['hashtags'], $entries[0]['capabilities']);
    }

    public function testAListedServerWithoutAProfileIsNotPublished(): void
    {
        $this->installKeySet();
        $this->listServer($this->enrolServer('social.example.org'));
        $bare = new Server('bare.example.org', $this->clock->now()->modify('-60 days'));
        $bare->state = ServerState::Listed;
        $bare->lastHeartbeatAt = $this->clock->now();
        $this->em->persist($bare);
        $this->em->flush();

        $this->tick();
        self::assertSame(['social.example.org'], array_column($this->publishedList('servers')['entries'], 'domain'));
    }

    public function testEveryEntrySaysWhetherBlueskyIsSupportedAsConfirmedByTheChecks(): void
    {
        $this->installKeySet();
        $fake = $this->enrolServer('social.example.org');
        $this->listServer($fake);

        // No Bluesky in the profile.
        $this->tick();
        self::assertSame(['enabled' => false], $this->entry()['atproto']);

        // Enabled in the profile, not confirmed by the checks yet.
        $this->profileWithAtproto($fake, ['enabled' => true, 'handle_example' => 'alice.social.example.org', 'move_away' => true]);
        $this->tick();
        self::assertSame(['enabled' => false], $this->entry()['atproto']);
        $this->confirmAtproto(false);
        $this->tick(true);
        self::assertSame(['enabled' => false], $this->entry()['atproto'], 'a failed check does not count as support');

        // Confirmed: published with the example handle and the move-away promise.
        $this->confirmAtproto(true);
        $this->tick();
        self::assertSame(['enabled' => true, 'handle_example' => 'alice.social.example.org', 'move_away' => true], $this->entry()['atproto']);

        // Without an example handle and a move-away promise: only what the profile says.
        $this->profileWithAtproto($fake, ['enabled' => true]);
        $this->confirmAtproto(true);
        $this->tick();
        self::assertSame(['enabled' => true, 'move_away' => false], $this->entry()['atproto']);

        // Switched off in the profile: not supported, even while the last check result still says it worked.
        $this->profileWithAtproto($fake, ['enabled' => false, 'handle_example' => 'alice.social.example.org']);
        $this->confirmAtproto(true);
        $this->tick();
        self::assertSame(['enabled' => false], $this->entry()['atproto']);
    }

    /**
     * @param array<string, bool> $search
     */
    private function searchHeartbeat(FakeAlohaServer $fake, array $search): void
    {
        $this->clock->sleep(3600);
        $heartbeat = Fixtures::heartbeat($fake->domain, $this->clock->now());
        $heartbeat['search'] = $search + $heartbeat['search'];
        $this->api('PUT', "/api/v1/servers/{$fake->domain}/heartbeat", $heartbeat, $fake);
    }

    /**
     * @param array<string, mixed> $atproto
     */
    private function profileWithAtproto(FakeAlohaServer $fake, array $atproto): void
    {
        $this->clock->sleep(60);
        $profile = Fixtures::profile($fake->domain);
        $profile['atproto'] = $atproto;
        $this->api('PUT', "/api/v1/servers/{$fake->domain}/profile", $profile, $fake);
    }

    private function confirmAtproto(bool $verified): void
    {
        $server = $this->server('social.example.org');
        $server->atprotoVerified = $verified;
        $this->em->flush();
        $this->clock->sleep(60);
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(): array
    {
        $entries = $this->publishedList('servers')['entries'];
        self::assertCount(1, $entries);

        return $entries[0];
    }

    /**
     * @return list<string>
     */
    private function searchDomains(): array
    {
        return array_values(array_filter(array_column($this->publishedList('search')['entries'], 'domain')));
    }
}
