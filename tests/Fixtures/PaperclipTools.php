<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Tests\Fixtures;

use Acencyril\ToolGuardBundle\Attribute\Budget;
use Acencyril\ToolGuardBundle\Attribute\Limit;

/** A paperclip workshop: two tools spend the same money, one counts what is made. */
final class PaperclipTools
{
    #[Limit('euros', max: 400, above: Limit::APPROVAL)]
    #[Budget('money', 'euros')]
    public function buySteel(float $euros): string
    {
        return 'bought';
    }

    #[Budget('money', 'euros')]
    #[Budget('orders')]
    public function buyMachine(float $euros): string
    {
        return 'bought';
    }

    #[Budget('paperclips', 'quantity')]
    public function produce(int $quantity): string
    {
        return 'made';
    }

    #[Budget('nobody-set-this-one')]
    public function borrow(): string
    {
        return 'borrowed';
    }
}
