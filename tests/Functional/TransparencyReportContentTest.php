<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Complaint;
use App\Entity\TransparencyEntry;
use App\Service\TransparencyReporter;
use App\Tests\Support\FunctionalTestCase;

/**
 * The quarterly transparency report (concept 12.5) counts delistings by rule, decided appeals and
 * complaints by category, each only within the quarter.
 */
final class TransparencyReportContentTest extends FunctionalTestCase
{
    public function testDelistingsAppealsAndComplaintsAreCountedWithinTheQuarter(): void
    {
        $this->enrolServer('social.example.org');
        $server = $this->server('social.example.org');

        foreach ([
            // Before the quarter.
            ['2026-06-30 23:59:59', 'active_moderation', 'Upheld.'],
            // In 2026-Q3.
            ['2026-07-01 00:00:00', 'active_moderation', null],
            ['2026-08-15 10:00:00', 'active_moderation', 'Upheld by the advisory board.'],
            ['2026-09-30 23:59:59', 'no_tracking', 'Reversed: the tracker was removed.'],
            // After it (the end is exclusive).
            ['2026-10-01 00:00:00', 'no_tracking', null],
        ] as $i => [$at, $rule, $appeal]) {
            $entry = new TransparencyEntry("d{$i}.example.org", 'delisted', $rule, 'Public reason.', new \DateTimeImmutable($at.' UTC'));
            $entry->appealOutcome = $appeal;
            $this->em->persist($entry);
        }
        foreach ([
            ['2026-06-30 12:00:00', 'privacy'],
            ['2026-07-02 08:00:00', 'moderation'],
            ['2026-08-20 09:00:00', 'moderation'],
            ['2026-09-01 18:00:00', 'privacy'],
            ['2026-10-01 00:00:00', 'illegal_content'],
        ] as [$at, $category]) {
            $this->em->persist(new Complaint($server, $category, 'Something went wrong.', null, new \DateTimeImmutable($at.' UTC')));
        }
        $this->em->flush();

        $data = static::getContainer()->get(TransparencyReporter::class)->generate('2026-Q3')->data;

        self::assertSame(3, $data['delistings']);
        self::assertEquals(['active_moderation' => 2, 'no_tracking' => 1], $data['delistings_by_rule']);
        self::assertSame(2, $data['appeals_decided'], 'only delistings with an appeal outcome');
        self::assertSame(3, $data['complaints']);
        self::assertEquals(['moderation' => 2, 'privacy' => 1], $data['complaints_by_category']);
        self::assertStringNotContainsString('example.org', (string) json_encode($data), 'aggregates only');

        // A quarter without any of them reports empty counts.
        $data = static::getContainer()->get(TransparencyReporter::class)->generate('2026-Q1')->data;
        self::assertSame([0, [], 0, 0, []], [$data['delistings'], $data['delistings_by_rule'], $data['appeals_decided'], $data['complaints'], $data['complaints_by_category']]);
    }
}
