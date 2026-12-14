<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Crypto\Base64Url;
use App\Crypto\Ed25519;
use App\Crypto\KeyFile;
use App\Crypto\KeyFileListSigner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * LIST_SIGNING_KEYS ("kid=/path[,kid2=/path]") is checked before any key file is read, and a
 * directory without a signing key refuses to sign instead of publishing unsigned lists.
 */
final class KeyFileListSignerTest extends TestCase
{
    #[DataProvider('malformed')]
    public function testMalformedConfigurationIsRefused(string $config): void
    {
        $signer = new KeyFileListSigner($config);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('LIST_SIGNING_KEYS must look like "kid=/path/to/key[,kid2=/path]".');
        $signer->sign('payload');
    }

    public static function malformed(): iterable
    {
        yield 'path without key id' => ['/etc/aloha/list.key'];
        yield 'empty path' => ['list-a='];
        yield 'empty key id' => ['=/etc/aloha/list.key'];
        yield 'key id with a space' => ['list a=/etc/aloha/list.key'];
        yield 'key id too long' => [str_repeat('k', 65).'=/etc/aloha/list.key'];
        yield 'second entry broken' => ['list-a=/etc/aloha/a.key,list-b'];
    }

    #[DataProvider('empty')]
    public function testNoConfiguredKeyIsRefused(string $config): void
    {
        $signer = new KeyFileListSigner($config);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No list signing key configured (LIST_SIGNING_KEYS).');
        $signer->publicKeys();
    }

    public static function empty(): iterable
    {
        yield 'empty' => [''];
        yield 'only separators and spaces' => [' , ,'];
    }

    public function testEveryConfiguredKeySigns(): void
    {
        $dir = sys_get_temp_dir().'/aloha-signer-test-'.bin2hex(random_bytes(6));
        mkdir($dir, 0o700);
        try {
            $publicA = KeyFile::generate($dir.'/a.key');
            $publicB = KeyFile::generate($dir.'/b.key');
            $signer = new KeyFileListSigner(" list-a={$dir}/a.key , list-b={$dir}/b.key ");

            self::assertSame(['list-a' => $publicA, 'list-b' => $publicB], $signer->publicKeys());
            $signatures = $signer->sign('payload');
            self::assertSame(['list-a', 'list-b'], array_column($signatures, 'kid'));
            self::assertTrue(Ed25519::verify(Base64Url::decode($signatures[1]['sig']), 'payload', $publicB));
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            rmdir($dir);
        }
    }
}
