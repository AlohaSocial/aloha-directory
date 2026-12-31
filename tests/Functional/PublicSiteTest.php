<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\FakeAlohaServer;
use App\Tests\Support\Fixtures;
use App\Tests\Support\FunctionalTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Process\Process;

/**
 * What visitors of the website see: names instead of codes, search, and the way to the report form.
 */
final class PublicSiteTest extends FunctionalTestCase
{
    public function testLanguagesAndCountriesAreShownByName(): void
    {
        $this->publish(['a.example.org' => ['Alpha', ['sv', 'de'], 'CH'], 'b.example.org' => ['Beta', ['pt-BR'], 'AT']]);
        $index = $this->sitePage('index.html');

        self::assertSame(['All languages', 'Brazilian Portuguese', 'German', 'Swedish'], $index->filter('#filter-language option')->each(static fn (Crawler $o): string => $o->text()));
        self::assertSame(['', 'pt-BR', 'de', 'sv'], $index->filter('#filter-language option')->each(static fn (Crawler $o): string => (string) $o->attr('value')));
        self::assertSame(['All countries', 'Austria', 'Switzerland'], $index->filter('#filter-country option')->each(static fn (Crawler $o): string => $o->text()));
        self::assertStringContainsString('Swedish, German', $index->filter('#server-list')->text());
        $page = $this->sitePage('servers/a.example.org/index.html')->filter('main')->text();
        self::assertStringContainsString('Swedish, German', $page);
        self::assertStringContainsString('Switzerland', $page);
        self::assertSame(['sv', 'de'], $this->publishedList('servers')['entries'][0]['languages'], 'the signed list keeps the codes');
    }

    public function testEveryServerSaysWhetherItSupportsBluesky(): void
    {
        $this->publish(['a.example.org' => ['Alpha', ['de'], 'DE'], 'b.example.org' => ['Beta', ['de'], 'DE']]);
        $server = $this->server('a.example.org');
        $server->profile = ['atproto' => ['enabled' => true, 'handle_example' => 'alice.a.example.org']] + (array) $server->profile;
        $server->atprotoVerified = true;
        $this->em->flush();
        $this->clock->sleep(60);
        $this->tick(true);

        $index = $this->sitePage('index.html');
        self::assertSame(['yes', 'no'], $index->filter('.server-card')->each(static fn (Crawler $c): string => (string) $c->attr('data-bluesky')));
        self::assertSame(['', 'yes', 'no'], $index->filter('#filter-bluesky option')->each(static fn (Crawler $o): string => (string) $o->attr('value')));
        self::assertCount(1, $index->filter('.badge-bluesky'));
        self::assertStringContainsString('alice.a.example.org', $this->sitePage('servers/a.example.org/index.html')->filter('[aria-labelledby="h-bluesky"]')->text());
        self::assertStringContainsString('Not supported', $this->sitePage('servers/b.example.org/index.html')->filter('[aria-labelledby="h-bluesky"]')->text());
    }

    public function testTheReportLinkNamesTheServer(): void
    {
        $this->publish(['a.example.org' => ['Alpha', ['de'], 'DE']]);
        $link = $this->sitePage('servers/a.example.org/index.html')->filter('.report-hint a');
        self::assertSame('/report?domain=a.example.org', $link->attr('href'));
        $this->client->request('GET', 'https://directory.test-aloha.social'.$link->attr('href'));
        self::assertInputValueSame('domain', 'a.example.org');
    }

    public function testTheSearchFieldNeedsAndFindsItsScript(): void
    {
        $this->publish(['a.example.org' => ['Alpha', ['de'], 'DE']]);
        $index = $this->sitePage('index.html');
        self::assertNotNull($index->filter('#server-filters')->attr('hidden'), 'without JavaScript there is no search field that does nothing');
        self::assertCount(1, $index->filter('#server-filters input[type="search"]#filter-search'));
        self::assertCount(1, $index->filter('label[for="filter-search"]'));
    }

    public function testTheScriptFiltersTheCards(): void
    {
        $process = new Process(['node', 'tests/js/site-filter.test.mjs'], static::getContainer()->getParameter('kernel.project_dir'));
        $process->run();
        if (127 === $process->getExitCode()) {
            self::markTestSkipped('node is not installed');
        }
        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }

    /**
     * @param array<string, array{string, list<string>, string}> $servers domain => name, languages, hosting country
     */
    private function publish(array $servers): void
    {
        $this->installKeySet();
        foreach ($servers as $domain => [$name, $languages, $country]) {
            $fake = $this->enrolServer($domain);
            $this->sendProfile($fake, $name, $languages, $country);
            $this->listServer($fake);
        }
        $this->tick();
    }

    /**
     * @param list<string> $languages
     */
    private function sendProfile(FakeAlohaServer $fake, string $name, array $languages, string $country): void
    {
        $profile = Fixtures::profile($fake->domain);
        $profile['identity']['name'] = $name;
        $profile['audience']['languages'] = $languages;
        $profile['jurisdiction']['hosting_country'] = $country;
        $this->clock->sleep(1);
        $this->api('PUT', "/api/v1/servers/{$fake->domain}/profile", $profile, $fake);
    }

    private function sitePage(string $path): Crawler
    {
        return new Crawler((string) file_get_contents(static::getContainer()->getParameter('kernel.project_dir').'/var/test-output/'.$path));
    }
}
