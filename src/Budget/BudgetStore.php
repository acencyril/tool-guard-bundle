<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Budget;

/** What has been spent on each budget, shared by every PHP process. */
interface BudgetStore
{
    /**
     * Spends on every budget named, or on none of them: atomic, so two calls at the same second
     * cannot both take the last euro.
     *
     * @param array<string, array{amount: float, max: float}> $wants by budget key
     *
     * @return array{key: string, spent: float}|null null when spent, else the budget that is short
     */
    public function spend(array $wants): ?array;

    public function spent(string $key): float;
}
