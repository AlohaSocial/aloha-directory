<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Complaint;
use App\Tests\Support\FakeAlohaServer;
use App\Tests\Support\Fixtures;
use App\Tests\Support\FunctionalTestCase;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Notification mails: a server without a contact address gets none, and a failing mail transport
 * never breaks the action that triggered the mail.
 */
final class NotifierTest extends FunctionalTestCase
{
    public function testAServerWithoutAContactAddressIsNotMailed(): void
    {
        $this->listServer($this->enrolWithoutContact('quiet.example.org'));
        self::assertNull($this->server('quiet.example.org')->adminEmail);
        self::assertSame([], $this->listedMails(), 'nobody is told that quiet.example.org is listed');

        // The same decision for a server with a contact address mails that address.
        $this->listServer($this->enrolServer('social.example.org'));
        $mails = $this->listedMails();
        self::assertCount(1, $mails);
        self::assertSame('admin@social.example.org', $mails[0]->getTo()[0]->getAddress());
    }

    public function testAFailingMailTransportIsLoggedAndTheRequestStillSucceeds(): void
    {
        $mailer = new class implements MailerInterface {
            public int $attempts = 0;

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                ++$this->attempts;
                throw new TransportException('Connection to mail.example.net:587 refused.');
            }
        };
        // Before anything uses the notifier: every mail of this test goes to the failing transport.
        static::getContainer()->set('mailer.mailer', $mailer);
        $log = new TestHandler();
        $log->setSkipReset(true);
        $logger = static::getContainer()->get('logger');
        \assert($logger instanceof Logger);
        $logger->pushHandler($log);

        $this->listServer($this->enrolServer('social.example.org'));
        self::assertSame(['Test message for the abuse contact of social.example.org', 'Your server is listed'], $this->failedSubjects($log));

        // A public report mails both curators; the report is still accepted and stored.
        $result = $this->api('POST', '/api/v1/reports', ['domain' => 'social.example.org', 'category' => 'moderation', 'text' => 'My reports were ignored for three weeks.'], null, 202);
        self::assertNotNull($this->em->find(Complaint::class, $result['id']));
        self::assertSame(4, $mailer->attempts, 'every mail was tried');
        $subjects = $this->failedSubjects($log);
        self::assertCount(4, $subjects);
        self::assertSame($subjects[2], $subjects[3], 'one mail per curator');
        self::assertStringContainsString('social.example.org', $subjects[2]);

        foreach ($log->getRecords() as $record) {
            if ('Notification mail could not be sent.' === $record->message) {
                self::assertSame(Level::Error, $record->level);
                self::assertInstanceOf(TransportException::class, $record->context['exception']);
            }
        }
    }

    /**
     * @return list<string> the subjects of the mails that could not be sent, in order
     */
    private function failedSubjects(TestHandler $log): array
    {
        $subjects = [];
        foreach ($log->getRecords() as $record) {
            if ('Notification mail could not be sent.' === $record->message) {
                $subjects[] = (string) $record->context['subject'];
            }
        }

        return $subjects;
    }

    private function enrolWithoutContact(string $domain): FakeAlohaServer
    {
        $fake = $this->fake($domain);
        $fake->challenge = $this->api('POST', '/api/v1/servers/enrol', ['domain' => $domain, 'public_key' => $fake->publicKey()], null, 201)['challenge'];
        $this->verify($fake);
        $this->api('PUT', "/api/v1/servers/{$domain}/profile", Fixtures::profile($domain), $fake);

        return $fake;
    }

    /**
     * @return list<Email> the "listed" mails sent since the last request
     */
    private function listedMails(): array
    {
        return array_values(array_filter(self::getMailerMessages(), static fn ($m): bool => $m instanceof Email && str_contains((string) $m->getSubject(), 'Your server is listed')));
    }
}
