<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Complaint;
use App\Entity\CuratorInvite;
use App\Entity\PendingEnrolment;
use App\Entity\Server;
use App\Enum\ServerState;
use App\Media\MediaFetcher;
use App\Audit\AuditChain;
use App\Audit\AuditHeadConflict;
use App\Fairness\FairnessCalculator;
use App\Site\SiteBuilder;
use App\Lists\MirrorPusher;
use App\Enum\ListName;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Daily retention and cleanup (concept 11.2): heartbeats are aggregated after 90 days, admin
 * contacts are removed a year after a server left, reporter contacts after a complaint closed,
 * and expired enrolments, invites and replay records are deleted. The audit log is permanent.
 *
 * The steps do not depend on each other: one that fails is logged and reported, and the others,
 * above all the check of the audit chain, still run.
 */
final class Maintenance
{
    /** @var list<string> */
    private array $failed = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $em,
        private readonly DoctrineReplayGuard $replayGuard,
        private readonly MediaFetcher $media,
        private readonly SystemStateStore $state,
        private readonly AuditLogger $audit,
        private readonly DirectorySettings $settings,
        private readonly ClockInterface $clock,
        private readonly AuditChain $auditChain,
        private readonly MirrorPusher $mirror,
        private readonly Notifier $notifier,
        private readonly LoggerInterface $logger,
        private readonly FairnessCalculator $fairness,
        private readonly SiteBuilder $site,
        private readonly ManagerRegistry $doctrine,
    ) {
    }

    /**
     * @return array<string, int> what each step did; a step that failed is missing (see failedSteps())
     */
    public function run(): array
    {
        $now = $this->clock->now();
        $this->failed = [];
        $steps = [
            'heartbeats_aggregated' => fn (): int => $this->aggregateHeartbeats($now),
            'nonces_purged' => fn (): int => $this->replayGuard->purgeExpired($now),
            'enrolments_expired' => fn (): int => $this->purgeExpiredEnrolments($now),
            'admin_contacts_removed' => fn (): int => $this->purgeAdminContacts($now),
            'reporter_contacts_removed' => fn (): int => $this->purgeReporterContacts($now),
            'invites_purged' => fn (): int => $this->purgeInvites($now),
            'list_builds_purged' => fn (): int => $this->purgeListBuilds($now),
            'check_history_purged' => fn (): int => (int) $this->connection->executeStatement('DELETE FROM server_check_daily WHERE day < ?', [$now->modify('-400 days')->format('Y-m-d')]),
            'failed_mails_purged' => fn (): int => $this->purgeFailedMails($now),
            'rate_limits_purged' => fn (): int => $this->purgeRateLimits($now),
            'sessions_purged' => fn (): int => $this->purgeSessions($now),
            'media_deleted' => fn (): int => $this->media->collectGarbage(),
            'media_requeued' => fn (): int => $this->media->requeueMissing(),
            'audit_heads_restored' => fn (): int => $this->auditChain->restoreMissingHeads(),
            'fairness_hhi_permille' => fn (): int => $this->updateFairness(),
        ];
        $result = [];
        foreach ($steps as $name => $step) {
            $this->step($name, function () use (&$result, $name, $step): void {
                $count = $step();
                $this->em->flush();
                $result[$name] = $count;
            });
        }
        $this->step('audit_entry', function () use ($result): void {
            $this->audit->system('maintenance.run', null, $result + ([] === $this->failed ? [] : ['failed_steps' => $this->failed]));
            $this->em->flush();
        });
        // Seal everything up to now (including the entry above), publish today's head and check the
        // whole chain against every head published so far.
        $this->step('audit_head', $this->publishAuditHead(...));
        $this->step('audit_verification', function (): void {
            $this->verifyAuditChain();
        });
        // Daily, so uptime charts, check histories and audit heads on the website stay current.
        $this->step('website', function (): void {
            $this->site->build();
        });
        if ([] === $this->failed) {
            // Only a complete run counts: app:monitor raises an alarm when this gets old.
            $this->state->set(SystemStateStore::LAST_MAINTENANCE, $now->format(\DATE_ATOM));
            $this->em->flush();
        }

        return $result;
    }

    /**
     * @return list<string> the steps of the last run that failed
     */
    public function failedSteps(): array
    {
        return $this->failed;
    }

    /**
     * @param \Closure(): void $work
     */
    private function step(string $name, \Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->failed[] = $name;
            $this->logger->error('A step of the daily maintenance failed; the others still run.', ['step' => $name, 'exception' => $e]);
            if (!$this->em->isOpen()) {
                $this->doctrine->resetManager();
            }
            $this->em->clear();
        }
    }

    private function updateFairness(): int
    {
        $fairness = $this->fairness->recompute();
        $this->state->set(SystemStateStore::FAIRNESS, (string) json_encode(array_intersect_key($fairness, array_flip(['window_days', 'total_new_accounts', 'featured', 'hhi', 'top_share', 'top3_share']))));

        return (int) round($fairness['hhi'] * 1000);
    }

    private function publishAuditHead(): void
    {
        $this->auditChain->seal(true);
        $head = null;
        try {
            $head = $this->auditChain->publishHead();
        } catch (AuditHeadConflict $e) {
            $this->logger->critical('Today\'s audit head conflicts with the one already published.', ['exception' => $e]);
            $this->notifier->curators('The audit log does not match its published head', $e->getMessage()."\n\nThis is expected once if the operator restored the database from a backup today; the next head is published tomorrow. If nobody did, treat it as a security incident: the audit log was changed.");
        }
        if (null !== $head) {
            $this->mirror->pushFile('transparency/audit/'.$head->day.'.json', $head->envelope, 'Audit chain head '.$head->day.' (entry '.$head->seq.')');
        }
    }

    /**
     * @return array{ok: bool, entries: int, heads_checked: int, error: ?string}
     */
    public function verifyAuditChain(): array
    {
        $result = $this->auditChain->verify();
        $this->state->set(SystemStateStore::AUDIT_VERIFICATION, (string) json_encode($result + ['at' => $this->clock->now()->format(\DATE_ATOM)]));
        $this->em->flush();
        if (!$result['ok']) {
            $this->logger->critical('The audit hash chain does not verify.', $result);
            $this->notifier->curators('ALERT: the audit log was changed', "The daily check of the audit hash chain failed:\n\n".$result['error']."\n\nThe audit log may have been tampered with. Treat this as a security incident.");
        }

        return $result;
    }

    private function aggregateHeartbeats(\DateTimeImmutable $now): int
    {
        // Whole days only, so a day is never aggregated twice.
        $cutoff = $now->modify('-'.$this->settings->int('heartbeat_retention_days').' days')->setTime(0, 0);

        return $this->connection->transactional(function (Connection $c) use ($cutoff): int {
            $c->executeStatement(
                'INSERT INTO heartbeat_daily (server_id, day, heartbeats, min_available_accounts, max_approval_backlog, max_users_active_month, federation_failures)
                 SELECT server_id, DATE(received_at), COUNT(*), MIN(available_accounts), MAX(approval_backlog), MAX(users_active_month),
                        SUM(CASE WHEN federation_ok THEN 0 ELSE 1 END)
                 FROM heartbeat WHERE received_at < ? GROUP BY server_id, DATE(received_at)',
                [$cutoff], [Types::DATETIME_IMMUTABLE],
            );

            return (int) $c->executeStatement('DELETE FROM heartbeat WHERE received_at < ?', [$cutoff], [Types::DATETIME_IMMUTABLE]);
        });
    }

    private function purgeExpiredEnrolments(\DateTimeImmutable $now): int
    {
        return (int) $this->em->createQueryBuilder()
            ->delete(PendingEnrolment::class, 'p')
            ->where('p.expiresAt < :now')
            ->setParameter('now', $now)
            ->getQuery()->execute();
    }

    private function purgeAdminContacts(\DateTimeImmutable $now): int
    {
        $before = $now->modify('-'.$this->settings->int('admin_contact_retention_days').' days');
        $count = 0;
        foreach ($this->em->getRepository(Server::class)->findBy(['state' => [ServerState::Withdrawn, ServerState::Delisted, ServerState::Rejected]]) as $server) {
            $left = $server->withdrawnAt ?? $server->delistedAt ?? $server->rejectedAt;
            if (null !== $server->adminEmail && null !== $left && $left < $before) {
                $server->adminEmail = null;
                $server->abuseTestMailSentTo = null;
                ++$count;
            }
        }

        return $count;
    }

    private function purgeReporterContacts(\DateTimeImmutable $now): int
    {
        return (int) $this->em->createQueryBuilder()
            ->update(Complaint::class, 'c')
            ->set('c.reporterEmail', 'NULL')
            ->where('c.reporterEmail IS NOT NULL AND c.closedAt IS NOT NULL AND c.closedAt < :before')
            ->setParameter('before', $now->modify('-'.$this->settings->int('reporter_contact_retention_days').' days'))
            ->getQuery()->execute();
    }

    private function purgeInvites(\DateTimeImmutable $now): int
    {
        return (int) $this->em->createQueryBuilder()
            ->delete(CuratorInvite::class, 'i')
            ->where('i.expiresAt < :before')
            ->setParameter('before', $now->modify('-30 days'))
            ->getQuery()->execute();
    }

    /**
     * Not with the schema manager: it does not see the tables that schema_filter hides.
     */
    private function tableExists(string $table): bool
    {
        try {
            $this->connection->fetchOne('SELECT 1 FROM '.$table.' WHERE 1 = 0');

            return true;
        } catch (TableNotFoundException) {
            return false;
        }
    }

    private function purgeFailedMails(\DateTimeImmutable $now): int
    {
        // The table belongs to the database transport, which the tests do not use.
        if (!$this->tableExists('messenger_messages')) {
            return 0;
        }

        return (int) $this->connection->executeStatement(
            "DELETE FROM messenger_messages WHERE queue_name = 'failed_mail' AND created_at < ?",
            [$now->modify('-14 days')],
            [Types::DATETIME_IMMUTABLE],
        );
    }

    /**
     * Counters of the rate limiter. The cache only drops a row when the same key is read again, and
     * the key is a hash of an IP address, so most rows would stay for ever.
     */
    private function purgeRateLimits(\DateTimeImmutable $now): int
    {
        if (!$this->tableExists('cache_items')) {
            return 0; // the tests keep the cache in memory
        }

        return (int) $this->connection->executeStatement(
            'DELETE FROM cache_items WHERE item_lifetime IS NOT NULL AND item_lifetime + item_time <= ?', [$now->getTimestamp()], [Types::INTEGER],
        );
    }

    /**
     * Expired sessions. PHP's own garbage collection is switched off in the packages of Debian and
     * others, and it would only run by chance.
     */
    private function purgeSessions(\DateTimeImmutable $now): int
    {
        if (!$this->tableExists('sessions')) {
            return 0;
        }

        // Despite its name, sess_lifetime is the time the session expires.
        return (int) $this->connection->executeStatement('DELETE FROM sessions WHERE sess_lifetime < ?', [$now->getTimestamp()], [Types::INTEGER]);
    }

    /**
     * Every build for a while, then the last one of each day, then none. The latest build of each
     * list always stays, and so does every key set: the audit heads are verified with their keys.
     */
    private function purgeListBuilds(\DateTimeImmutable $now): int
    {
        $keys = ListName::Keys->value;
        $expired = (int) $this->connection->executeStatement(
            'DELETE FROM list_build WHERE issued_at < ? AND list <> ? AND id NOT IN (SELECT id FROM (SELECT MAX(id) AS id FROM list_build GROUP BY list) latest)',
            [$now->modify('-'.$this->settings->int('list_build_retention_days').' days'), $keys],
            [Types::DATETIME_IMMUTABLE, Types::STRING],
        );
        $before = $now->modify('-'.$this->settings->int('list_build_full_days').' days')->setTime(0, 0);

        return $expired + (int) $this->connection->executeStatement(
            'DELETE FROM list_build WHERE issued_at < ? AND list <> ? AND id NOT IN (SELECT id FROM (SELECT MAX(id) AS id FROM list_build GROUP BY list, DATE(issued_at)) last_of_day)',
            [$before, $keys],
            [Types::DATETIME_IMMUTABLE, Types::STRING],
        );
    }
}
