<?php

declare(strict_types=1);

namespace App\Service;

use App\Audit\AuditChain;
use App\Entity\Server;
use App\Enum\ServerState;
use App\Lists\KeySetService;
use App\Lists\ListBuilder;
use App\Lists\MirrorPusher;
use App\Media\MediaFetcher;
use App\Repository\ServerRepository;
use App\Site\SiteBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The job that runs every minute (concept 13.2): time-based state rules, jobs for pending images,
 * list rebuilds, and — when a list changed — the static website and the Git mirror.
 *
 * A server that cannot be processed is logged and skipped, so one server never keeps the lists
 * from being published for all the others.
 */
final class Ticker
{
    public function __construct(
        private readonly ServerRepository $servers,
        private readonly ServerLifecycle $lifecycle,
        private readonly MediaFetcher $media,
        private readonly ListBuilder $lists,
        private readonly SiteBuilder $site,
        private readonly MirrorPusher $mirror,
        private readonly SystemStateStore $state,
        private readonly EntityManagerInterface $em,
        private readonly LockFactory $locks,
        private readonly AuditChain $auditChain,
        private readonly ManagerRegistry $doctrine,
        private readonly LoggerInterface $logger,
        private readonly KeySetService $keySets,
    ) {
    }

    /**
     * @return array{evaluated: int, failed: int, media: int, builds: list<string>, site: bool, mirror: bool, skipped: bool}
     *                                                                       failed: servers that were skipped because of an error;
     *                                                                       skipped: another tick was running
     */
    public function tick(bool $force = false, bool $renderSite = false): array
    {
        $lock = $this->locks->createLock('aloha-directory-tick', 300);
        if (!$lock->acquire()) {
            return ['evaluated' => 0, 'failed' => 0, 'media' => 0, 'builds' => [], 'site' => false, 'mirror' => true, 'skipped' => true];
        }
        try {
            // By id: after a failure the entity manager is a new one, and entities of the old one are stale.
            $ids = array_map(static fn (Server $s): ?int => $s->id, $this->servers->findInStates(ServerState::Listed, ServerState::Paused));
            $failed = 0;
            foreach ($ids as $id) {
                try {
                    $server = $this->servers->find($id);
                    if (null !== $server && $this->lifecycle->needsEvaluation($server)) {
                        $this->lifecycle->underLock($server, $this->lifecycle->evaluate(...));
                    }
                } catch (\Throwable $e) {
                    ++$failed;
                    $this->logger->error('The automatic rules could not be applied to a server; it was skipped.', ['server_id' => $id, 'exception' => $e]);
                    $this->recover();
                }
            }

            $lock->refresh();
            $media = 0;
            try {
                // The output directory was lost or moved: publish everything again, not only the lists.
                $restored = $this->keySets->restoreIfMissing();
                if ($restored || $force) {
                    $this->media->requeueMissing();
                    $this->auditChain->restoreMissingHeads();
                    $renderSite = $renderSite || $restored;
                }
                $media = $this->media->queuePending();
            } catch (\Throwable $e) {
                $this->logger->error('Pending images or missing files could not be processed.', ['exception' => $e]);
                $this->recover();
            }

            $lock->refresh();
            try {
                $builds = $this->lists->buildDue($force, $force ? 'manual' : 'change');
                $site = false;
                if ([] !== $builds || $renderSite) {
                    $this->site->build();
                    $site = true;
                }
                $lock->refresh();
                $mirror = $this->mirror->push($builds);
            } catch (\Throwable $e) {
                // Publishing failed: app:tick reports it, LAST_TICK stays old so app:monitor does too.
                // What happened so far still gets into the audit chain.
                $this->recover();
                $this->auditChain->seal();
                throw $e;
            }

            $this->state->set(SystemStateStore::LAST_TICK, (new \DateTimeImmutable())->format(\DATE_ATOM));
            $this->em->flush();
            $this->auditChain->seal();

            return [
                'evaluated' => \count($ids),
                'failed' => $failed,
                'media' => $media,
                'builds' => array_map(static fn ($b): string => $b->list.'#'.$b->serial, $builds),
                'site' => $site,
                'mirror' => $mirror,
                'skipped' => false,
            ];
        } finally {
            $lock->release();
        }
    }

    /** Doctrine closes the entity manager when a transaction fails; the rest of the run needs a new one. */
    private function recover(): void
    {
        if (!$this->em->isOpen()) {
            $this->doctrine->resetManager();
        }
        $this->em->clear();
    }
}
