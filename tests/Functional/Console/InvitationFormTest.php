<?php

declare(strict_types=1);

namespace App\Tests\Functional\Console;

use App\Entity\Curator;
use App\Entity\CuratorInvite;
use App\Entity\CuratorPasskey;
use App\Security\CuratorAccounts;
use App\Tests\Support\ConsoleBrowsing;
use App\Tests\Support\FunctionalTestCase;
use App\Tests\Support\SoftAuthenticator;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Accepting an invitation: a refused form creates nothing and leaves the invitation usable.
 */
final class InvitationFormTest extends FunctionalTestCase
{
    use ConsoleBrowsing;

    private const PASSWORD = 'a long and good passphrase';

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $url = static::getContainer()->get(CuratorAccounts::class)->invite(null, 'carol@nextcloud.test', 'Carol', false);
        $this->path = (string) parse_url($url, \PHP_URL_PATH);
    }

    public function testAFormWithABadCsrfTokenCreatesNothing(): void
    {
        $this->submitInvite(['_csrf_token' => 'forged']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main .flash-error', 'Your session expired. Please try again.');
        $this->assertNothingCreated();

        $this->submitInvite();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('ol.codes');
    }

    public function testDifferingPasswordsCreateNothing(): void
    {
        $this->submitInvite(['password_repeat' => self::PASSWORD.'!']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main .flash-error', 'The two passwords differ.');
        self::assertSelectorNotExists('ol.codes');
        $this->assertNothingCreated();

        $this->submitInvite();
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->em->getRepository(Curator::class)->findOneBy(['email' => 'carol@nextcloud.test']));
        self::assertCount(1, $this->audit('curator.enrolled'));
    }

    public function testOnlyAWellFormedTokenFindsTheInvitation(): void
    {
        $accounts = static::getContainer()->get(CuratorAccounts::class);
        $token = substr($this->path, \strlen('/console/invite/'));
        self::assertNotNull($accounts->findInvite($token));
        foreach ([strtoupper($token), $token."\n", substr($token, 1), $token.'0', '', str_replace(substr($token, 0, 1), 'g', $token)] as $malformed) {
            self::assertNull($accounts->findInvite($malformed), var_export($malformed, true));
        }
        // The route accepts only the exact form, too.
        $this->client->request('GET', self::$base.'/console/invite/'.strtoupper($token));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @param array<string, string> $override
     */
    private function submitInvite(array $override = []): Crawler
    {
        $crawler = $this->client->request('GET', self::$base.$this->path);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[data-passkey-create]');
        $values = $override + [
            'password' => self::PASSWORD,
            'password_repeat' => self::PASSWORD,
            'passkey_name' => 'Laptop',
            'attestation' => (new SoftAuthenticator())->create((string) $form->attr('data-passkey-create')),
        ];

        return $this->client->submit($form->form(), $values);
    }

    private function assertNothingCreated(): void
    {
        self::assertNull($this->em->getRepository(Curator::class)->findOneBy(['email' => 'carol@nextcloud.test']));
        self::assertSame([], $this->em->getRepository(CuratorPasskey::class)->findAll());
        self::assertSame([], $this->audit('curator.enrolled'));
        $invite = $this->em->getRepository(CuratorInvite::class)->findOneBy(['email' => 'carol@nextcloud.test']);
        self::assertNotNull($invite);
        self::assertNull($invite->usedAt);
    }
}
