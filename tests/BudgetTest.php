<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Tests;

use Acencyril\ToolGuardBundle\Approval\FilesystemApprovalStore;
use Acencyril\ToolGuardBundle\Budget\FilesystemBudgetStore;
use Acencyril\ToolGuardBundle\Decision;
use Acencyril\ToolGuardBundle\Gateway\McpGateway;
use Acencyril\ToolGuardBundle\Guard;
use Acencyril\ToolGuardBundle\Invocation;
use Acencyril\ToolGuardBundle\Journal\JsonlJournal;
use Acencyril\ToolGuardBundle\Tests\Fixtures\PaperclipTools;
use Acencyril\ToolGuardBundle\ToolGuardBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final class BudgetTest extends TestCase
{
    private const FAR = '2999-12-31';
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/tg-budget-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    private function guard(?array $budgets = null): Guard
    {
        return new Guard(new FilesystemApprovalStore($this->dir.'/approvals'), new JsonlJournal($this->dir.'/journal.jsonl'),
            budgets: $budgets ?? ['money' => ['max' => 500, 'until' => self::FAR], 'orders' => ['max' => 2, 'until' => self::FAR], 'paperclips' => ['max' => 10000, 'until' => self::FAR]],
            spending: new FilesystemBudgetStore($this->dir.'/budgets.json'));
    }

    private function call(Guard $g, string $method, array $args = []): Decision
    {
        return $g->decide(new Invocation(Invocation::AGENT, $method, PaperclipTools::class, $method, $args, 'alice'));
    }

    public function testManySmallCallsAreOneTotalAcrossTools(): void
    {
        $g = $this->guard();
        self::assertTrue($this->call($g, 'buySteel', ['euros' => 300])->allowed());
        self::assertTrue($this->call($g, 'buyMachine', ['euros' => 150])->allowed());
        $d = $this->call($g, 'buySteel', ['euros' => 51]);
        self::assertSame(Decision::DENY, $d->verdict);
        self::assertSame('budget "money": 51 asked, 50 left of 500', $d->reason);
        // the refused call spent nothing, and another process reads the same total
        self::assertTrue($this->call($this->guard(), 'buySteel', ['euros' => 50])->allowed());
        self::assertSame(Decision::DENY, $this->call($g, 'buySteel', ['euros' => 0.01])->verdict);
    }

    public function testAsManyAsPossibleStopsAtTheQuantity(): void
    {
        $g = $this->guard();
        $made = 0;
        for ($i = 0; $i < 100; ++$i) {
            $made += $this->call($g, 'produce', ['quantity' => 3000])->allowed() ? 3000 : 0;
        }
        self::assertSame(9000, $made);
    }

    public function testABudgetNobodySetRefuses(): void
    {
        self::assertSame('no budget "nobody-set-this-one" has been set', $this->call($this->guard(), 'borrow')->reason);
        self::assertSame(Decision::DENY, $this->call($this->guard([]), 'produce', ['quantity' => 1])->verdict);
    }

    public function testItEndsAndANewEndStartsFromZero(): void
    {
        $over = $this->guard(['paperclips' => ['max' => 10, 'until' => '2020-01-01']]);
        self::assertSame('the budget "paperclips" ended on 2020-01-01', $this->call($over, 'produce', ['quantity' => 1])->reason);
        $g = $this->guard(['paperclips' => ['max' => 10, 'until' => '2998-01-01']]);
        self::assertTrue($this->call($g, 'produce', ['quantity' => 10])->allowed());
        $raised = $this->guard(['paperclips' => ['max' => 12, 'until' => '2998-01-01']]);
        self::assertFalse($this->call($raised, 'produce', ['quantity' => 3])->allowed(), 'a new maximum keeps the count');
        $new = $this->guard(['paperclips' => ['max' => 10, 'until' => '2999-01-01']]);
        self::assertTrue($this->call($new, 'produce', ['quantity' => 10])->allowed(), 'a new end is a new budget');
        self::assertSame('23:59:59', Guard::end('2026-12-31')->format('H:i:s'));
    }

    public function testAmountsThatCannotBeCountedAreRefused(): void
    {
        foreach ([[], ['quantity' => 'infinity'], ['quantity' => '1e999'], ['quantity' => -5000]] as $args) {
            self::assertSame(Decision::DENY, $this->call($this->guard(), 'produce', $args)->verdict);
        }
        self::assertTrue($this->call($this->guard(), 'produce', ['quantity' => 10000])->allowed(), 'none of them moved the count');
    }

    public function testTwoBudgetsAreSpentTogetherOrNotAtAll(): void
    {
        $g = $this->guard();
        self::assertTrue($this->call($g, 'buyMachine', ['euros' => 10])->allowed());
        self::assertTrue($this->call($g, 'buyMachine', ['euros' => 10])->allowed());
        self::assertStringContainsString('budget "orders"', (string) $this->call($g, 'buyMachine', ['euros' => 10])->reason);
        self::assertSame(20.0, (new FilesystemBudgetStore($this->dir.'/budgets.json'))->spent('money@'.self::FAR));
    }

    public function testAHeldCallReservesItsShare(): void
    {
        $g = $this->guard();
        self::assertSame(Decision::PENDING, $this->call($g, 'buySteel', ['euros' => 450])->verdict);
        self::assertSame(Decision::DENY, $this->call($g, 'buySteel', ['euros' => 450])->verdict);
    }

    public function testACountThatCannotBeReadRefuses(): void
    {
        mkdir($this->dir);
        file_put_contents($this->dir.'/budgets.json', '{"paperclips@2999-12-31": "oops"}');
        self::assertSame('the budgets cannot be read', $this->call($this->guard(), 'produce', ['quantity' => 1])->reason);
    }

    public function testProcessesSpendingTogetherNeverPassTheTotal(): void
    {
        $code = 'require $argv[1]; $s = new '.FilesystemBudgetStore::class.'($argv[2]); $n = 0; for ($i = 0; $i < 50; ++$i) { $n += null === $s->spend(["k" => ["amount" => 1.0, "max" => 100.0]]) ? 1 : 0; } echo $n;';
        $procs = $pipes = [];
        for ($i = 0; $i < 8; ++$i) {
            $procs[$i] = proc_open([\PHP_BINARY, '-r', $code, \dirname(__DIR__).'/vendor/autoload.php', $this->dir.'/budgets.json'], [1 => ['pipe', 'w']], $pipes[$i]);
        }
        $total = array_sum(array_map(static fn (array $p) => (int) stream_get_contents($p[1]), $pipes));
        array_map(proc_close(...), $procs);
        self::assertSame(100, $total);
    }

    public function testDescribedAndGuarded(): void
    {
        $g = $this->guard();
        self::assertTrue($g->guards(PaperclipTools::class, 'produce'));
        self::assertSame(['#[Budget] quantity on "paperclips", 10000 in total until 2999-12-31'], $g->describe(PaperclipTools::class, 'produce'));
        self::assertStringContainsString('NOT DECLARED', $g->describe(PaperclipTools::class, 'borrow')[0]);
    }

    public function testTheGatewayReadsTheSameBudgets(): void
    {
        [$rules] = McpGateway::rulesFor(['tools' => ['buy' => ['budget' => ['amount' => 'money', 0 => 'orders']]]], 'buy');
        $d = $this->guard()->decide(new Invocation(Invocation::MCP, 'buy', '', '', ['amount' => 501], 'alice'), $rules);
        self::assertSame('budget "money": 501 asked, 500 left of 500', $d->reason);
    }

    public function testTheConfigurationRequiresAMaximumAndAnEnd(): void
    {
        $process = static fn (array $b) => (new Processor())->processConfiguration(new Configuration(new ToolGuardBundle(), null, 'tool_guard'), [['budgets' => ['x' => $b]]]);
        self::assertEquals(5.0, $process(['max' => 5, 'until' => self::FAR])['budgets']['x']['max']);
        foreach ([['until' => self::FAR], ['max' => 5], ['max' => 5, 'until' => 'never'], ['max' => 5, 'until' => 1798675200], ['max' => \INF, 'until' => self::FAR]] as $bad) {
            try {
                $process($bad);
                self::fail('accepted: '.json_encode($bad, \JSON_PARTIAL_OUTPUT_ON_ERROR));
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
