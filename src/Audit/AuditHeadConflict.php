<?php

declare(strict_types=1);

namespace App\Audit;

/**
 * Today's audit head is published already, but the chain in the database does not contain it: the
 * database was restored to an earlier point of the same day, or somebody changed it.
 */
final class AuditHeadConflict extends \RuntimeException
{
}
