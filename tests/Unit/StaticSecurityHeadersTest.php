<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\EventSubscriber\SecurityHeadersSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The web server sends the security headers for static files. Its configurations must not fall
 * behind what the application sends for its own pages.
 */
final class StaticSecurityHeadersTest extends TestCase
{
    #[DataProvider('configurations')]
    public function testTheWebServerSendsTheHeadersOfTheApplication(string $file): void
    {
        $response = new Response();
        (new SecurityHeadersSubscriber())->__invoke(new ResponseEvent($this->createStub(HttpKernelInterface::class), Request::create('https://directory.example.org/'), HttpKernelInterface::MAIN_REQUEST, $response));
        $config = (string) file_get_contents(__DIR__.'/../../'.$file);
        foreach (['Content-Security-Policy', 'X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy', 'Cross-Origin-Opener-Policy', 'Strict-Transport-Security'] as $name) {
            $value = $response->headers->get($name);
            self::assertNotNull($value, $name);
            self::assertStringContainsString($name.' "'.$value.'"', $config, "{$file}: {$name}");
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function configurations(): iterable
    {
        yield 'nginx' => ['docker/nginx-snippets/security-headers.conf'];
        yield 'Apache' => ['docs/apache.conf'];
    }
}
