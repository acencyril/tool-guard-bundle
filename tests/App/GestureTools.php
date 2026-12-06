<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Tests\App;

use Acencyril\ToolGuardBundle\Attribute\Limit;
use Acencyril\ToolGuardBundle\Attribute\PolicyCheck;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('gesture', 'A goodwill gesture on an order', method: 'gesture')]
final class GestureTools
{
    /** @var list<string> */
    public static array $ran = [];

    #[Limit('amount', max: 100)]
    #[PolicyCheck(question: 'Does this goodwill gesture respect the policy?', policy: ['A gesture is for a late delivery only.'], threshold: 0.8)]
    public function gesture(string $orderId, float $amount): string
    {
        self::$ran[] = $orderId.' '.$amount;

        return 'given';
    }
}
