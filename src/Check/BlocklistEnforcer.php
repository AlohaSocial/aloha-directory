<?php

declare(strict_types=1);

namespace App\Check;

use App\Entity\BlockedDomain;
use App\Entity\Server;
use App\Entity\ServerCheck;
use App\Enum\ServerState;
use App\Repository\ServerRepository;
use App\Service\Blocklist;
use App\Service\DirectorySettings;
use App\Service\ServerLifecycle;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Applies a changed block list to the listed servers at once. The hourly check would need two runs,
 * and until then the console says "blocked" while the lists go on recommending the server.
 */
final class BlocklistEnforcer
{
    public function __construct(
        private readonly ServerRepository $servers,
        private readonly Blocklist $blocklist,
        private readonly ServerLifecycle $lifecycle,
        private readonly EntityManagerInterface $em,
        private readonly DirectorySettings $settings,
        private readonly ClockInterface $clock,
    ) {
    }

    public static function message(BlockedDomain $block): string
    {
        return \sprintf('Blocked by "%s" (%s): %s', $block->source, $block->domain, $block->reason);
    }

    /**
     * @param string|null $domain only servers on this domain or below it; null: every listed server
     *
     * @return list<string> the domains that were paused
     */
    public function enforce(?string $domain = null): array
    {
        $paused = [];
        // Paused ones too: a server that is offline must not return to the list with the block in place.
        foreach ($this->servers->findInStates(ServerState::Listed, ServerState::Paused) as $server) {
            if (null !== $domain && $server->domain !== $domain && !str_ends_with($server->domain, '.'.$domain)) {
                continue;
            }
            $block = $this->blocklist->match($server->domain);
            if (null === $block) {
                continue;
            }
            $this->lifecycle->underLock($server, function (Server $server) use ($block, &$paused): void {
                $check = $this->em->getRepository(ServerCheck::class)->findOneBy(['server' => $server, 'name' => Checks::BLOCKLIST]);
                if (null === $check) {
                    $check = new ServerCheck($server, Checks::BLOCKLIST, $this->clock->now());
                    $this->em->persist($check);
                }
                $check->recordCertainFailure(self::message($block), $this->clock->now(), $this->settings->int('check_failures_before_pause'));
                $this->em->flush();
                $wasListed = ServerState::Listed === $server->state;
                $this->lifecycle->evaluate($server);
                if ($wasListed && ServerState::Listed !== $server->state) {
                    $paused[] = $server->domain;
                }
            });
        }

        return $paused;
    }
}
