<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Curation\CurationException;
use App\Entity\Curator;
use App\Entity\CuratorPasskey;
use App\Security\CuratorAccounts;
use App\Security\Passkeys;
use App\Security\RecoveryCodes;
use App\Tests\Support\ConsoleBrowsing;
use App\Tests\Support\FunctionalTestCase;
use App\Tests\Support\SoftAuthenticator;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Registering passkeys: only valid attestations for this origin, each credential once, a limited
 * number per curator, and only with the right password.
 */
final class PasskeyRegistrationTest extends FunctionalTestCase
{
    use ConsoleBrowsing;

    private const PASSWORD = 'correct horse battery staple';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createCurator('alice@nextcloud.test');
    }

    public function testAPasskeyMadeForAnotherSiteIsNotRegistered(): void
    {
        $this->consoleLogin('alice@nextcloud.test');
        $this->addPasskey(new SoftAuthenticator('https://directory.evil.test'), 'Phished key');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main > .flash-error', 'The passkey could not be registered. Please try again.');
        $this->assertPasskeys(['Test key']);
        self::assertEmailCount(0);
        self::assertSame([], $this->audit('curator.passkey_added'));
    }

    public function testTheSamePasskeyCannotBeRegisteredTwice(): void
    {
        $this->consoleLogin('alice@nextcloud.test');
        $this->addPasskey($this->authenticators['alice@nextcloud.test'], 'Same key again');
        self::assertSelectorTextContains('main > .flash-error', 'This passkey is registered already.');
        $this->assertPasskeys(['Test key']);
        self::assertSame([], $this->audit('curator.passkey_added'));

        // Nor for another account: an invitee cannot take over Alice's passkey.
        $this->client->getCookieJar()->clear();
        $url = static::getContainer()->get(CuratorAccounts::class)->invite(null, 'carol@nextcloud.test', 'Carol', false);
        $form = $this->client->request('GET', $url)->filter('form[data-passkey-create]');
        $this->client->submit($form->form([
            'password' => 'a long and good passphrase', 'password_repeat' => 'a long and good passphrase', 'passkey_name' => 'Laptop',
            'attestation' => $this->authenticators['alice@nextcloud.test']->create((string) $form->attr('data-passkey-create')),
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main .flash-error', 'This passkey is registered already.');
        self::assertNull($this->em->getRepository(Curator::class)->findOneBy(['email' => 'carol@nextcloud.test']));
        $this->assertPasskeys(['Test key']);
    }

    public function testACuratorCanHaveAtMostTenPasskeys(): void
    {
        $alice = $this->curator('alice@nextcloud.test');
        $passkeys = static::getContainer()->get(Passkeys::class);
        for ($i = 2; $i <= Passkeys::MAX_PER_CURATOR; ++$i) {
            $session = new Session(new MockArraySessionStorage());
            $options = $passkeys->creationOptions($session, 'test', (string) $alice->webauthnUserHandle, $alice->email, $alice->displayName);
            $this->em->persist($passkeys->register($session, 'test', (new SoftAuthenticator())->create($options), $alice, 'Key '.$i));
            $this->em->flush();
            $this->clock->sleep(1);
        }

        $this->consoleLogin('alice@nextcloud.test');
        $this->addPasskey(new SoftAuthenticator(), 'Eleventh');
        self::assertSelectorTextContains('main > .flash-error', 'You can register at most 10 passkeys.');
        self::assertCount(Passkeys::MAX_PER_CURATOR, $this->em->getRepository(CuratorPasskey::class)->findAll());
        self::assertSame([], $this->audit('curator.passkey_added'));
        self::assertEmailCount(0);
    }

    public function testAddingAPasskeyWithAWrongPasswordIsRefusedAndCountsAsAGuess(): void
    {
        $alice = $this->curator('alice@nextcloud.test');
        $codes = static::getContainer()->get(RecoveryCodes::class)->regenerate($alice);
        $this->em->flush();
        $this->consoleLogin('alice@nextcloud.test');

        // A wrong password with a valid recovery code: refused, and the code is not used up.
        $this->addPasskey(new SoftAuthenticator(), 'Attacker key', 'wrong password', recoveryCode: $codes[0]);
        self::assertSelectorTextContains('main > .flash-error', 'The password, passkey or recovery code is not correct.');
        $this->assertPasskeys(['Test key']);
        self::assertCount(10, $this->curator('alice@nextcloud.test')->recoveryCodes);

        $token = $this->consoleToken();
        for ($i = 2; $i <= 20; ++$i) {
            $this->post('/console/account', ['form' => 'add_passkey', 'password' => 'guess '.$i, 'name' => 'x'], $token);
            self::assertSelectorTextContains('main > .flash-error', 'not correct');
        }
        // The 21st attempt is refused even with the right password and passkey.
        $this->addPasskey(new SoftAuthenticator(), 'Too late');
        self::assertSelectorTextContains('main > .flash-error', 'Too many attempts. Please wait an hour and try again.');
        $this->assertPasskeys(['Test key']);
        self::assertSame([], $this->audit('curator.passkey_added'));
        self::assertEmailCount(0);
    }

    public function testMalformedStoredOptionsCountAsMissing(): void
    {
        $alice = $this->curator('alice@nextcloud.test');
        $passkeys = static::getContainer()->get(Passkeys::class);
        $session = new Session(new MockArraySessionStorage());
        $attestation = (new SoftAuthenticator())->create($passkeys->creationOptions($session, 'test', (string) $alice->webauthnUserHandle, $alice->email, $alice->displayName));
        $assertion = $this->authenticators['alice@nextcloud.test']->get($passkeys->requestOptions($session, 'login'));

        foreach (['{"challenge":', '"a string"', '{"rp":{"id":5}}'] as $broken) {
            $now = $this->clock->now()->getTimestamp();
            $session->set('_aloha_webauthn.test', ['json' => $broken, 'at' => $now]);
            try {
                $passkeys->register($session, 'test', $attestation, $alice, 'Key');
                self::fail('registered with stored options '.$broken);
            } catch (CurationException $e) {
                self::assertSame('The passkey could not be registered. Please try again.', $e->getMessage());
            }
            $session->set('_aloha_webauthn.login', ['json' => $broken, 'at' => $now]);
            self::assertFalse($passkeys->verify($session, 'login', $assertion, $alice), 'verified with stored options '.$broken);
            self::assertFalse($session->has('_aloha_webauthn.login'), 'the broken options are removed');
        }
        self::assertCount(1, $passkeys->passkeysOf($alice));
    }

    public function testMalformedResponseJsonIsRefused(): void
    {
        $alice = $this->curator('alice@nextcloud.test');
        $passkeys = static::getContainer()->get(Passkeys::class);
        $session = new Session(new MockArraySessionStorage());
        foreach (['{"id":', '[1, 2', '{"id": "x", "type": "public-key"}'] as $broken) {
            $passkeys->creationOptions($session, 'test', (string) $alice->webauthnUserHandle, $alice->email, $alice->displayName);
            try {
                $passkeys->register($session, 'test', $broken, $alice, 'Key');
                self::fail('registered from '.$broken);
            } catch (CurationException $e) {
                self::assertSame('The passkey could not be registered. Please try again.', $e->getMessage());
            }
        }
        self::assertCount(1, $passkeys->passkeysOf($alice));

        // At sign-in, a broken passkey answer is a failed sign-in, not an error.
        $crawler = $this->client->request('GET', self::$base.'/console/login');
        $this->client->submit($crawler->filter('form[data-passkey-get]')->form(['email' => 'alice@nextcloud.test', 'password' => self::PASSWORD, 'passkey' => '{"id":']));
        self::assertResponseRedirects('/console/login');
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->audit('curator.login'));
    }

    /**
     * Submits the "add passkey" form of the account page, confirmed with Alice's passkey (or a recovery code).
     */
    private function addPasskey(SoftAuthenticator $new, string $name, string $password = self::PASSWORD, string $recoveryCode = ''): void
    {
        $form = $this->page('/console/account')->filter('form[data-passkey-create]');
        self::assertCount(1, $form);
        $values = [
            'name' => $name,
            'password' => $password,
            'attestation' => $new->create((string) $form->attr('data-passkey-create')),
        ];
        if ('' === $recoveryCode) {
            $values['passkey'] = $this->authenticators['alice@nextcloud.test']->get((string) $form->attr('data-passkey-get'));
        } else {
            $values['recovery_code'] = $recoveryCode;
        }
        $this->client->submit($form->form(), $values);
    }

    /**
     * @param list<string> $names
     */
    private function assertPasskeys(array $names): void
    {
        $stored = array_map(static fn (CuratorPasskey $p): string => $p->name, $this->em->getRepository(CuratorPasskey::class)->findBy([], ['id' => 'ASC']));
        self::assertSame($names, $stored);
    }
}
