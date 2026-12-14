<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Check\Checker;
use App\Check\Checks;
use App\Entity\ServerCheck;
use App\Enum\ServerState;
use App\Tests\Support\FakeAlohaServer;
use App\Tests\Support\Fixtures;
use App\Tests\Support\FunctionalTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Automatic checks (concept 7.2) on servers whose profile is missing or incomplete, and on a server
 * that leaves while it is being checked.
 */
final class CheckerEdgeCasesTest extends FunctionalTestCase
{
    private const DOMAIN = 'social.example.org';

    /** @var array<string, \Closure(): MockResponse> url => response, consulted before the fake servers */
    private array $overrides = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->overrides = [];
        $http = static::getContainer()->get('app.outbound_http_client');
        \assert($http instanceof MockHttpClient);
        $http->setResponseFactory(function (string $method, string $url): MockResponse {
            if (isset($this->overrides[$url])) {
                return ($this->overrides[$url])();
            }
            foreach ($this->fakes as $fake) {
                if (null !== ($response = $fake->respond($method, $url))) {
                    return $response;
                }
            }

            return new MockResponse('', ['error' => 'Could not resolve host']);
        });
    }

    public function testServerThatLeavesDuringTheChecksGetsNoResults(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        $this->threeHeartbeats($fake);
        // The admin withdraws while the directory waits for /status.php.
        $this->overrides['https://social.example.org/status.php'] = function (): MockResponse {
            $this->em->getConnection()->executeStatement('UPDATE server SET state = ? WHERE domain = ?', [ServerState::Withdrawn->value, self::DOMAIN]);

            return new MockResponse('{"installed":true,"maintenance":false}');
        };

        self::assertSame([], $this->check());
        self::assertSame([], $this->em->getRepository(ServerCheck::class)->findAll());
        $server = $this->server(self::DOMAIN);
        self::assertSame(ServerState::Withdrawn, $server->state, 'a withdrawn server does not go to review');
        self::assertNull($server->abuseTestMailSentTo, 'and gets no test mail');
        self::assertEmailCount(0);
    }

    public function testServerWithoutProfileFailsTheTermsAndAbuseContactChecks(): void
    {
        $fake = $this->fake(self::DOMAIN);
        $fake->challenge = $this->api('POST', '/api/v1/servers/enrol', ['domain' => self::DOMAIN, 'public_key' => $fake->publicKey()], null, 201)['challenge'];
        $this->verify($fake);
        $this->threeHeartbeats($fake);

        $records = $this->check();
        self::assertFalse($records[Checks::TERMS]->passed);
        self::assertSame('No profile has been sent yet.', $records[Checks::TERMS]->message);
        self::assertFalse($records[Checks::ABUSE_CONTACT]->passed);
        self::assertSame('No abuse contact is set.', $records[Checks::ABUSE_CONTACT]->message);
        self::assertFalse($records[Checks::PROFILE]->passed);
        self::assertTrue($records[Checks::HTTPS]->passed);
        self::assertSame(ServerState::Applied, $this->server(self::DOMAIN)->state);
        self::assertNull($this->server(self::DOMAIN)->abuseTestMailSentTo);
    }

    public function testStoredProfileWithoutRulesFailsTheTermsCheck(): void
    {
        // The API refuses such a profile today; one stored under older rules is still checked.
        $this->storedProfile(static function (array &$profile): void {
            $profile['terms']['rules'] = [];
        });

        $record = $this->check()[Checks::TERMS];
        self::assertFalse($record->passed);
        self::assertSame('The rules list is empty.', $record->message);
        self::assertSame(ServerState::Applied, $this->server(self::DOMAIN)->state);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function missingUrls(): iterable
    {
        yield 'terms of service' => ['terms', 'terms_url', 'The terms of service URL is missing.'];
        yield 'privacy policy' => ['terms', 'privacy_url', 'The privacy policy URL is missing.'];
        yield 'moderation policy' => ['moderation', 'policy_url', 'The moderation policy URL is missing.'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('missingUrls')]
    public function testStoredProfileWithoutAPolicyUrlFailsTheTermsCheck(string $group, string $field, string $message): void
    {
        $this->storedProfile(static function (array &$profile) use ($group, $field): void {
            unset($profile[$group][$field]);
        });

        $record = $this->check()[Checks::TERMS];
        self::assertFalse($record->passed);
        self::assertSame($message, $record->message);
    }

    public function testAtprotoFailsWhenDidJsonCannotBeFetched(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        $profile = Fixtures::profile(self::DOMAIN);
        $profile['atproto'] = ['enabled' => true, 'handle_example' => 'alice.social.example.org'];
        $this->api('PUT', '/api/v1/servers/social.example.org/profile', $profile, $fake);
        $this->threeHeartbeats($fake);
        $this->overrides['https://social.example.org/.well-known/did.json'] = static fn (): MockResponse => new MockResponse('', ['error' => 'Connection reset by peer']);
        $this->overrides['https://alice.social.example.org/.well-known/atproto-did'] = static fn (): MockResponse => throw new \LogicException('The handle is not resolved without a DID.');

        $record = $this->check()[Checks::ATPROTO];
        self::assertFalse($record->passed);
        self::assertStringContainsString('https://social.example.org/.well-known/did.json could not be fetched', $record->message);
        self::assertStringContainsString('Connection reset by peer', $record->message);
        self::assertFalse($this->server(self::DOMAIN)->atprotoVerified);

        // A body that is not JSON fails the same way.
        $this->overrides['https://social.example.org/.well-known/did.json'] = static fn (): MockResponse => new MockResponse('<html>DID</html>');
        $this->clock->sleep(60);
        self::assertSame('https://social.example.org/.well-known/did.json did not return valid JSON.', $this->check()[Checks::ATPROTO]->message);
    }

    /**
     * An enrolled server with heartbeats whose stored profile was changed by $change.
     *
     * @param callable(array<string, mixed>&): void $change
     */
    private function storedProfile(callable $change): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        $this->threeHeartbeats($fake);
        $server = $this->server(self::DOMAIN);
        $profile = $server->profile;
        self::assertIsArray($profile);
        $change($profile);
        $server->profile = $profile;
        $this->em->flush();
    }

    private function threeHeartbeats(FakeAlohaServer $fake): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->clock->sleep(3600);
            $this->heartbeat($fake);
        }
    }

    /**
     * @return array<string, ServerCheck>
     */
    private function check(): array
    {
        return static::getContainer()->get(Checker::class)->run($this->server(self::DOMAIN));
    }
}
