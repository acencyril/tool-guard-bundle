<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Vigie;

use Acencyril\ToolGuardBundle\Journal\Journal;

/**
 * Every entry stays in the local journal and is also sent to VIGIE, which shows the agents' activity.
 * VIGIE being down never blocks a call over its journal: the local journal has the entry.
 */
final class VigieJournal implements Journal
{
    public function __construct(private readonly Journal $local, private readonly VigieClient $vigie)
    {
    }

    public function record(array $entry): void
    {
        $this->local->record($entry);
        try {
            $this->vigie->request('POST', '/journal', ['at' => (new \DateTimeImmutable())->format(\DATE_ATOM)] + $entry);
        } catch (VigieUnavailable) {
        }
    }

    public function latest(int $limit = 100): array
    {
        return $this->local->latest($limit);
    }
}
