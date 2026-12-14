<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Lists\KeySetService;
use App\Repository\ListBuildRepository;
use App\Service\DirectorySettings;
use App\Site\ServerHistory;
use App\Site\SiteBuilder;
use App\Tests\Support\FunctionalTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;

/**
 * The website's assets are copied from public/assets into the output directory, except when the
 * output directory is public/ itself (the web server serves the site from the app's public/).
 */
final class SiteAssetsTest extends FunctionalTestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectDir = static::getContainer()->getParameter('kernel.project_dir').'/var/site-assets-test-'.bin2hex(random_bytes(6));
        mkdir($this->projectDir.'/public/assets', 0o700, true);
        file_put_contents($this->projectDir.'/public/assets/site.css', 'body { color: black; }');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
        parent::tearDown();
    }

    public function testAssetsAreNotCopiedOntoThemselvesWhenTheSiteIsRenderedIntoPublic(): void
    {
        $asset = $this->projectDir.'/public/assets/site.css';
        $inode = fileinode($asset);

        $written = $this->siteBuilder($this->projectDir.'/public')->build();

        self::assertContains('index.html', $written);
        self::assertFileExists($this->projectDir.'/public/index.html');
        clearstatcache();
        self::assertSame($inode, fileinode($asset), 'the asset was not rewritten');
        self::assertSame(['site.css'], array_values(array_diff(scandir($this->projectDir.'/public/assets') ?: [], ['.', '..'])), 'no temporary files left behind');
    }

    public function testAssetsAreCopiedIntoASeparateOutputDirectory(): void
    {
        $this->siteBuilder($this->projectDir.'/site')->build();

        self::assertFileEquals($this->projectDir.'/public/assets/site.css', $this->projectDir.'/site/assets/site.css');
    }

    private function siteBuilder(string $outputDir): SiteBuilder
    {
        $container = static::getContainer();

        return new SiteBuilder(
            $container->get(Environment::class),
            $container->get(ListBuildRepository::class),
            $container->get(KeySetService::class),
            $this->em,
            new DirectorySettings('https://directory.test-aloha.social', 'aloha', '0.27.0', $outputDir, null, null),
            $this->clock,
            $container->get(ServerHistory::class),
            $this->projectDir,
        );
    }
}
