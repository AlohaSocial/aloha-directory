<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Crypto\Base64Url;
use App\Crypto\Ed25519;
use App\Entity\AuditLogEntry;
use App\Entity\PendingEnrolment;
use App\Enum\ServerState;
use App\Tests\Support\FakeAlohaServer;
use App\Tests\Support\FunctionalTestCase;
use App\Tests\Support\TestKeys;

/**
 * Replacing a server's key (concept 6.1): by proving control of the domain again (when the old key
 * is lost), or with a request signed by the current key.
 */
final class KeyRotationTest extends FunctionalTestCase
{
    private const DOMAIN = 'social.example.org';

    public function testRotatingTheKeyByChallengeTellsThePreviousContactAndKeepsTheListing(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        $listed = $this->listServer($fake);
        $oldKeyId = $fake->keyId();
        $oldSecret = $fake->secret;
        $oldPublic = $fake->public;

        // The admin lost the key: a new key, a new contact, and the domain proves control.
        $fake->rotateKey();
        $verifiedAt = $this->enrolAndVerifyInQueue($fake, 'New-Admin@Social.Example.org');

        self::assertEmailCount(1, null, 'only the previous contact is told');
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailAddressContains($mail, 'To', 'admin@social.example.org');
        self::assertEmailHeaderSame($mail, 'Subject', '[Aloha Directory] The directory key of social.example.org was replaced');
        self::assertEmailTextBodyContains($mail, 'If this was not you, your server or domain may be compromised');

        $server = $this->server(self::DOMAIN);
        self::assertSame(ServerState::Listed, $server->state, 'a key rotation is not a new application');
        self::assertEquals($listed->listedAt, $server->listedAt);
        self::assertEquals($listed->appliedAt, $server->appliedAt);
        self::assertSame($listed->approvedProfile, $server->approvedProfile);
        self::assertSame($fake->keyId(), $server->keyId);
        self::assertSame($fake->publicKey(), $server->publicKey);
        self::assertSame('new-admin@social.example.org', $server->adminEmail, 'the contact of the proven enrolment replaces the old one');
        self::assertEquals($verifiedAt, $server->verifiedAt);
        self::assertSame([], $this->em->getRepository(PendingEnrolment::class)->findBy(['domain' => self::DOMAIN]));

        $rotations = $this->audit('server.key_rotated');
        self::assertCount(1, $rotations);
        self::assertSame(['key_id' => $fake->keyId(), 'method' => 'challenge'], $rotations[0]->details);
        self::assertSame(AuditLogEntry::ACTOR_SERVER, $rotations[0]->actorType);
        self::assertCount(1, $this->audit('server.verified'), 'no second verification entry');

        // The new key signs from now on; the old one is refused.
        self::assertSame('listed', $this->api('GET', '/api/v1/servers/social.example.org/verify', null, $fake)['state']);
        $old = new FakeAlohaServer(self::DOMAIN);
        $old->secret = $oldSecret;
        $old->public = $oldPublic;
        self::assertSame($oldKeyId, $old->keyId());
        self::assertSame('unknown_key', $this->api('GET', '/api/v1/servers/social.example.org/status', null, $old, 401)['error']);
    }

