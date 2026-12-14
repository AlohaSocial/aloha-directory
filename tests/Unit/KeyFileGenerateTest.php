<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Crypto\KeyFile;
use PHPUnit\Framework\TestCase;

/**
 * app:keys:generate in a directory that does not exist fails with a clear message instead of
 * printing a public key whose secret was never written.
 */
final class KeyFileGenerateTest extends TestCase
{
    public function testGeneratingIntoAMissingDirectoryFailsAndRestoresTheUmask(): void
    {
        $path = sys_get_temp_dir().'/aloha-missing-'.bin2hex(random_bytes(6)).'/list.key';
        $umask = umask();
        $warnings = [];
        // fopen() warns before it returns false; the warning goes to the log in production.
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, \E_WARNING);
        try {
            KeyFile::generate($path);
            self::fail('A key was reported as written.');
        } catch (\RuntimeException $e) {
            self::assertSame(\sprintf('Cannot create key file "%s".', $path), $e->getMessage());
        } finally {
            restore_error_handler();
        }

        self::assertCount(1, $warnings);
        self::assertStringContainsString('No such file or directory', $warnings[0]);
        self::assertFileDoesNotExist($path);
        self::assertSame($umask, umask());
    }
}
