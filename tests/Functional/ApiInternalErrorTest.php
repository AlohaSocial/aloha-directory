<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\FunctionalTestCase;
use Doctrine\DBAL\Exception as DbalException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;

/**
 * An unexpected failure inside an API request: the client gets a plain 500 without any detail,
 * and the exception goes to the log.
 */
final class ApiInternalErrorTest extends FunctionalTestCase
{
    public function testAnUnexpectedFailureAnswers500WithoutDetailsAndIsLogged(): void
    {
        $log = new TestHandler();
        $log->setSkipReset(true);
        $logger = static::getContainer()->get('logger');
        \assert($logger instanceof Logger);
        $logger->pushHandler($log);

        $fake = $this->enrolServer('social.example.org');
        self::assertFalse($log->hasErrorRecords(), 'a normal request logs no error');
        // The status reads the automatic check results; their table is gone (a broken database).
        $this->em->getConnection()->executeStatement('DROP TABLE server_check');

        $this->clock->sleep(1);
        $result = $this->api('GET', '/api/v1/servers/social.example.org/status', null, $fake, 500);

        self::assertSame(['error' => 'internal_error', 'message' => 'Internal error.'], $result);
        self::assertStringNotContainsStringIgnoringCase('server_check', (string) $this->client->getResponse()->getContent());
        self::assertSame('application/json', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertTrue($log->hasErrorThatContains('API request failed.'));
        $records = array_values(array_filter($log->getRecords(), static fn ($r): bool => 'API request failed.' === $r->message));
        self::assertCount(1, $records);
        self::assertInstanceOf(DbalException::class, $records[0]->context['exception']);
        self::assertStringContainsString('server_check', $records[0]->context['exception']->getMessage(), 'the log has the detail the client does not get');
    }

    public function testRefusedRequestsAreNotLoggedAsErrors(): void
    {
        $log = new TestHandler();
        $log->setSkipReset(true);
        $logger = static::getContainer()->get('logger');
        \assert($logger instanceof Logger);
        $logger->pushHandler($log);

        self::assertSame('unknown_key', $this->api('GET', '/api/v1/servers/social.example.org/status', null, null, 401)['error']);
        self::assertSame('unknown_server', $this->api('GET', '/api/v1/servers/social.test/status', null, null, 404)['error']);
        self::assertFalse($log->hasErrorRecords());
    }
}
