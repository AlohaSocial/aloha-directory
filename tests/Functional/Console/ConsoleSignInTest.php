<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Entity\Curator;
use App\Repository\CuratorRepository;
use App\Security\SecondFactor;
use App\Security\SecondFactorListener;
use App\Tests\Support\ConsoleBrowsing;
use App\Tests\Support\FunctionalTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Where a sign-in leads, and the parts of the sign-in that only other authenticators or user
 * types would reach.
 */
final class ConsoleSignInTest extends FunctionalTestCase
{
    use ConsoleBrowsing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createCurator('alice@nextcloud.test');
    }

    public function testASignedInCuratorOpeningTheSignInPageIsSentToTheQueue(): void
    {
        $this->signInAs('alice@nextcloud.test');
        $this->client->request('GET', self::$base.'/console/login');
        self::assertResponseRedirects('/console');
        self::assertCount(1, $this->audit('curator.login'), 'no second sign-in happened');
    }

    public function testAfterSignInTheCuratorIsSentToTheConsolePageFirstAskedFor(): void
    {
        $this->client->request('GET', self::$base.'/console/servers?state=listed');
        self::assertResponseRedirects();
        self::assertSame('/console/login', parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_PATH));

        $this->consoleLogin('alice@nextcloud.test');
        self::assertResponseRedirects(self::$base.'/console/servers?state=listed');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // The target is used once: the next sign-in goes to the queue.
        $this->client->getCookieJar()->clear();
        $this->consoleLogin('alice@nextcloud.test');
        self::assertResponseRedirects(self::$base.'/console');
    }

    public function testATargetOutsideTheConsoleIsIgnored(): void
    {
        foreach (['https://directory.test-aloha.social/api/v1/servers', 'https://directory.test-aloha.social/', '/lists/v1/servers.json'] as $target) {
            $this->client->getCookieJar()->clear();
            $this->client->request('GET', self::$base.'/console/login');
            $this->setSessionValue('_security.console.target_path', $target);

            $this->consoleLogin('alice@nextcloud.test');
            self::assertResponseRedirects(self::$base.'/console', null, $target);
        }
    }

    public function testThePasskeyCheckLeavesPassportsOfOtherAuthenticatorsAlone(): void
    {
        $container = static::getContainer();
        $listener = new SecondFactorListener($container->get(SecondFactor::class), $container->get(RequestStack::class));
        $loaded = false;
        $passport = new SelfValidatingPassport(new UserBadge('alice@nextcloud.test', static function () use (&$loaded): InMemoryUser {
            $loaded = true;

            return new InMemoryUser('alice@nextcloud.test', null);
        }));

        $listener(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));

        self::assertFalse($loaded, 'without a second-factor badge the user is not even loaded');
    }

    public function testPasswordUpgradesOnlyApplyToCurators(): void
    {
        $repository = static::getContainer()->get(CuratorRepository::class);
        $alice = $this->curator('alice@nextcloud.test');
        $hash = $alice->passwordHash;
        $alice->displayName = 'Not saved';

        $repository->upgradePassword(new InMemoryUser('alice@nextcloud.test', 'other-hash'), 'new-hash');

        self::assertSame($hash, $alice->passwordHash);
        $this->em->clear();
        $stored = $this->em->getRepository(Curator::class)->findOneBy(['email' => 'alice@nextcloud.test']);
        self::assertNotNull($stored);
        self::assertSame($hash, $stored->passwordHash);
        self::assertSame('Alice', $stored->displayName, 'nothing was flushed');

        // A curator's hash is replaced and saved.
        $repository->upgradePassword($stored, 'upgraded-hash');
        $this->em->clear();
        self::assertSame('upgraded-hash', $this->curator('alice@nextcloud.test')->passwordHash);
    }

    /**
     * Writes into the server-side session of the browser, as left behind by some earlier request.
     */
    private function setSessionValue(string $name, string $value): void
    {
        $cookie = $this->client->getCookieJar()->get('MOCKSESSID', '/', 'directory.test-aloha.social');
        self::assertNotNull($cookie, 'no session cookie');
        $session = static::getContainer()->get('session.factory');
        \assert($session instanceof SessionFactoryInterface);
        $session = $session->createSession();
        $session->setId($cookie->getValue());
        $session->start();
        $session->set($name, $value);
        $session->save();
    }
}
