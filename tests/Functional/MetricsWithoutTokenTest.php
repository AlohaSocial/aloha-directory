<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\FunctionalTestCase;

/**
 * Without a metrics token in config.php the metrics endpoint does not exist, whatever the client sends.
 */
final class MetricsWithoutTokenTest extends FunctionalTestCase
{
    /** @var array{server: mixed, env: mixed} */
    private array $saved;

    protected function setUp(): void
    {
        // ConfigLoader maps a missing metrics_token to an empty METRICS_TOKEN; the kernel reads it at runtime.
        $this->saved = ['server' => $_SERVER['METRICS_TOKEN'] ?? null, 'env' => $_ENV['METRICS_TOKEN'] ?? null];
        $_SERVER['METRICS_TOKEN'] = $_ENV['METRICS_TOKEN'] = '';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (['server' => '_SERVER', 'env' => '_ENV'] as $key => $global) {
            if (null === $this->saved[$key]) {
                unset($GLOBALS[$global]['METRICS_TOKEN']);
            } else {
                $GLOBALS[$global]['METRICS_TOKEN'] = $this->saved[$key];
            }
        }
    }

    public function testMetricsAreNotFoundWithoutAConfiguredToken(): void
    {
        foreach ([[], ['HTTP_AUTHORIZATION' => 'Bearer test-metrics-token'], ['HTTP_AUTHORIZATION' => 'Bearer ']] as $headers) {
            $this->client->request('GET', 'https://directory.test-aloha.social/metrics', [], [], $headers);
            self::assertResponseStatusCodeSame(404);
            self::assertSame('Not found', $this->client->getResponse()->getContent());
            self::assertFalse($this->client->getResponse()->headers->has('WWW-Authenticate'), 'nothing hints that a token would help');
        }
    }
}
