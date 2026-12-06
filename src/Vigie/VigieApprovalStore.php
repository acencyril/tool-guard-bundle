<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Vigie;

use Acencyril\ToolGuardBundle\Approval\Approval;
use Acencyril\ToolGuardBundle\Approval\ApprovalStore;

/**
 * Held calls are decided in VIGIE, by the service the agent belongs to. A local copy keeps what only
 * this app needs to run an approved call (class, method) and the claim; VIGIE holds the decision.
 *
 * save(): local copy, then VIGIE. If VIGIE cannot take a new request, the call is not held here
 * either: the exception reaches the guard, and nothing runs.
 * get() and all(): the local copies, with VIGIE's decision copied in when VIGIE answers.
 */
final class VigieApprovalStore implements ApprovalStore
{
    public function __construct(private readonly ApprovalStore $local, private readonly VigieClient $vigie)
    {
    }

    public function save(Approval $approval): void
    {
        $isNew = null === $this->local->get($approval->id);
        try {
            $answer = $this->vigie->request('PUT', '/approvals/'.rawurlencode($approval->id), self::payload($approval));
        } catch (VigieUnavailable $e) {
            if ($isNew) {
                throw $e;
            }
            // a result VIGIE did not get yet: kept here, sent again at the next save
            $this->local->save($approval);

            return;
        }
        if (\is_array($answer)) {
            self::copyDecision($answer, $approval);
        }
        $this->local->save($approval);
    }

    public function get(string $id): ?Approval
    {
        $a = $this->local->get($id);
        if (null === $a || !$this->open($a)) {
            return $a;
        }
        try {
            $answer = $this->vigie->request('GET', '/approvals/'.rawurlencode($id));
        } catch (VigieUnavailable) {
            return $a;
        }
        if (\is_array($answer) && self::copyDecision($answer, $a)) {
            $this->local->save($a);
        }

        return $a;
    }

    public function all(?string $status = null, int $limit = 100): array
    {
        $local = $this->local->all(null, max($limit, 500));
        if ([] !== array_filter($local, $this->open(...))) {
            try {
                $remote = $this->vigie->request('GET', '/approvals') ?? [];
            } catch (VigieUnavailable) {
                $remote = [];
            }
            $byId = [];
            foreach ($remote as $row) {
                if (\is_array($row) && isset($row['id'])) {
                    $byId[(string) $row['id']] = $row;
                }
            }
            foreach ($local as $a) {
                if ($this->open($a) && isset($byId[$a->id]) && self::copyDecision($byId[$a->id], $a)) {
                    $this->local->save($a);
                }
            }
        }
        $out = null === $status ? $local : array_values(array_filter($local, static fn (Approval $a) => $a->status === $status));

        return \array_slice($out, 0, $limit);
    }

    public function claim(string $id): bool
    {
        return $this->local->claim($id);
    }

    /** Pending, or approved and waiting to run: VIGIE may know more than the local copy. */
    private function open(Approval $a): bool
    {
        return Approval::PENDING === $a->status || (Approval::APPROVED === $a->status && $a->queued);
    }

    /** @return array<string, mixed> Tool Guard's record, as VIGIE reads it */
    private static function payload(Approval $a): array
    {
        return [
            'id' => $a->id, 'tool' => $a->tool, 'arguments' => $a->arguments, 'requestedBy' => $a->requestedBy, 'reason' => $a->reason,
            'requestedAt' => $a->requestedAt->format(\DATE_ATOM), 'channel' => $a->channel, 'agent' => $a->agent, 'status' => $a->status,
            'decidedBy' => $a->decidedBy, 'decidedAt' => $a->decidedAt?->format(\DATE_ATOM), 'result' => $a->result, 'queued' => $a->queued,
        ];
    }

    /**
     * VIGIE's decision onto the local copy. A call this app already ran keeps its own result.
     *
     * @param array<mixed> $row
     */
    private static function copyDecision(array $row, Approval $a): bool
    {
        $status = $row['status'] ?? null;
        if (!\in_array($status, [Approval::PENDING, Approval::APPROVED, Approval::REJECTED, Approval::FAILED, Approval::EXPIRED], true)) {
            return false;
        }
        if (Approval::PENDING !== $a->status && !(Approval::APPROVED === $a->status && $a->queued)) {
            return false;
        }
        $before = [$a->status, $a->decidedBy, $a->decidedAt?->getTimestamp(), $a->queued];
        $a->status = $status;
        $a->decidedBy = \is_string($row['decidedBy'] ?? null) ? $row['decidedBy'] : $a->decidedBy;
        try {
            $a->decidedAt = \is_string($row['decidedAt'] ?? null) ? new \DateTimeImmutable($row['decidedAt']) : $a->decidedAt;
        } catch (\Exception) {
        }
        $a->queued = Approval::APPROVED === $status && true === ($row['queued'] ?? false);
        if (Approval::PENDING !== $status && null === $a->result && \is_string($row['result'] ?? null)) {
            $a->result = $row['result'];
        }

        return $before !== [$a->status, $a->decidedBy, $a->decidedAt?->getTimestamp(), $a->queued];
    }
}