    public function testRotatingTheKeyByChallengeWithoutAContactKeepsTheOldOne(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        $fake->rotateKey();
        $this->enrolAndVerifyInQueue($fake, null);

        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage() ?? self::fail('no mail'), 'To', 'admin@social.example.org');
        $server = $this->server(self::DOMAIN);
        self::assertSame(ServerState::Applied, $server->state);
        self::assertSame('admin@social.example.org', $server->adminEmail);
        self::assertSame($fake->keyId(), $server->keyId);
        self::assertSame(['key_id' => $fake->keyId(), 'method' => 'challenge'], $this->audit('server.key_rotated')[0]->details);
    }

    public function testRotatingTheKeyByChallengeOfAServerWithoutContactSendsNoMail(): void
    {
        $fake = $this->fake(self::DOMAIN);
        $fake->challenge = $this->api('POST', '/api/v1/servers/enrol', ['domain' => self::DOMAIN, 'public_key' => $fake->publicKey()], null, 201)['challenge'];
        $this->verify($fake);
        self::assertNull($this->server(self::DOMAIN)->adminEmail);

        $fake->rotateKey();
        $this->enrolAndVerifyInQueue($fake, null);

        self::assertEmailCount(0);
        self::assertSame($fake->keyId(), $this->server(self::DOMAIN)->keyId);
        self::assertCount(1, $this->audit('server.key_rotated'));
    }

    public function testSignedRotationRefusesAKeyOrProofThatIsNotBase64Url(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        [, $newPublic] = TestKeys::random();

        foreach ([
            ['public_key' => Base64Url::encode($newPublic), 'proof' => 'not base64url!'],
            ['public_key' => 'not+a/key', 'proof' => Base64Url::encode(str_repeat("\0", 64))],
        ] as $body) {
            $this->clock->sleep(1);
            $result = $this->api('POST', '/api/v1/servers/social.example.org/key', $body, $fake, 422);
            self::assertSame('invalid_public_key', $result['error']);
            self::assertSame('public_key and proof must be base64url.', $result['message']);
        }
        self::assertSame($fake->keyId(), $this->server(self::DOMAIN)->keyId);
        self::assertSame([], $this->audit('server.key_rotated'));
    }

    public function testSignedRotationNeedsTheNewKeysSignatureOverDomainAndKeyId(): void
    {
        $fake = $this->enrolServer(self::DOMAIN);
        [$newSecret, $newPublic] = TestKeys::random();
        [$otherSecret] = TestKeys::random();
        $fingerprint = Ed25519::fingerprint($newPublic);

        foreach ([
            'signed by another key' => Ed25519::sign('aloha-directory-key-rotation:social.example.org:'.$fingerprint, $otherSecret),
            'for another domain' => Ed25519::sign('aloha-directory-key-rotation:other.example.org:'.$fingerprint, $newSecret),
            'without the context' => Ed25519::sign('social.example.org:'.$fingerprint, $newSecret),
        ] as $case => $proof) {
            $this->clock->sleep(1);
            $result = $this->api('POST', '/api/v1/servers/social.example.org/key', ['public_key' => Base64Url::encode($newPublic), 'proof' => Base64Url::encode($proof)], $fake, 422);
            self::assertSame('invalid_proof', $result['error'], $case);
        }
        self::assertSame($fake->keyId(), $this->server(self::DOMAIN)->keyId, 'the old key stays');
        self::assertSame([], $this->audit('server.key_rotated'));

        // The right proof works, and is audited as a signed rotation.
        $this->clock->sleep(1);
        $proof = Ed25519::sign('aloha-directory-key-rotation:social.example.org:'.$fingerprint, $newSecret);
        $this->api('POST', '/api/v1/servers/social.example.org/key', ['public_key' => Base64Url::encode($newPublic), 'proof' => Base64Url::encode($proof)], $fake);
        self::assertSame($fingerprint, $this->server(self::DOMAIN)->keyId);
        self::assertSame(['key_id' => $fingerprint, 'method' => 'signed'], $this->audit('server.key_rotated')[0]->details);
    }

    /**
     * Enrols the fake's current key, requests verification and runs the queued job. No request
     * follows the job, so the mails it sent can still be inspected.
     *
     * @return \DateTimeImmutable when the job ran
     */
    private function enrolAndVerifyInQueue(FakeAlohaServer $fake, ?string $contact): \DateTimeImmutable
    {
        $this->clock->sleep(3600);
        $body = ['domain' => $fake->domain, 'public_key' => $fake->publicKey()] + (null === $contact ? [] : ['contact_email' => $contact]);
        $fake->challenge = $this->api('POST', '/api/v1/servers/enrol', $body, null, 201)['challenge'];
        $this->api('POST', "/api/v1/servers/{$fake->domain}/verify", null, $fake, 202);
        self::assertSame(1, $this->runJobs());
        $ranAt = $this->clock->now();
        $this->clock->sleep(1);

        return $ranAt;
    }

    /**
     * @return list<AuditLogEntry>
     */
    private function audit(string $action): array
    {
        $this->em->clear();

        return $this->em->getRepository(AuditLogEntry::class)->findBy(['action' => $action, 'serverDomain' => self::DOMAIN], ['id' => 'ASC']);
    }
}
