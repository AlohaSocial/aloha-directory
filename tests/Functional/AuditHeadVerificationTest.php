<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Audit\AuditChain;
use App\Audit\AuditHeadConflict;
use App\Crypto\Base64Url;
use App\Crypto\Ed25519;
use App\Lists\KeySetService;
use App\Service\Maintenance;
use App\Tests\Support\FunctionalTestCase;
use App\Tests\Support\TestKeys;

/**
 * The daily audit heads: what verify() reports when a head, the chain behind it or the key sets that
 * vouch for its signature were changed, and that a published head file is never replaced.
 */
final class AuditHeadVerificationTest extends FunctionalTestCase
{
    public function testAChainRewrittenWithFreshHashesNoLongerMatchesThePublishedHead(): void
    {
        $day = $this->publishTodaysHead();
        $chain = static::getContainer()->get(AuditChain::class);
        $db = $this->em->getConnection();

        // Someone with database access changes an old entry and recomputes every hash after it, so
        // the stored chain is consistent again. Only the signed head published that day remembers.
        $db->executeStatement("UPDATE audit_log SET details = '{\"key_id\":\"forged\"}' WHERE chain_seq = 2");
        $prev = AuditChain::GENESIS;
        foreach ($db->fetchAllAssociative('SELECT id, chain_seq, created_at, actor_type, actor_id, actor_label, action, server_domain, details FROM audit_log WHERE chain_seq IS NOT NULL ORDER BY chain_seq') as $row) {
            $prev = AuditChain::entryHash((int) $row['chain_seq'], $prev, $row);
            $db->executeStatement('UPDATE audit_log SET chain_hash = ? WHERE id = ?', [$prev, $row['id']]);
        }

        $result = $chain->verify();
        self::assertFalse($result['ok']);
        self::assertSame(\sprintf('The chain no longer matches the head published on %s.', $day), $result['error']);
        self::assertSame(1, $result['heads_checked']);
        self::assertSame((int) $db->fetchOne('SELECT seq FROM audit_head'), $result['entries'], 'every entry up to the head was consistent');
    }

    public function testAHeadWhoseSignatureWasReplacedInTheDatabaseIsReported(): void
    {
        $day = $this->publishTodaysHead();
        $db = $this->em->getConnection();

        // The payload stays, the signature is made with a key the root never vouched for.
        $envelope = json_decode((string) $db->fetchOne('SELECT envelope FROM audit_head'), true, 8, \JSON_THROW_ON_ERROR);
        [$foreignSecret] = TestKeys::random();
        $envelope['signatures'][0]['sig'] = Base64Url::encode(Ed25519::sign(Base64Url::decode($envelope['payload']), $foreignSecret));
        $db->executeStatement('UPDATE audit_head SET envelope = ?', [json_encode($envelope, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT)."\n"]);

        $result = static::getContainer()->get(AuditChain::class)->verify();
        self::assertFalse($result['ok']);
        self::assertSame(\sprintf('The head of %s has no valid signature (No valid signature from a trusted key.): it was changed in the database.', $day), $result['error']);
        self::assertSame(0, $result['heads_checked']);
    }

    public function testHeadsCannotBeCheckedWhenNoKeySetOnRecordVerifiesUnderTheRootKey(): void
    {
        $this->publishTodaysHead();
        $db = $this->em->getConnection();
        $chain = static::getContainer()->get(AuditChain::class);
        self::assertTrue($chain->verify()['ok']);

        // The only key set on record is swapped for one signed by another root key: it vouches for
        // nothing, so the heads cannot be checked at all (rather than being checked against it).
        [$foreignRoot] = TestKeys::random();
        [, $listPublic] = TestKeys::list();
        $forged = KeySetService::sign([['kid' => TestKeys::LIST_KID, 'public_key' => TestKeys::encode($listPublic), 'status' => 'active']], 1, TestKeys::ROOT_KID, $foreignRoot, $this->clock->now(), 365);
        self::assertSame(1, $db->executeStatement("UPDATE list_build SET envelope = ? WHERE list = 'keys'", [$forged]));
        $this->em->clear(); // app:audit:verify runs in a process of its own

        $result = $chain->verify();
        self::assertFalse($result['ok']);
        self::assertSame('No list keys signed by the root key are known, so the published heads cannot be checked.', $result['error']);
    }

