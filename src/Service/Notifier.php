<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Server;
use App\Repository\CuratorRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

/**
 * Plain-text notifications. Nothing that goes wrong with a mail, neither the transport nor an address
 * the mailer refuses, breaks the action that triggered it: pausing or delisting a server must work
 * whatever its admin entered as a contact.
 */
final class Notifier
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly TransportInterface $transport,
        private readonly CuratorRepository $curators,
        private readonly DirectorySettings $settings,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(DIRECTORY_MAIL_FROM)%')]
        private readonly string $from,
    ) {
    }

    public function curators(string $subject, string $body): void
    {
        foreach ($this->curators->findActive() as $curator) {
            $this->send($curator->email, $subject, $body);
        }
    }

    public function serverAdmin(Server $server, string $subject, string $body): void
    {
        if (null === $server->adminEmail) {
            return;
        }
        $this->send($server->adminEmail, $subject, $body."\n\nYou can also see this in the Aloha directory section of your server's admin settings.");
    }

    /**
     * Queued: a worker talks to the mail server, so a slow one delays neither a request nor the
     * minute job, and the mail belongs to the transaction of the action it reports.
     */
    public function send(string $to, string $subject, string $body): void
    {
        $this->attempt($subject, fn () => $this->mailer->send($this->email($to, $subject, $body)));
    }

    /**
     * For a mail that carries a secret (an invitation link), which must not wait in the database.
     */
    public function sendUnqueued(string $to, string $subject, string $body): void
    {
        $this->attempt($subject, fn () => $this->transport->send($this->email($to, $subject, $body)));
    }

    private function email(string $to, string $subject, string $body): Email
    {
        return (new Email())
            ->from($this->from)
            ->to($to)
            ->subject('[Aloha Directory] '.str_replace(["\r", "\n"], ' ', $subject))
            ->text($body."\n\n-- \nAloha Directory · ".$this->settings->publicUrl."\n");
    }

    /**
     * @param callable(): mixed $send
     */
    private function attempt(string $subject, callable $send): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            $this->logger->error('Notification mail could not be sent.', ['subject' => $subject, 'exception' => $e]);
        }
    }
}
