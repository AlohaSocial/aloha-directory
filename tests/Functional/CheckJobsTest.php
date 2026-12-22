<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Check\Checker;
use App\Command\CheckCommand;
use App\Entity\ServerCheck;
use App\Repository\ServerRepository;
use App\Service\SystemStateStore;
use App\Tests\Support\ConsoleCommandTestCase;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The hourly checks as cron and the workers run them (app:check, CheckServer jobs): one failing
 * server does not stop the others, and jobs for servers that left are dropped.
 */
final class CheckJobsTest extends ConsoleCommandTestCase
{
    /** @var \ArrayObject<int, array{level: mixed, message: string, context: array<mixed>}> */
    private \ArrayObject $logs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = new \ArrayObject();
    }

    public function testAFailingServerIsCountedAndLoggedAndTheOthersAreStillChecked(): void
    {
        $this->enrolServer('a.example.org');
        $this->enrolServer('b.example.org');
        $this->failRequestsTo('a.example.org');
        $broken = $this->server('a.example.org')->id;

        [$exit, $output] = $this->runCheckCommand();

        self::assertSame(1, $exit);
        self::assertSame('Checked 2 servers, 1 failures.', $output);
        self::assertCount(1, $this->logs);
        self::assertSame('error', $this->logs[0]['level']);
        self::assertSame('Checking a server failed.', $this->logs[0]['message']);
        self::assertSame($broken, $this->logs[0]['context']['server_id']);
        self::assertInstanceOf(\RuntimeException::class, $this->logs[0]['context']['exception']);

        self::assertSame([], $this->checksOf('a.example.org'));
        self::assertNotEmpty($this->checksOf('b.example.org'), 'the other server was checked');
        self::assertNotNull($this->systemState(SystemStateStore::LAST_CHECK_RUN), 'the run counts as a run');
    }

    public function testAFailureThatClosesTheEntityManagerDoesNotStopTheRun(): void
    {
        $this->enrolServer('a.example.org');
        $this->enrolServer('b.example.org');
        // Applying the results of the first server fails inside the transaction.
        $breaker = new class {
            public function prePersist(PrePersistEventArgs $args): void
            {
                $object = $args->getObject();
                if ($object instanceof ServerCheck && 'a.example.org' === $object->server->domain) {
                    throw new \RuntimeException('Simulated failure.');
                }
            }
        };
        $this->em->getEventManager()->addEventListener(Events::prePersist, $breaker);

        [$exit, $output] = $this->runCheckCommand();
        $this->em->getEventManager()->removeEventListener(Events::prePersist, $breaker);

        self::assertSame(1, $exit);
        self::assertSame('Checked 2 servers, 1 failures.', $output);
        self::assertCount(1, $this->logs);
        self::assertSame('Checking a server failed.', $this->logs[0]['message']);
        self::assertSame([], $this->checksOf('a.example.org'), 'the failed transaction was rolled back');
        self::assertNotEmpty($this->checksOf('b.example.org'), 'the next server is checked with a new entity manager');
        self::assertNotNull($this->systemState(SystemStateStore::LAST_CHECK_RUN));
    }

    public function testAFailingMailDoesNotUndoACheck(): void
    {
        $this->enrolServer('a.example.org');
        // Sending the abuse-contact test mail fails inside the transaction that applies the results.
        static::getContainer()->get('event_dispatcher')->addListener(MessageEvent::class, static function (): void {
            throw new \RuntimeException('The mail queue is full.');
        });

        self::assertSame([0, 'Checked 1 servers, 0 failures.'], $this->runCheckCommand());
        self::assertNotEmpty($this->checksOf('a.example.org'));
    }

    public function testQueuedChecksOfServersThatLeftAreDropped(): void
    {
        $this->enrolServer('a.example.org');
        $this->enrolServer('b.example.org');
        self::assertSame(0, $this->console('app:check')[0]);

        // Before a worker gets to the jobs, a.example.org withdraws and b.example.org is removed.
        $this->api('DELETE', '/api/v1/servers/a.example.org', null, $this->fake('a.example.org'));
        $this->em->remove($this->server('b.example.org'));
        $this->em->flush();
        $http = static::getContainer()->get('app.outbound_http_client');
        \assert($http instanceof MockHttpClient);
        $http->setResponseFactory(static fn (string $method, string $url): MockResponse => throw new \LogicException('A server that left was contacted: '.$url));

        self::assertSame(2, $this->runJobs());
        self::assertSame([], $this->em->getRepository(ServerCheck::class)->findAll());
        self::assertNull($this->systemState(SystemStateStore::LAST_CHECK_RUN), 'no check ran');
    }

    /**
     * @return array{0: int, 1: string} exit code and output of `app:check --sync -v`, with a logger the test reads
     */
    private function runCheckCommand(): array
    {
        $logs = $this->logs;
        $logger = new class($logs) extends AbstractLogger {
            /** @param \ArrayObject<int, array{level: mixed, message: string, context: array<mixed>}> $logs */
            public function __construct(private readonly \ArrayObject $logs)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logs->append(['level' => $level, 'message' => (string) $message, 'context' => $context]);
            }
        };
        $container = static::getContainer();
        $queue = $container->get('messenger.transport.checks');
        \assert($queue instanceof TransportInterface);
        $bus = $container->get('messenger.default_bus');
        \assert($bus instanceof MessageBusInterface);
        $command = new CheckCommand($container->get(ServerRepository::class), $container->get(Checker::class), $this->em, $bus, $container->get(SystemStateStore::class), $logger, $queue, $container->get('doctrine'));

        $output = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
        $exit = $command(new SymfonyStyle(new ArrayInput([]), $output), null, true);

        return [$exit, self::flatten($output->fetch())];
    }

    private function failRequestsTo(string $domain): void
    {
        $http = static::getContainer()->get('app.outbound_http_client');
        \assert($http instanceof MockHttpClient);
        $http->setResponseFactory(function (string $method, string $url) use ($domain): MockResponse {
            if (parse_url($url, \PHP_URL_HOST) === $domain) {
                throw new \RuntimeException('Unexpected failure while checking '.$domain);
            }
            foreach ($this->fakes as $fake) {
                if (null !== ($response = $fake->respond($method, $url))) {
                    return $response;
                }
            }

            return new MockResponse('', ['error' => 'Could not resolve host']);
        });
    }

    /**
     * @return list<ServerCheck>
     */
    private function checksOf(string $domain): array
    {
        $this->em->clear();

        return $this->em->getRepository(ServerCheck::class)->findBy(['server' => $this->server($domain)]);
    }
}
