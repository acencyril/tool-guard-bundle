<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Tests;

use Acencyril\ToolGuardBundle\Approval\FilesystemApprovalStore;
use Acencyril\ToolGuardBundle\Attribute\PolicyCheck;
use Acencyril\ToolGuardBundle\Decider\Decider;
use Acencyril\ToolGuardBundle\Decider\DeciderAnswer;
use Acencyril\ToolGuardBundle\Decider\DeciderQuestion;
use Acencyril\ToolGuardBundle\Decider\FakeDecider;
use Acencyril\ToolGuardBundle\Decision;
use Acencyril\ToolGuardBundle\Event\ToolCallDecided;
use Acencyril\ToolGuardBundle\Guard;
use Acencyril\ToolGuardBundle\Invocation;
use Acencyril\ToolGuardBundle\Journal\JsonlJournal;
use Acencyril\ToolGuardBundle\Profiler\ToolGuardDataCollector;
use Acencyril\ToolGuardBundle\Tests\Fixtures\Auth;
use Acencyril\ToolGuardBundle\Tests\Fixtures\PolicyTools;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** #[PolicyCheck]: a decision model asked after the rules in code, never instead of them. No real model. */
final class PolicyCheckTest extends TestCase
{
    private string $dir;
    private FilesystemApprovalStore $store;
    private JsonlJournal $journal;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/tg-pc-'.bin2hex(random_bytes(4));
        $this->store = new FilesystemApprovalStore($this->dir.'/approvals');
        $this->journal = new JsonlJournal($this->dir.'/journal.jsonl');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    private function guard(?Decider $decider, string $mode = Guard::ENFORCE, ?EventDispatcher $events = null): Guard
    {
        return new Guard($this->store, $this->journal, new Auth(), new ArrayAdapter(), $events, mode: $mode, decider: $decider);
    }

    private static function call(string $method, array $args, ?string $agent = null): Invocation
    {
        return new Invocation(Invocation::AGENT, $method, PolicyTools::class, $method, $args, 'alice', $agent);
    }

