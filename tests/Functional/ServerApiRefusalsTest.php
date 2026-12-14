<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Crypto\Base64Url;
use App\Crypto\Ed25519;
use App\Curation\CurationService;
use App\Entity\AuditLogEntry;
use App\Entity\Comment;
use App\Entity\Complaint;
use App\Entity\PendingEnrolment;
use App\Enum\ServerState;
use App\Tests\Support\FakeAlohaServer;
use App\Tests\Support\FunctionalTestCase;
use App\Tests\Support\TestKeys;
use App\Tests\Support\TestQueueTransport;

/**
 * Requests of the server API that are refused: the answer names the reason, and nothing is stored.
 */
final class ServerApiRefusalsTest extends FunctionalTestCase
{
    public function testVerificationIsRefusedWhileFiftyVerificationsAreWaiting(): void
    {
        $fake = $this->fake('social.example.org');
        $this->api('POST', '/api/v1/servers/enrol', ['domain' => 'social.example.org', 'public_key' => $fake->publicKey()], null, 201);
        $now = $this->clock->now();
        for ($i = 0; $i < 50; ++$i) {
            [, $public] = TestKeys::random();
            $waiting = new PendingEnrolment("waiting{$i}.example.org", Base64Url::encode($public), Ed25519::fingerprint($public), str_repeat('0', 64), null, $now, $now->modify('+1 hour'));
            $waiting->verifyStatus = PendingEnrolment::VERIFY_QUEUED;
            $waiting->verifyRequestedAt = $now->modify('-9 minutes');
            $this->em->persist($waiting);
        }
        $this->em->flush();

        $result = $this->api('POST', '/api/v1/servers/social.example.org/verify', null, $fake, 503);
        self::assertSame('verification_busy', $result['error']);
        self::assertSame('120', $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame(0, $this->queued(), 'no verification job is queued');
        $pending = $this->em->getRepository(PendingEnrolment::class)->findOneBy(['domain' => 'social.example.org']);
        self::assertNotNull($pending);
        self::assertNull($pending->verifyStatus, 'the enrolment is not marked as queued');

        // Verifications that were requested more than ten minutes ago no longer count.
        $this->clock->sleep(120);
        self::assertSame('queued', $this->api('POST', '/api/v1/servers/social.example.org/verify', null, $fake, 202)['status']);
        self::assertSame(1, $this->queued());
    }

    public function testVerificationStatusSignedWithAKeyThatWasNeverEnrolledIsRefused(): void
    {
        $fake = $this->fake('social.example.org');
        $this->api('POST', '/api/v1/servers/enrol', ['domain' => 'social.example.org', 'public_key' => $fake->publicKey()], null, 201);
        $stranger = new FakeAlohaServer('social.example.org');

        self::assertSame('unknown_key', $this->api('GET', '/api/v1/servers/social.example.org/verify', null, $stranger, 401)['error']);
        self::assertSame('not_requested', $this->api('GET', '/api/v1/servers/social.example.org/verify', null, $fake)['status']);
    }

    public function testKeyRotationWithoutTheNewKeyOrItsProofIsRefused(): void
    {
        $fake = $this->enrolServer('social.example.org');
        $keyId = $this->server('social.example.org')->keyId;

        foreach ([[], ['public_key' => $fake->publicKey()], ['proof' => 'AAAA'], ['public_key' => 42, 'proof' => 'AAAA']] as $body) {
            $this->clock->sleep(1);
            $result = $this->api('POST', '/api/v1/servers/social.example.org/key', $body, $fake, 422);
            self::assertSame('validation_failed', $result['error'], (string) json_encode($body));
        }
        self::assertSame('public_key and proof are required.', $result['message']);
        self::assertSame($keyId, $this->server('social.example.org')->keyId, 'the key is unchanged');
        self::assertSame([], $this->em->getRepository(AuditLogEntry::class)->findBy(['action' => 'server.key_rotated']));
    }

    public function testAWithdrawnServerCannotWriteToTheCurators(): void
    {
        $fake = $this->enrolServer('social.example.org');
        $this->api('DELETE', '/api/v1/servers/social.example.org', null, $fake);
        self::assertSame(ServerState::Withdrawn, $this->server('social.example.org')->state);

        $this->clock->sleep(1);
        $result = $this->api('POST', '/api/v1/servers/social.example.org/comments', ['body' => 'Hello curators.'], $fake, 409);
        self::assertSame('not_active', $result['error']);
        self::assertSame([], $this->em->getRepository(Comment::class)->findAll());
        self::assertSame([], $this->em->getRepository(AuditLogEntry::class)->findBy(['action' => 'server.commented']));
    }

    public function testAServerCanOnlyRespondToItsOwnSharedComplaints(): void
    {
        $fake = $this->enrolServer('social.example.org');
        $this->listServer($fake);
        $other = $this->enrolServer('other.example.org');
        $this->listServer($other);

        $unshared = $this->report('social.example.org');
        $foreign = $this->report('other.example.org');
        $complaint = $this->em->find(Complaint::class, $foreign);
        self::assertNotNull($complaint);
        static::getContainer()->get(CurationService::class)->shareComplaint($this->curator('alice@nextcloud.test'), $complaint);

        foreach (['an unknown complaint' => 999_999, 'a complaint the curators have not shared' => $unshared, 'a complaint about another server' => $foreign] as $what => $id) {
            $this->clock->sleep(1);
            $result = $this->api('POST', "/api/v1/servers/social.example.org/complaints/{$id}/responses", ['body' => 'We are looking into it.'], $fake, 404);
            self::assertSame('unknown_complaint', $result['error'], $what);
        }
        self::assertSame([], $this->em->getRepository(Comment::class)->findBy(['fromServer' => true]));
        self::assertSame([], $this->em->getRepository(AuditLogEntry::class)->findBy(['action' => 'complaint.responded']));

        // The other server can respond to its shared complaint.
        $this->clock->sleep(1);
        $this->api('POST', "/api/v1/servers/other.example.org/complaints/{$foreign}/responses", ['body' => 'We are looking into it.'], $other, 201);
    }

    public function testADomainThatIsNotAPublicDomainNameIsAnUnknownServer(): void
    {
        foreach (['social.test', 'bad..example.org', '-dash.example.org', 'nodot'] as $domain) {
            $fake = new FakeAlohaServer($domain);
            foreach ([['POST', "/api/v1/servers/{$domain}/verify"], ['GET', "/api/v1/servers/{$domain}/verify"], ['GET', "/api/v1/servers/{$domain}/status"], ['DELETE', "/api/v1/servers/{$domain}"]] as [$method, $path]) {
                $this->clock->sleep(1);
                $result = $this->api($method, $path, null, $fake, 404);
                self::assertSame('unknown_server', $result['error'], "{$method} {$path}");
            }
        }
        self::assertSame(0, $this->queued());
    }

    public function testADeclaredBodyAboveTheLimitIsRefusedBeforeItIsRead(): void
    {
        $fake = $this->fake('social.example.org');
        $body = (string) json_encode(['domain' => 'social.example.org', 'public_key' => $fake->publicKey()]);
        $this->client->request('POST', 'https://directory.test-aloha.social/api/v1/servers/enrol', [], [], ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '4097'], $body);

        self::assertResponseStatusCodeSame(413);
        $result = (array) json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['error' => 'body_too_large', 'message' => 'The body must be at most 4096 bytes.'], $result);
        self::assertSame([], $this->em->getRepository(PendingEnrolment::class)->findAll());

        // The same body with its real length is accepted.
        $this->client->request('POST', 'https://directory.test-aloha.social/api/v1/servers/enrol', [], [], ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => (string) \strlen($body)], $body);
        self::assertResponseStatusCodeSame(201);
    }

    private function report(string $domain): int
    {
        $result = $this->api('POST', '/api/v1/reports', ['domain' => $domain, 'category' => 'moderation', 'text' => 'My reports were ignored for three weeks.'], null, 202);

        return (int) $result['id'];
    }

    private function queued(): int
    {
        $transport = static::getContainer()->get('messenger.transport.verify');
        \assert($transport instanceof TestQueueTransport);

        return $transport->getMessageCount();
    }
}
