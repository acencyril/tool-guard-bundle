<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Tests;

use Acencyril\ToolGuardBundle\Decider\Decider;
use Acencyril\ToolGuardBundle\Decider\TypeSafeDecider;
use Acencyril\ToolGuardBundle\GuardedInvoker;
use Acencyril\ToolGuardBundle\Journal\Journal;
use Acencyril\ToolGuardBundle\Tests\App\DeciderKernel;
use Acencyril\ToolGuardBundle\Tests\App\FakeTypeSafe;
use Acencyril\ToolGuardBundle\Tests\App\GestureTools;
use Acencyril\ToolGuardBundle\ToolCallBlocked;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** tool_guard.decider.typesafe wired in an app: the rules first, then the decider, journaled and listed. */
final class DeciderAppTest extends KernelTestCase
{
    protected static function getKernelClass(): string
    {
        return DeciderKernel::class;
    }

    protected function setUp(): void
    {
        exec('rm -rf '.escapeshellarg(\dirname(__DIR__).'/var/test-decider'));
        FakeTypeSafe::$sent = [];
        GestureTools::$ran = [];
    }

    public function testTheRulesFirstThenTheDecider(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        self::assertInstanceOf(TypeSafeDecider::class, $c->get(Decider::class));
        $tools = $c->get(GuardedInvoker::class);

        self::assertSame('given', $tools->call(GestureTools::class, 'gesture', ['orderId' => 'A-1', 'amount' => 20]));
        try {
            $tools->call(GestureTools::class, 'gesture', ['orderId' => 'A-1', 'amount' => 40]);
            self::fail('the decider blocks it');
        } catch (ToolCallBlocked $e) {
            self::assertStringContainsString('the policy check judged it against the policy (block at 0.9)', $e->getMessage());
        }
        try {
            $tools->call(GestureTools::class, 'gesture', ['orderId' => 'A-1', 'amount' => 500]);
            self::fail('the limit refuses it');
        } catch (ToolCallBlocked $e) {
            self::assertStringContainsString('amount 500 is above the limit of 100', $e->getMessage());
        }
        self::assertSame(['A-1 20'], GestureTools::$ran);
        self::assertCount(2, FakeTypeSafe::$sent, 'the refused 500 never reached the model');
        self::assertSame('https://api.typesafe.ai/v1/systemone', FakeTypeSafe::$sent[0]['url']);

        $journal = $c->get(Journal::class)->latest(3);
        self::assertArrayNotHasKey('check', $journal[0]);
        self::assertSame(['verdict' => 'block', 'probability' => 0.9, 'model' => 'jev-1.14.0'], $journal[1]['check']);
        self::assertSame('allow', $journal[2]['check']['verdict']);
    }

    public function testDebugToolGuardShowsTheDecider(): void
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('debug:tool-guard'));
        $tester->execute([]);
        $out = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('#[PolicyCheck] "Does this goodwill gesture respect the policy?" by typesafe jev-1.14.0, sure at 0.8, otherwise: refused', $out);
    }
}
