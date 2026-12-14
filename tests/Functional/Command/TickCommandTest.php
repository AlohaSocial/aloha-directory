<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Tests\Support\ConsoleCommandTestCase;
use Symfony\Component\Lock\LockFactory;

/**
 * app:tick runs every minute from cron: a run that finds the previous one still busy is quiet,
 * unless asked to be verbose.
 */
final class TickCommandTest extends ConsoleCommandTestCase
{
    public function testASkippedTickSaysSoOnlyInVerboseMode(): void
    {
        $lock = static::getContainer()->get(LockFactory::class)->createLock('aloha-directory-tick', 300);
        self::assertTrue($lock->acquire());
        try {
            self::assertSame([0, ''], $this->console('app:tick'));
            self::assertSame([0, 'Another tick is still running; skipped.'], $this->console('app:tick', verbose: true));
        } finally {
            $lock->release();
        }
    }
}
