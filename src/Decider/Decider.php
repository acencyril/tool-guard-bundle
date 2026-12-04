<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Decider;

/**
 * A decision model asked by #[PolicyCheck]: it reads the call and the policy and answers "allow" or
 * "block" with a probability. Implementations never throw and never guess: no answer is
 * DeciderAnswer::error(), which the guard turns into a refusal.
 */
interface Decider
{
    public const ALLOW = 'allow';
    public const BLOCK = 'block';

    public function decide(DeciderQuestion $question): DeciderAnswer;

    /** What debug:tool-guard and the journal call it ("typesafe jev-1.14.0", "fake"). */
    public function name(): string;
}
