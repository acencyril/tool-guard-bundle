<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Vigie;

use Acencyril\ToolGuardBundle\Stop\Stop;
use Acencyril\ToolGuardBundle\Stop\StopStore;

/**
 * The stops pressed in VIGIE's supervision. all() fails closed: if VIGIE cannot say what is stopped,
 * it throws and the guard refuses every call. A stop is pressed and lifted in VIGIE, not here.
 * The answer is kept a few seconds, so a busy agent does not ask before each call.
 */
final class VigieStopStore implements StopStore
{
    /** @var array{float, list<Stop>}|null */
    private ?array $cached = null;

    public function __construct(private readonly VigieClient $vigie, private readonly float $cacheSeconds = 3.0)
    {
    }

    public function add(Stop $stop): void
    {
        throw new \LogicException('Stops are pressed in VIGIE\'s supervision.');
    }

    public function remove(string $scope, ?string $target = null): ?Stop
    {
        throw new \LogicException('Stops are lifted in VIGIE\'s supervision.');
    }

    public function all(): array
    {
        $now = microtime(true);
        if (null !== $this->cached && $now - $this->cached[0] < $this->cacheSeconds) {
            return $this->cached[1];
        }
        $rows = $this->vigie->request('GET', '/stops');
        if (!\is_array($rows)) {
            throw new VigieUnavailable('VIGIE did not list the stops.');
        }
        $stops = [];
        foreach ($rows as $row) {
            try {
                $stops[] = Stop::fromArray((array) $row);
            } catch (\Throwable) {
                // a stop this version cannot read: stop everything rather than guess
                $stops[] = Stop::all('VIGIE', 'unreadable stop');
            }
        }
        $this->cached = [$now, $stops];

        return $stops;
    }
}
