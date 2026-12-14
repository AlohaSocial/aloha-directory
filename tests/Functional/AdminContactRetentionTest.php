<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Curation\CurationService;
use App\Enum\Decision;
use App\Enum\ServerState;
use App\Tests\Support\ConsoleCommandTestCase;

/**
 * Retention of admin contacts (concept 11.2): a server that left the directory keeps its admin's
 * address for admin_contact_retention_days (365), then the daily maintenance erases it.
 */
final class AdminContactRetentionTest extends ConsoleCommandTestCase
{
    public function testAdminContactsAreErasedAYearAfterTheServerLeft(): void
    {
        $this->installKeySet();
        $curation = static::getContainer()->get(CurationService::class);

        // Delisted.
        $this->listServer($this->enrolServer('delisted.example.org'));
        $curation->decide($this->curator('alice@nextcloud.test'), $this->server('delisted.example.org'), Decision::Delist, ['rule' => 'active_moderation', 'public_reason' => 'Reports went unanswered.'], 'Complaint #1.');
        // Rejected.
        $rejected = $this->bringToReview($this->enrolServer('rejected.example.org'));
        $curation->decide($this->curator('alice@nextcloud.test'), $rejected, Decision::Reject, ['public_reason' => 'Not an Aloha community.'], 'Spam.');
        // Withdrawn by its admin.
        $withdrawn = $this->enrolServer('withdrawn.example.org');
        $this->bringToReview($withdrawn);
        $this->api('DELETE', '/api/v1/servers/withdrawn.example.org', null, $withdrawn);
        // Still listed.
        $this->listServer($this->enrolServer('listed.example.org'));

        $left = ['delisted.example.org' => ServerState::Delisted, 'rejected.example.org' => ServerState::Rejected, 'withdrawn.example.org' => ServerState::Withdrawn];
        foreach ($left as $domain => $state) {
            $server = $this->server($domain);
            self::assertSame($state, $server->state);
            self::assertSame('admin@'.$domain, $server->adminEmail);
            self::assertSame('abuse@'.$domain, $server->abuseTestMailSentTo, 'the checker sent a test mail to the abuse contact');
        }

        // Within the retention period everything is kept.
        $this->clock->sleep(364 * 86400);
        [$exit, $output] = $this->console('app:maintenance', verbose: true);
        self::assertSame(0, $exit);
        self::assertStringContainsString('admin_contacts_removed 0 ', $output);
        foreach (array_keys($left) as $domain) {
            self::assertSame('admin@'.$domain, $this->server($domain)->adminEmail);
        }

        // After it, the contacts of servers that left are erased; the listed server keeps its own.
        $this->clock->sleep(2 * 86400);
        [$exit, $output] = $this->console('app:maintenance', verbose: true);
        self::assertSame(0, $exit);
        self::assertStringContainsString('admin_contacts_removed 3 ', $output);
        foreach (array_keys($left) as $domain) {
            $server = $this->server($domain);
            self::assertNull($server->adminEmail, $domain);
            self::assertNull($server->abuseTestMailSentTo, $domain);
        }
        $listed = $this->server('listed.example.org');
        self::assertSame('admin@listed.example.org', $listed->adminEmail);
        self::assertSame('abuse@listed.example.org', $listed->abuseTestMailSentTo);
        $runs = $this->auditEntries('maintenance.run');
        self::assertSame(3, end($runs)->details['admin_contacts_removed']);

        // Erased contacts are not counted again.
        $this->clock->sleep(86400);
        self::assertStringContainsString('admin_contacts_removed 0 ', $this->console('app:maintenance', verbose: true)[1]);
    }
}
