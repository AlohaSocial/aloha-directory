<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Curator;
use App\Message\CheckServer;
use App\Message\FetchMedia;
use App\Message\VerifyEnrolment;
use App\Monitoring\Metrics;
use App\Security\CuratorAccounts;
use App\Service\Notifier;
use App\Tests\Support\FunctionalTestCase;
use Symfony\Component\Mailer\Envelope as MailEnvelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Yaml\Yaml;

/**
 * Mail goes through a queue, so a slow mail server delays neither a request nor the minute job.
 */
final class BackgroundMailTest extends FunctionalTestCase
{
    public function testEveryKindOfSlowWorkHasItsQueueAndAllWorkerCommandsServeThem(): void
    {
        $root = \dirname(__DIR__, 2);
        $messenger = Yaml::parseFile($root.'/config/packages/messenger.yaml')['framework']['messenger'];
        self::assertEquals([VerifyEnrolment::class => 'verify', CheckServer::class => 'checks', FetchMedia::class => 'media', SendEmailMessage::class => 'mail'], $messenger['routing']);
        self::assertSame('failed_mail', $messenger['transports']['mail']['failure_transport'], 'an address that does not exist is not a failed job of the directory');

        $queues = array_values(array_unique($messenger['routing']));
        sort($queues);
        foreach (['docker/compose.yaml', 'docs/installation.md', 'docs/operations.md'] as $file) {
            // The first worker command of each file is the one that serves everything.
            self::assertSame(1, preg_match('/messenger:consume"?,?((?: "?[a-z]+"?,?)+)/', (string) file_get_contents($root.'/'.$file), $m), $file);
            preg_match_all('/[a-z]+/', $m[1], $names);
            $served = $names[0];
            sort($served);
            self::assertSame($queues, $served, $file);
        }
    }

    public function testAnInvitationLinkNeverWaitsInTheQueue(): void
    {
        // Everything that goes through the mailer service would be queued; this one must not.
        static::getContainer()->set('mailer.mailer', new class implements MailerInterface {
            public function send(RawMessage $message, ?MailEnvelope $envelope = null): void
            {
                throw new \LogicException('The mail was queued.');
            }
        });
        $url = static::getContainer()->get(CuratorAccounts::class)->invite(null, 'carol@nextcloud.test', 'Carol', false);

        $mails = self::getMailerMessages();
        self::assertCount(1, $mails);
        self::assertStringContainsString($url, (string) $mails[0]->getTextBody());
        self::assertNull($this->em->getRepository(Curator::class)->findOneBy(['email' => 'carol@nextcloud.test']));
    }

    public function testManyUndeliverableMailsRaiseAnAlarmAndAFewDoNot(): void
    {
        $db = $this->em->getConnection();
        $db->executeStatement('CREATE TABLE messenger_messages (id INTEGER PRIMARY KEY, body TEXT, headers TEXT, queue_name VARCHAR(190), created_at DATETIME, available_at DATETIME, delivered_at DATETIME DEFAULT NULL)');
        try {
            $now = $this->clock->now()->format('Y-m-d H:i:s');
            for ($i = 1; $i <= 19; ++$i) {
                $db->insert('messenger_messages', ['id' => $i, 'body' => '', 'headers' => '', 'queue_name' => 'failed_mail', 'created_at' => $now, 'available_at' => $now]);
            }
            $metrics = static::getContainer()->get(Metrics::class);
            self::assertStringNotContainsString('mails could not be sent', implode("\n", $metrics->alarms()));
            self::assertStringNotContainsString('background jobs failed', implode("\n", $metrics->alarms()));
            $db->insert('messenger_messages', ['id' => 20, 'body' => '', 'headers' => '', 'queue_name' => 'failed_mail', 'created_at' => $now, 'available_at' => $now]);
            self::assertStringContainsString('20 mails could not be sent', implode("\n", $metrics->alarms()));
            self::assertStringContainsString('aloha_directory_queue_waiting_jobs{queue="failed_mail"} 20', $metrics->prometheus());

            $this->installKeySet();
            $this->clock->sleep(15 * 86400);
            self::assertSame(20, static::getContainer()->get(\App\Service\Maintenance::class)->run()['failed_mails_purged']);
        } finally {
            $db->executeStatement('DROP TABLE messenger_messages');
        }
    }

    public function testNotificationsUseTheQueue(): void
    {
        $sent = new \ArrayObject();
        static::getContainer()->set('mailer.mailer', new class($sent) implements MailerInterface {
            /** @param \ArrayObject<int, RawMessage> $sent */
            public function __construct(private readonly \ArrayObject $sent)
            {
            }

            public function send(RawMessage $message, ?MailEnvelope $envelope = null): void
            {
                $this->sent->append($message);
            }
        });
        static::getContainer()->get(Notifier::class)->send('admin@example.org', 'Hello', 'Text');
        self::assertCount(1, $sent);
    }
}
