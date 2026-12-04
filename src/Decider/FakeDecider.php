<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Decider;

/**
 * A decider for tests: no model, no network. It answers what it is told, in order, then repeats
 * the last answer; each question is kept in $asked.
 *
 *     new FakeDecider(DeciderAnswer::of('block', 0.93));
 *     new FakeDecider(fn (DeciderQuestion $q) => DeciderAnswer::of($q->arguments['amount'] > 30 ? 'block' : 'allow', 0.9));
 */
final class FakeDecider implements Decider
{
    /** @var list<DeciderQuestion> */
    public array $asked = [];

    /** @var list<DeciderAnswer|\Closure(DeciderQuestion): DeciderAnswer> */
    private array $answers;

    public function __construct(DeciderAnswer|\Closure ...$answers)
    {
        $this->answers = [] === $answers ? [DeciderAnswer::of(Decider::ALLOW, 1.0, 'fake')] : array_values($answers);
    }

    public function decide(DeciderQuestion $question): DeciderAnswer
    {
        $this->asked[] = $question;
        $next = \count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];

        return $next instanceof \Closure ? $next($question) : $next;
    }

    public function name(): string
    {
        return 'fake';
    }
}
