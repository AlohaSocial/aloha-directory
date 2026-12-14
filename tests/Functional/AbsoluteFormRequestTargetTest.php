<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\FunctionalTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request that reaches the directory with an absolute-form request target (RFC 9112 3.2.2,
 * "GET https://host/path HTTP/1.1", as some proxies send it) verifies against its path: the signed
 * @path never includes the scheme and authority.
 */
final class AbsoluteFormRequestTargetTest extends FunctionalTestCase
{
    private const PATH = '/api/v1/servers/social.example.org/status';

    public function testASignatureOverThePathVerifiesForAnAbsoluteFormRequestTarget(): void
    {
        $fake = $this->enrolServer('social.example.org');
        $this->clock->sleep(1);
        $vars = $fake->signedServerVars('GET', self::PATH, '', $this->clock->now()->getTimestamp(), 'directory.test-aloha.social');

        $response = $this->handle('https://directory.test-aloha.social'.self::PATH, $vars);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('social.example.org', json_decode((string) $response->getContent(), true)['domain']);
    }

    public function testTheAuthorityOfAnAbsoluteFormRequestTargetIsNotPartOfThePath(): void
    {
        $fake = $this->enrolServer('social.example.org');
        $this->clock->sleep(1);
        // Signed over the whole target as if it were the path: the directory's @path is only the path.
        $vars = $fake->signedServerVars('GET', 'https://directory.test-aloha.social'.self::PATH, '', $this->clock->now()->getTimestamp(), 'directory.test-aloha.social');

        $response = $this->handle('https://directory.test-aloha.social'.self::PATH, $vars);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('bad_signature', json_decode((string) $response->getContent(), true)['error']);
    }

    /**
     * @param array<string, string> $vars
     */
    private function handle(string $requestTarget, array $vars): Response
    {
        $request = Request::create('https://directory.test-aloha.social'.self::PATH, 'GET', [], [], [], $vars);
        // The test client always sends origin-form; set the raw request target as the web server reports it.
        // (Symfony normalises REQUEST_URI to the path while routing, before the signature is checked.)
        $request->server->set('REQUEST_URI', $requestTarget);

        return $this->client->getKernel()->handle($request);
    }
}
