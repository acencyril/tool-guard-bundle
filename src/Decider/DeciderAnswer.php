<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Decider;

/** What a decider answered: "allow" or "block" and how sure, or why there is no answer. */
final class DeciderAnswer
{
    private function __construct(
        public readonly ?string $choice,
        public readonly ?float $probability,
        public readonly ?string $model,
        public readonly ?string $error = null,
    ) {
    }

    public static function of(string $choice, float $probability, ?string $model = null): self
    {
        if (!\in_array($choice, [Decider::ALLOW, Decider::BLOCK], true)) {
            return self::error(sprintf('unknown choice "%s"', $choice), $model);
        }
        if (!is_finite($probability) || $probability < 0 || $probability > 1) {
            return self::error(sprintf('probability %s out of range', $probability), $model);
        }

        return new self($choice, $probability, $model);
    }

    public static function error(string $why, ?string $model = null): self
    {
        return new self(null, null, $model, $why);
    }

    public function failed(): bool
    {
        return null === $this->choice;
    }
}
