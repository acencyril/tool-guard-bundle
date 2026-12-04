<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Tests\Fixtures;

use Acencyril\ToolGuardBundle\Attribute\Granted;
use Acencyril\ToolGuardBundle\Attribute\Limit;
use Acencyril\ToolGuardBundle\Attribute\PolicyCheck;
use Acencyril\ToolGuardBundle\Attribute\RequiresApproval;

/** Tools with a decision model's second opinion after the rules in code. */
final class PolicyTools
{
    public const QUESTION = 'Does this refund respect the refund policy?';
    public const POLICY = ['Refunds only for an order that arrived damaged or late.', 'Never refund a delivery fee twice.'];

    /** @var list<string> */
    public array $done = [];

    #[Granted('ORDER_VIEW', subject: 'orderId')]
    #[Limit('amount', max: 1000)]
    #[PolicyCheck(question: self::QUESTION, policy: self::POLICY, threshold: 0.8)]
    public function refund(string $orderId, float $amount): string
    {
        $this->done[] = sprintf('refund %s %.2f', $orderId, $amount);

        return 'refunded';
    }

    #[PolicyCheck(question: 'Does this goodwill gesture respect the policy?', policy: 'A gesture is for a late delivery only.', threshold: 0.9, uncertain: PolicyCheck::APPROVAL)]
    public function gesture(string $orderId, float $amount): string
    {
        return 'given';
    }

    #[RequiresApproval('every email to all customers is reviewed')]
    #[PolicyCheck(question: 'Does this email respect the marketing policy?')]
    public function newsletter(string $subject): string
    {
        return 'sent';
    }
}
