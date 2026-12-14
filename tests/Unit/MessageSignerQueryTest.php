<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Crypto\Ed25519;
use App\Http\Signature\MessageSignatureVerifier;
use App\Http\Signature\MessageSigner;
use App\Http\Signature\ReplayGuard;
use App\Http\Signature\SignatureException;
use App\Http\Signature\StructuredFields;
use App\Tests\Support\TestKeys;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;

/**
 * The reference signer covers the query string of a request with @query, so a signed request with
 * a query verifies, and a changed query does not.
 */
final class MessageSignerQueryTest extends TestCase
{
    private const AUTHORITY = 'directory.aloha.social';
    private const PATH = '/api/v1/servers/social.example.org/status';

    private MockClock $clock;
    private string $secret;
    private string $public;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-13 12:00:00 UTC');
        [$this->secret, $this->public] = TestKeys::random();
    }

    public function testARequestWithAQueryIsSignedWithQueryAndVerifies(): void
    {
        $headers = $this->sign(self::PATH.'?since=2026-11-01&page=2');

        $covered = StructuredFields::parseDictionary($headers['Signature-Input'])['dir']['value'];
        self::assertSame(['@method', '@authority', '@path', '@query'], array_column($covered, 'value'));
        self::assertSame(Ed25519::fingerprint($this->public), $this->verify(self::PATH.'?since=2026-11-01&page=2', $headers));
    }

    public function testAChangedQueryFailsTheSignature(): void
    {
        $headers = $this->sign(self::PATH.'?since=2026-11-01&page=2');

        try {
            $this->verify(self::PATH.'?since=2026-11-01&page=3', $headers);
            self::fail('A request with a changed query was accepted.');
        } catch (SignatureException $e) {
            self::assertSame('bad_signature', $e->reason);
        }
    }

    public function testAnEmptyQueryIsStillCovered(): void
    {
        $headers = $this->sign(self::PATH.'?');

        self::assertContains('@query', array_column(StructuredFields::parseDictionary($headers['Signature-Input'])['dir']['value'], 'value'));
        self::assertSame(Ed25519::fingerprint($this->public), $this->verify(self::PATH.'?', $headers));
    }

    /**
     * @return array<string, string>
     */
    private function sign(string $pathAndQuery): array
    {
        return (new MessageSigner($this->secret, $this->public))->sign('GET', self::AUTHORITY, $pathAndQuery, '', $this->clock->now()->getTimestamp());
    }

    /**
     * @param array<string, string> $headers
     */
    private function verify(string $uri, array $headers): string
    {
        $server = ['REQUEST_URI' => $uri, 'HTTP_HOST' => self::AUTHORITY];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = Request::create('https://'.self::AUTHORITY.$uri, 'GET', [], [], [], $server);
        $public = $this->public;
        $guard = new class implements ReplayGuard {
            public function firstSeen(string $fingerprint, \DateTimeImmutable $expiresAt): bool
            {
                return true;
            }
        };

        return (new MessageSignatureVerifier(self::AUTHORITY, $this->clock, $guard))
            ->verify($request, '', static fn (string $keyId): ?string => $keyId === Ed25519::fingerprint($public) ? $public : null);
    }
}
