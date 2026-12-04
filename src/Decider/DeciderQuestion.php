<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Decider;

/** What a decider is shown: the tool, its exact arguments, who asks, the policy and the closed question. */
final class DeciderQuestion
{
    /**
     * @param array<string, mixed> $arguments as the model sent them
     * @param list<string>         $policy
     */
    public function __construct(
        public readonly string $tool,
        public readonly array $arguments,
        public readonly array $policy,
        public readonly string $question,
        public readonly ?string $user = null,
        public readonly ?string $agent = null,
    ) {
    }

    /**
     * The state a decision model reads, as plain data.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $state = ['policy' => $this->policy, 'action' => ['tool' => $this->tool, 'arguments' => $this->arguments]];
        if (null !== $this->user || null !== $this->agent) {
            $state['caller'] = array_filter(['user' => $this->user, 'agent' => $this->agent], static fn ($v) => null !== $v);
        }

        return $state;
    }
}
