<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Service\DirectorySettings;
use App\Tests\Support\ConsoleBrowsing;
use App\Tests\Support\FunctionalTestCase;

/**
 * Console sessions end after a period without activity and after an absolute lifetime, however
 * active the curator is (concept 13.4).
 */
final class ConsoleSessionTimeoutTest extends FunctionalTestCase
{
    use ConsoleBrowsing;

    private int $idleSeconds;
    private int $absoluteSeconds;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createCurator('alice@nextcloud.test');
        $settings = static::getContainer()->get(DirectorySettings::class);
        $this->idleSeconds = 60 * $settings->int('session_idle_minutes');
        $this->absoluteSeconds = 3600 * $settings->int('session_absolute_hours');
    }

    public function testActivityJustInsideTheIdleLimitKeepsTheSession(): void
    {
        $this->signInAs('alice@nextcloud.test');
        for ($i = 0; $i < 3; ++$i) {
            $this->clock->sleep($this->idleSeconds);
            $this->page('/console');
        }
    }

    public function testAnIdleSessionEndsAndTheNextPageNeedsANewSignIn(): void
    {
        $this->signInAs('alice@nextcloud.test');
        $this->page('/console/servers');
        $this->clock->sleep($this->idleSeconds + 1);

        $this->client->request('GET', self::$base.'/console/servers');
        self::assertResponseRedirects('/console/login?expired=1');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main .flash-info', 'Your session ended. Please sign in again.');
        self::assertCount(1, $crawler->filter('form[data-passkey-get]'), 'the sign-in form is shown');

        // The session is gone: the console asks for a sign-in again, without a timeout notice.
        $this->client->request('GET', self::$base.'/console/servers');
        self::assertResponseRedirects();
        self::assertSame('/console/login', parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_PATH));
        self::assertStringNotContainsString('expired', (string) $this->client->getResponse()->headers->get('Location'));

        $this->consoleLogin('alice@nextcloud.test');
        self::assertResponseRedirects();
        $this->page('/console');
    }

    public function testAnActiveSessionEndsAfterTheAbsoluteLifetime(): void
    {
        $this->signInAs('alice@nextcloud.test');
        $step = $this->idleSeconds - 60;
        $elapsed = 0;
        while ($elapsed + $step <= $this->absoluteSeconds) {
            $this->clock->sleep($step);
            $elapsed += $step;
            $this->page('/console');
        }
        // Still within the lifetime at exactly its end ...
        $this->clock->sleep($this->absoluteSeconds - $elapsed);
        $this->page('/console');

        // ... but one second later the session ends, although the curator was never idle.
        $this->clock->sleep(1);
        $this->client->request('GET', self::$base.'/console');
        self::assertResponseRedirects('/console/login?expired=1');
        $this->client->request('GET', self::$base.'/console');
        self::assertResponseRedirects();
        self::assertSame('/console/login', parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_PATH));
    }

    public function testAnExpiredSessionCannotPostAnything(): void
    {
        $this->signInAs('alice@nextcloud.test');
        $token = $this->consoleToken();
        $this->clock->sleep($this->idleSeconds + 1);

        $this->post('/console/lists/rebuild', [], $token);
        self::assertResponseRedirects('/console/login?expired=1');
        self::assertSame([], $this->audit('list.rebuild_requested'));
    }
}
