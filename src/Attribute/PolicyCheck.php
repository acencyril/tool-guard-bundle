<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Attribute;

/**
 * An optional second opinion, after the rules in code, never instead of them: a decision model (a
 * "decider", such as TypeSafe AI's Jev) reads the tool, its exact arguments and the policy in words,
 * answers one closed question with "allow" or "block", and says how sure it is.
 *
 *     #[PolicyCheck(
 *         question: 'Does this refund respect the refund policy?',
 *         policy: ['Refunds only for an order that arrived damaged or late.', 'Never refund a delivery fee twice.'],
 *         threshold: 0.8,
 *     )]
 *
 * It is asked last, only when every deterministic rule (#[Granted], the agents' roles, #[RateLimit],
 * #[Limit], #[AllowedValues], #[RequiresApproval]) let the call run: a rule that refuses always wins,
 * and a call a rule already holds goes to a human without asking the model. The decider can only make
 * a decision stricter, never let through what a rule stopped.
 *
 * - "allow" at least $threshold sure: the call runs.
 * - "block" at least $threshold sure: refused.
 * - less sure than $threshold: refused (uncertain: PolicyCheck::DENY, the default) or held for a
 *   human on the approvals page (uncertain: PolicyCheck::APPROVAL).
 * - no answer (error, timeout, no decider configured): refused. Never allowed by default.
 *
 * The question must be asked so that "allow" means the action respects the policy: decision models
 * follow the option's name more than its definition, so a negated question ("Is this a violation?")
 * gets the answers backwards.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class PolicyCheck
{
    public const DENY = 'deny';
    public const APPROVAL = 'approval';

    /** @var list<string> */
    public readonly array $policy;

    /** @param string|list<string> $policy the rules the action is judged against, in words */
    public function __construct(
        public readonly string $question,
        string|array $policy = [],
        public readonly float $threshold = 0.8,
        public readonly string $uncertain = self::DENY,
    ) {
        if ('' === trim($question)) {
            throw new \InvalidArgumentException('PolicyCheck needs a question.');
        }
        if ($threshold <= 0.5 || $threshold > 1.0) {
            throw new \InvalidArgumentException(sprintf('PolicyCheck threshold must be above 0.5 and at most 1 (%s given): at 0.5 a coin decides.', $threshold));
        }
        if (!\in_array($uncertain, [self::DENY, self::APPROVAL], true)) {
            throw new \InvalidArgumentException(sprintf('PolicyCheck "uncertain" must be "%s" or "%s".', self::DENY, self::APPROVAL));
        }
        $policy = \is_string($policy) ? [$policy] : array_values($policy);
        if ([] !== array_filter($policy, static fn ($p) => !\is_string($p) || '' === trim($p))) {
            throw new \InvalidArgumentException('PolicyCheck policy lines must be non-empty strings.');
        }
        $this->policy = $policy;
    }
}
