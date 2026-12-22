<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Server;
use App\Media\MediaFetcher;
use App\Message\FetchMedia;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The minute job puts the images into the next list once their hashes are stored.
 */
#[AsMessageHandler]
final class FetchMediaHandler
{
    public function __construct(
        private readonly MediaFetcher $media,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function __invoke(FetchMedia $message): void
    {
        $server = $this->em->find(Server::class, $message->serverId);
        // Fetched by an earlier job, or the server left meanwhile.
        if (null === $server || null === $server->mediaPending || !$server->state->isActive()) {
            return;
        }
        $this->media->processServer($server);
    }
}
