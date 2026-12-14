<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\PendingEnrolment;
use App\Entity\Server;
use App\Message\VerifyEnrolment;
use App\MessageHandler\VerifyEnrolmentHandler;
use App\Service\ServerLifecycle;
use App\Tests\Support\FakeAlohaServer;
use App\Tests\Support\FunctionalTestCase;
use App\Tests\Support\TestQueueTransport;
use Doctrine\DBAL\Types\Types;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Enrolment requests the directory refuses, and verifications that fail in the worker (concept 6.1).
 * A failed verification never creates or changes a server.
 */
final class EnrolmentFailuresTest extends FunctionalTestCase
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

    public function testEnrolRefusesAnInvalidDomain(): void
    {
        $fake = $this->fake(self::DOMAIN);
        foreach (['not a domain', 'localhost', '-bad-.example.org'] as $domain) {
            $result = $this->api('POST', '/api/v1/servers/enrol', ['domain' => $domain, 'public_key' => $fake->publicKey()], null, 422);
            self::assertSame('invalid_domain', $result['error'], $domain);
        }
        self::assertSame([], $this->em->getRepository(PendingEnrolment::class)->findAll());
    }

    public function testEnrolRefusesAnInvalidContactAddress(): void
    {
        $fake = $this->fake(self::DOMAIN);
        foreach (['not-an-address', 'admin@', str_repeat('a', 250).'@example.org'] as $contact) {
            $result = $this->api('POST', '/api/v1/servers/enrol', ['domain' => self::DOMAIN, 'public_key' => $fake->publicKey(), 'contact_email' => $contact], null, 422);
            self::assertSame('invalid_contact', $result['error']);
            self::assertSame('contact_email must be an e-mail address.', $result['message']);
        }
        self::assertSame([], $this->em->getRepository(PendingEnrolment::class)->findAll());
    }

    public function testEnrolmentIsUnavailableWhileTwentyThousandEnrolmentsWait(): void
    {
        $this->insertPendingEnrolments(20_000, $this->clock->now()->modify('+1 hour'));
        $fake = $this->fake(self::DOMAIN);

        $result = $this->api('POST', '/api/v1/servers/enrol', ['domain' => self::DOMAIN, 'public_key' => $fake->publicKey()], null, 503);
        self::assertSame('enrolment_unavailable', $result['error']);
        self::assertSame('3600', $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame(0, $this->em->getRepository(PendingEnrolment::class)->count(['domain' => self::DOMAIN]));

        // Expired enrolments do not count.
        $this->clock->sleep(3601);
        $this->api('POST', '/api/v1/servers/enrol', ['domain' => self::DOMAIN, 'public_key' => $fake->publicKey()], null, 201);
    }

    public function testAVerificationThatWaitedPastTheChallengesExpiryFails(): void
    {
        $fake = $this->pendingEnrolment();
        $this->api('POST', '/api/v1/servers/social.example.org/verify', null, $fake, 202);
        // No worker picked the job up within the hour.
        $this->clock->sleep(3601);
        $this->runJobs();

        $status = $this->api('GET', '/api/v1/servers/social.example.org/verify', null, $fake);
        self::assertSame('failed', $status['status']);
        self::assertSame('challenge_expired', $status['error']);
        self::assertNull($this->findServer());
    }

    public function testWellKnownDocumentThatDoesNotAnswer200FailsTheVerification(): void
    {
        $fake = $this->pendingEnrolment();
        $fake->statusOverrides['/.well-known/aloha-directory'] = 404;

        $status = $this->verify($fake, 'failed');
        self::assertSame('challenge_unreachable', $status['error']);
        self::assertSame('/.well-known/aloha-directory answered HTTP 404.', $status['message']);
        self::assertNull($this->findServer());
    }

    public function testUnreachableDomainFailsTheVerification(): void
    {
        $fake = $this->pendingEnrolment();
        $fake->tlsOk = false;

        $status = $this->verify($fake, 'failed');
        self::assertSame('challenge_unreachable', $status['error']);
        self::assertStringContainsString('certificate has expired', $status['message']);
        self::assertNull($this->findServer());
    }

    public function testWellKnownDocumentNamingAnotherKeyFailsTheVerification(): void
    {
        $fake = $this->pendingEnrolment();
        $this->overrides['https://social.example.org/.well-known/aloha-directory'] = static fn (): MockResponse => new MockResponse((string) json_encode(['challenge' => $fake->challenge, 'key_id' => 'another-key']));

        $status = $this->verify($fake, 'failed');
        self::assertSame('challenge_mismatch', $status['error']);
        self::assertSame('/.well-known/aloha-directory names a different key_id.', $status['message']);
        self::assertNull($this->findServer());
    }

    public function testMissingNodeinfoFailsTheVerification(): void
    {
        $fake = $this->pendingEnrolment();
        $fake->statusOverrides['/.well-known/nodeinfo'] = 503;

        $status = $this->verify($fake, 'failed');
        self::assertSame('nodeinfo_unavailable', $status['error']);
        self::assertStringContainsString('503', $status['message']);
        self::assertNull($this->findServer());
    }

    public function testAnUnexpectedErrorFailsTheVerificationWithAGenericMessage(): void
    {
        $fake = $this->pendingEnrolment();
        $this->overrides['https://social.example.org/.well-known/aloha-directory'] = static fn (): MockResponse => throw new \RuntimeException('Internal detail: connection to 10.0.0.7 refused');
        $this->api('POST', '/api/v1/servers/social.example.org/verify', null, $fake, 202);
        TestQueueTransport::clear();

        // The worker, with a logger the test can read.
        $logs = new \ArrayObject();
        $logger = new class($logs) extends AbstractLogger {
            /** @param \ArrayObject<int, array{level: mixed, message: string, context: array<mixed>}> $logs */
            public function __construct(private readonly \ArrayObject $logs)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logs->append(['level' => $level, 'message' => (string) $message, 'context' => $context]);
            }
        };
        $container = static::getContainer();
        $handler = new VerifyEnrolmentHandler($container->get(ServerLifecycle::class), $this->em, $this->clock, $logger);
        $handler(new VerifyEnrolment(self::DOMAIN, $fake->keyId()));

        $this->clock->sleep(1);
        $status = $this->api('GET', '/api/v1/servers/social.example.org/verify', null, $fake);
        self::assertSame('failed', $status['status']);
        self::assertSame('internal_error', $status['error']);
        self::assertSame('The verification could not be completed; please try again later.', $status['message'], 'internal details stay in the log');
        self::assertNull($this->findServer());

        self::assertCount(1, $logs);
        self::assertSame('error', $logs[0]['level']);
        self::assertSame('Domain verification failed unexpectedly.', $logs[0]['message']);
        self::assertSame(self::DOMAIN, $logs[0]['context']['domain']);
        self::assertInstanceOf(\RuntimeException::class, $logs[0]['context']['exception']);
    }

    private function pendingEnrolment(): FakeAlohaServer
    {
        $fake = $this->fake(self::DOMAIN);
        $fake->challenge = $this->api('POST', '/api/v1/servers/enrol', ['domain' => self::DOMAIN, 'public_key' => $fake->publicKey(), 'contact_email' => 'admin@social.example.org'], null, 201)['challenge'];

        return $fake;
    }

    private function findServer(): ?Server
    {
        $this->em->clear();

        return $this->em->getRepository(Server::class)->findOneBy(['domain' => self::DOMAIN]);
    }

    private function insertPendingEnrolments(int $count, \DateTimeImmutable $expiresAt): void
    {
        $connection = $this->em->getConnection();
        $now = $connection->convertToDatabaseValue($this->clock->now(), Types::DATETIME_IMMUTABLE);
        $expires = $connection->convertToDatabaseValue($expiresAt, Types::DATETIME_IMMUTABLE);
        // One statement that generates the rows: thousands of bound parameters would stay in the
        // debug query log and use up the memory of a long suite run. Digits are cross-joined
        // instead of a recursive CTE, which MariaDB stops after 1000 iterations by default.
        \assert($count <= 100_000);
        $platform = $connection->getDatabasePlatform();
        $connection->executeStatement(
            'INSERT INTO pending_enrolment (domain, public_key, key_id, challenge_hash, created_at, expires_at)'
            .' WITH d(x) AS (SELECT 0 UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4'
            .' UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9),'
            .' seq(n) AS (SELECT a.x + 10 * b.x + 100 * c.x + 1000 * e.x + 10000 * f.x FROM d a, d b, d c, d e, d f)'
            .' SELECT '.$platform->getConcatExpression("'n'", 'n', "'.example.net'").", '".str_repeat('A', 43)."', "
            .$platform->getConcatExpression("'kid'", 'n').', '.$platform->getConcatExpression("'challenge'", 'n').', ?, ? FROM seq WHERE n < '.$count,
            [$now, $expires],
        );
    }
}
