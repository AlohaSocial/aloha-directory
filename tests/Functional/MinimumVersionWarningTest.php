<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\FakeAlohaServer;
use App\Tests\Support\Fixtures;
use App\Tests\Support\FunctionalTestCase;

/**
 * The status an admin sees warns while the server runs an Aloha version below the directory's
 * minimum, with the date from which the grace period counts.
 */
final class MinimumVersionWarningTest extends FunctionalTestCase
{
    public function testStatusWarnsWhileTheServerIsBelowTheMinimumVersion(): void
    {
        $fake = $this->enrolServer('social.example.org');
        self::assertSame([], $this->adminStatus($fake)['warnings']);

        $since = $this->clock->now();
        $this->heartbeatWithVersion($fake, '0.26.4');
        $this->clock->sleep(3 * 86400);
        $this->heartbeatWithVersion($fake, '0.26.5');

        $status = $this->adminStatus($fake);
        self::assertSame('0.27.0', $status['min_server_version']);
        self::assertSame([\sprintf('Aloha 0.26.5 is below the minimum version 0.27.0. Update within 30 days of %s or the listing is paused.', $since->format('Y-m-d'))], $status['warnings'], 'the grace period counts from the first heartbeat below the minimum');

        // The update removes the warning.
        $this->clock->sleep(3600);
        $this->heartbeatWithVersion($fake, '0.27.0');
        self::assertSame([], $this->adminStatus($fake)['warnings']);
    }

    private function heartbeatWithVersion(FakeAlohaServer $fake, string $version): void
    {
        $this->clock->sleep(1);
        $heartbeat = Fixtures::heartbeat($fake->domain, $this->clock->now());
        $heartbeat['software']['version'] = $version;
        $this->api('PUT', "/api/v1/servers/{$fake->domain}/heartbeat", $heartbeat, $fake);
    }

    /**
     * @return array<mixed>
     */
    private function adminStatus(FakeAlohaServer $fake): array
    {
        $this->clock->sleep(1);

        return $this->api('GET', "/api/v1/servers/{$fake->domain}/status", null, $fake);
    }
}
