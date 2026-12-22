<?php

declare(strict_types=1);

namespace App\Lists;

use App\Crypto\JsonCanonicalizer;
use App\Crypto\ListVerifier;
use App\Service\DirectorySettings;

/**
 * Keeps a list below the size that clients accept (docs/lists.md, "Size limit").
 *
 * Clients refuse an envelope over a fixed size, so a list that outgrew it could not be published at
 * all: no new servers, and, worse, no removal of a hostile one. Instead the list gets shorter:
 *
 *  1. The longest texts go first, whoever they belong to: long_description is left out, rules
 *     becomes an empty list. Both stay on the server's page of the website. One server with very
 *     long texts therefore loses its own before it costs anybody else theirs.
 *  2. Only when no such text is left are whole entries left out, the most recently listed first.
 *
 * app:monitor warns long before the first step (alarm_list_size_percent).
 */
final class ListSizeLimiter
{
    /** Room for the pretty-printed envelope, its signatures, and the serial and dates in the payload. */
    private const ENVELOPE_OVERHEAD = 6144;
    /** A smaller setting can only be a mistake, and would empty the list. */
    private const MIN_BYTES = 50_000;

    public function __construct(private readonly DirectorySettings $settings)
    {
    }

    /** The largest envelope to publish; never more than the reference verifier accepts. */
    public function maxBytes(): int
    {
        return min(max($this->settings->int('list_max_bytes'), self::MIN_BYTES), ListVerifier::MAX_ENVELOPE_BYTES);
    }

    /**
     * @param array{entries: list<array<string, mixed>>, static: array<string, mixed>} $content
     *
     * @return array{content: array{entries: list<array<string, mixed>>, static: array<string, mixed>}, shortened: list<string>, omitted: list<string>}
     *                                                                                                       the domains concerned
     */
    public function fit(array $content): array
    {
        // The payload is base64url in the envelope: four characters for three bytes.
        $budget = intdiv(($this->maxBytes() - self::ENVELOPE_OVERHEAD) * 3, 4);
        $size = \strlen(JsonCanonicalizer::canonicalize($content));
        if ($size <= $budget) {
            return ['content' => $content, 'shortened' => [], 'omitted' => []];
        }

        $entries = $content['entries'];
        $texts = [];
        foreach ($entries as $i => $entry) {
            foreach (['long_description', 'rules'] as $field) {
                if (!empty($entry[$field])) {
                    $texts[] = [\strlen(JsonCanonicalizer::canonicalize([$entry[$field]])), (string) ($entry['domain'] ?? ''), $field, $i];
                }
            }
        }
        // Longest first; the rest of the order only makes the result the same every minute.
        usort($texts, static fn (array $a, array $b): int => [$b[0], $a[1], $a[2]] <=> [$a[0], $b[1], $b[2]]);
        $shortened = [];
        foreach ($texts as [$bytes, $domain, $field, $i]) {
            if ($size <= $budget) {
                break;
            }
            if ('rules' === $field) {
                $entries[$i]['rules'] = [];
                $size -= $bytes - 4; // "[" and "]" of the wrapper above, and the "[]" that stays
            } else {
                unset($entries[$i]['long_description']);
                $size -= $bytes - 2 + \strlen('"long_description":,');
            }
            $shortened[$domain] = true;
        }

        $omitted = [];
        if ($size > $budget) {
            $candidates = [];
            foreach ($entries as $i => $entry) {
                if (isset($entry['domain'])) {
                    $candidates[] = [(string) ($entry['listed_since'] ?? ''), (string) $entry['domain'], $i];
                }
            }
            rsort($candidates);
            foreach ($candidates as [, $domain, $i]) {
                if ($size <= $budget) {
                    break;
                }
                $size -= \strlen(JsonCanonicalizer::canonicalize($entries[$i])) + 1;
                unset($entries[$i], $shortened[$domain]);
                $omitted[] = $domain;
            }
            sort($omitted);
        }
        $shortened = array_map(strval(...), array_keys($shortened));
        sort($shortened);

        return ['content' => ['entries' => array_values($entries), 'static' => $content['static']], 'shortened' => $shortened, 'omitted' => $omitted];
    }
}