    public function testAKeySetOnRecordThatDoesNotVerifyIsSkippedWhileAnotherVouchesForTheHead(): void
    {
        $this->publishTodaysHead();
        $db = $this->em->getConnection();

        // A second, valid key set is installed later; the first one on record is then damaged.
        [$rootSecret] = TestKeys::root();
        [, $listPublic] = TestKeys::list();
        $this->clock->sleep(3600);
        static::getContainer()->get(KeySetService::class)->install(KeySetService::sign([['kid' => TestKeys::LIST_KID, 'public_key' => TestKeys::encode($listPublic), 'status' => 'active']], 2, TestKeys::ROOT_KID, $rootSecret, $this->clock->now(), 365));
        self::assertSame(1, $db->executeStatement("UPDATE list_build SET envelope = '{\"payload\":\"broken\"}' WHERE list = 'keys' AND serial = '1'"));
        $this->em->clear(); // app:audit:verify runs in a process of its own

        $result = static::getContainer()->get(AuditChain::class)->verify();
        self::assertTrue($result['ok'], (string) $result['error']);
        self::assertSame(1, $result['heads_checked']);
    }

    public function testAnExistingHeadFileIsNeverOverwritten(): void
    {
        $this->installKeySet();
        $this->enrolServer('a.example.org');
        $this->clock->sleep(60);
        $day = $this->clock->now()->format('Y-m-d');
        $dir = static::getContainer()->getParameter('kernel.project_dir').'/var/test-output/transparency/audit/';

        // The website already carries a head for today, but the database has none (for example after
        // a restore from last night's backup).
        mkdir($dir, 0o755, true);
        file_put_contents($dir.$day.'.json', "published earlier\n");

        $chain = static::getContainer()->get(AuditChain::class);
        try {
            $chain->publishHead();
            self::fail('An existing head file was replaced.');
        } catch (AuditHeadConflict $e) {
            self::assertStringContainsString(\sprintf('The published audit head of %s has no record in the database', $day), $e->getMessage());
        }
        self::assertSame("published earlier\n", file_get_contents($dir.$day.'.json'));
        self::assertFileDoesNotExist($dir.'latest.json');

        // No record was left behind that would contradict the published file for good.
        self::assertNull($chain->verify()['error']);
    }

    public function testAHeadWhoseRecordWasLostIsTakenFromItsFile(): void
    {
        $day = $this->publishTodaysHead();
        $before = $this->em->getConnection()->fetchAssociative('SELECT * FROM audit_head WHERE day = ?', [$day]);
        $this->em->getConnection()->executeStatement('DELETE FROM audit_head');
        $this->em->clear();

        $chain = static::getContainer()->get(AuditChain::class);
        self::assertSame($day, $chain->publishHead()?->day);
        self::assertSame($before, $this->em->getConnection()->fetchAssociative('SELECT * FROM audit_head WHERE day = ?', [$day]));
        self::assertTrue($chain->verify()['ok']);
    }

    public function testMaintenanceGoesOnAfterADatabaseRestoreFromTheSameDay(): void
    {
        $day = $this->publishTodaysHead();
        $file = static::getContainer()->getParameter('kernel.project_dir').'/var/test-output/transparency/audit/'.$day.'.json';
        $published = file_get_contents($file);
        // The restored database knows neither the head nor the entries it was made from.
        $db = $this->em->getConnection();
        $db->executeStatement('DELETE FROM audit_head');
        $db->executeStatement('DELETE FROM audit_log WHERE chain_seq > 1');
        $this->em->clear();
        $this->createCurator('alice@nextcloud.test', true);

        $this->clock->sleep(3600);
        static::getContainer()->get(Maintenance::class)->run();
        self::assertSame($published, file_get_contents($file));
        $mails = self::getMailerMessages();
        self::assertStringContainsString('The audit log does not match its published head', (string) end($mails)->getSubject());
        self::assertTrue(static::getContainer()->get(AuditChain::class)->verify()['ok']);

        // The next day is normal again.
        $this->clock->sleep(86400);
        static::getContainer()->get(Maintenance::class)->run();
        self::assertCount(\count($mails), self::getMailerMessages());
        self::assertFileExists(\dirname($file).'/'.$this->clock->now()->format('Y-m-d').'.json');
        self::assertSame(1, static::getContainer()->get(AuditChain::class)->verify()['heads_checked']);
    }

    /**
     * Installs the key set, writes some audit entries and lets the nightly maintenance seal the chain
     * and publish today's head.
     */
    private function publishTodaysHead(): string
    {
        $this->installKeySet();
        $this->enrolServer('a.example.org');
        $this->clock->sleep(60);
        static::getContainer()->get(Maintenance::class)->run();
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_head'));
        self::assertTrue(static::getContainer()->get(AuditChain::class)->verify()['ok']);

        return $this->clock->now()->format('Y-m-d');
    }
}
