<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Fetch the pending logo and banner of one server (concept 8.1), in the background.
 */
final readonly class FetchMedia
{
    public function __construct(
        public int $serverId,
    ) {
    }
}