    public function testASureAllowRunsAndTheJournalKeepsTheDecision(): void
    {
        $fake = new FakeDecider(DeciderAnswer::of(Decider::ALLOW, 0.93, 'jev-test'));
        $d = $this->guard($fake)->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 20], 'support'));

        self::assertTrue($d->allowed());
        self::assertSame(['verdict' => 'allow', 'probability' => 0.93, 'model' => 'jev-test'], $d->check);
        self::assertSame(['verdict' => 'allow', 'probability' => 0.93, 'model' => 'jev-test'], $this->journal->latest(1)[0]['check']);
        self::assertNull($this->journal->verify(), 'the chain holds with the decision in it');

        self::assertCount(1, $fake->asked);
        $q = $fake->asked[0];
        self::assertSame(PolicyTools::QUESTION, $q->question);
        self::assertSame([
            'policy' => PolicyTools::POLICY,
            'action' => ['tool' => 'refund', 'arguments' => ['orderId' => 'A-1', 'amount' => 20]],
            'caller' => ['user' => 'alice', 'agent' => 'support'],
        ], $q->state());
    }

    public function testASureBlockRefuses(): void
    {
        $d = $this->guard(new FakeDecider(DeciderAnswer::of(Decider::BLOCK, 0.91, 'jev-test')))->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 20]));

        self::assertSame(Decision::DENY, $d->verdict);
        self::assertSame('the policy check judged it against the policy (block at 0.91)', $d->reason);
        self::assertStringContainsString('Refused by policy', $d->messageForModel());
        self::assertSame('block', $this->journal->latest(1)[0]['check']['verdict']);
    }

    public function testUnsureRefusesByDefaultOrGoesToAHuman(): void
    {
        $d = $this->guard(new FakeDecider(DeciderAnswer::of(Decider::ALLOW, 0.62)))->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 20]));
        self::assertSame(Decision::DENY, $d->verdict, 'an unsure allow is no allow');
        self::assertSame('the policy check is not sure enough (allow at 0.62, below 0.8)', $d->reason);

        $held = $this->guard(new FakeDecider(DeciderAnswer::of(Decider::BLOCK, 0.7, 'jev-test')))->decide(self::call('gesture', ['orderId' => 'A-1', 'amount' => 10]));
        self::assertSame(Decision::PENDING, $held->verdict);
        self::assertNotEmpty($held->approvalId);
        self::assertSame('the policy check is not sure enough (block at 0.7, below 0.9)', $this->store->get((string) $held->approvalId)?->reason);
        self::assertSame(['verdict' => 'block', 'probability' => 0.7, 'model' => 'jev-test'], $held->check);
        self::assertSame('pending', $this->journal->latest(1)[0]['verdict']);
        self::assertSame('block', $this->journal->latest(1)[0]['check']['verdict']);
    }

    public function testNoAnswerNeverAllows(): void
    {
        $error = $this->guard(new FakeDecider(DeciderAnswer::error('TypeSafe did not answer (timeout)', 'jev-test')))->decide(self::call('gesture', ['orderId' => 'A-1', 'amount' => 10]));
        self::assertSame(Decision::DENY, $error->verdict, 'an error refuses, even where unsure goes to a human');
        self::assertSame('the policy check could not decide (TypeSafe did not answer (timeout))', $error->reason);
        self::assertSame('error', $this->journal->latest(1)[0]['check']['verdict']);

        $throws = $this->guard(new FakeDecider(static fn () => throw new \RuntimeException('boom')))->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 20]));
        self::assertSame(Decision::DENY, $throws->verdict);

        $none = $this->guard(null)->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 20]));
        self::assertSame(Decision::DENY, $none->verdict);
        self::assertStringContainsString('none is configured', (string) $none->reason);

        self::assertTrue(DeciderAnswer::of('maybe', 0.9)->failed(), 'an option nobody offered is no answer');
        self::assertTrue(DeciderAnswer::of(Decider::ALLOW, 1.2)->failed());
    }

    public function testARuleInCodeAlwaysWinsAndTheModelIsNotAsked(): void
    {
        $fake = new FakeDecider(DeciderAnswer::of(Decider::ALLOW, 0.99));
        $guard = $this->guard($fake);

        self::assertSame('permission "ORDER_VIEW" not granted for orderId "B-7"', $guard->decide(self::call('refund', ['orderId' => 'B-7', 'amount' => 20]))->reason);
        self::assertSame('amount 5000 is above the limit of 1000', $guard->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 5000]))->reason);
        $held = $guard->decide(self::call('newsletter', ['subject' => 'sale']));
        self::assertSame(Decision::PENDING, $held->verdict, 'a call a rule holds goes to a human, whatever the model would say');
        self::assertSame('every email to all customers is reviewed', $held->reason);
        self::assertSame([], $fake->asked, 'the model is never asked to overrule a rule');
        self::assertArrayNotHasKey('check', $this->journal->latest(1)[0]);
    }

    public function testObserveModeRunsButRecordsWhatTheModelSaid(): void
    {
        $events = new EventDispatcher();
        $collector = new ToolGuardDataCollector();
        $events->addListener(ToolCallDecided::class, $collector->onDecision(...));
        $d = $this->guard(new FakeDecider(DeciderAnswer::of(Decider::BLOCK, 0.95, 'jev-test')), Guard::OBSERVE, $events)->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 20]));

        self::assertTrue($d->allowed());
        $entry = $this->journal->latest(1)[0];
        self::assertSame('deny', $entry['would']);
        self::assertSame(['verdict' => 'block', 'probability' => 0.95, 'model' => 'jev-test'], $entry['check']);

        $collector->collect(new Request(), new Response());
        self::assertSame(['verdict' => 'block', 'probability' => 0.95, 'model' => 'jev-test'], $collector->getCalls()[0]['check']);
    }

    public function testTheRulesInWordsNameTheDecider(): void
    {
        $lines = $this->guard(new FakeDecider())->describe(PolicyTools::class, 'gesture');
        self::assertSame(['#[PolicyCheck] "Does this goodwill gesture respect the policy?" by fake, sure at 0.9, otherwise: held for a human'], $lines);
        self::assertStringContainsString('no decider configured', $this->guard(null)->describe(PolicyTools::class, 'refund')[2]);
        self::assertTrue($this->guard(null)->guards(PolicyTools::class, 'gesture'));
    }

    public function testTheAttributeRefusesACoinToss(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PolicyCheck('Is it fine?', threshold: 0.5);
    }

    public function testTheFakeDeciderAnswersInOrderThenRepeats(): void
    {
        $fake = new FakeDecider(DeciderAnswer::of(Decider::BLOCK, 0.9), static fn (DeciderQuestion $q) => DeciderAnswer::of($q->arguments['amount'] > 30 ? Decider::BLOCK : Decider::ALLOW, 0.85));
        $q = static fn (int $amount) => new DeciderQuestion('refund', ['amount' => $amount], [], 'ok?');
        self::assertSame(Decider::BLOCK, $fake->decide($q(1))->choice);
        self::assertSame(Decider::ALLOW, $fake->decide($q(10))->choice);
        self::assertSame(Decider::BLOCK, $fake->decide($q(40))->choice);
    }
}
