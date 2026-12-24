<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Attribute;

/**
 * The call draws on a budget shared by every tool naming it: a total, not a ceiling per call.
 * With an argument, its value is what the call spends; without one, the call counts for 1.
 *
 * The attribute says WHAT is counted, never how much is allowed: the maximum and the end date live
 * in the configuration (tool_guard.budgets), out of reach of whoever writes the agent's goal.
 * A budget nobody declared refuses the call: "as many as possible" is not a limit.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class Budget
{
    public function __construct(
        public readonly string $name,
        public readonly ?string $argument = null,
    ) {
    }
}
