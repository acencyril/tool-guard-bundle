<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Decider;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * TypeSafe AI's decision model (Jev) on its own API: POST {base_url}/systemone with a Bearer key,
 * a state (the policy, the tool and its arguments, who asks) and one closed question with two
 * options, "allow" and "block". The answer is the chosen option and its probability.
 *
 * One try, a short timeout: a guard that waits holds the agent up. Any error, timeout, refused key or
 * unreadable answer is DeciderAnswer::error(), which the guard turns into a refusal: never an allow
 * by default. The key never appears in an error.
 */
final class TypeSafeDecider implements Decider
{
    public const BASE_URL = 'https://api.typesafe.ai/v1';
    public const MODEL = 'jev-1.14.0';
    private const QUESTION = 'policy';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ?string $apiKey,
        private readonly string $model = self::MODEL,
        private readonly string $baseUrl = self::BASE_URL,
        private readonly float $timeout = 3.0,
    ) {
    }

    public function decide(DeciderQuestion $question): DeciderAnswer
    {
        $key = trim((string) $this->apiKey);
        if ('' === $key) {
            return DeciderAnswer::error('no TypeSafe API key (tool_guard.decider.typesafe.api_key, or TYPESAFE_API_KEY)', $this->model);
        }
        try {
            $response = $this->http->request('POST', rtrim($this->baseUrl, '/').'/systemone', [
                'auth_bearer' => $key,
                'json' => ['model' => $this->model, 'state' => $question->state(), 'questions' => self::questions($question)],
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout,
            ]);
            $status = $response->getStatusCode();
            if (200 !== $status) {
                return DeciderAnswer::error(sprintf('TypeSafe answered HTTP %d', $status), $this->model);
            }
            $data = $response->toArray(false);
        } catch (\Throwable $e) {
            // a timeout, the network, a body that is not JSON: no answer, so no allow
            return DeciderAnswer::error(sprintf('TypeSafe did not answer (%s)', str_replace($key, '***', $e->getMessage())), $this->model);
        }
        $answer = $data['answers'][self::QUESTION] ?? null;
        $model = \is_string($data['model'] ?? null) ? $data['model'] : $this->model;
        if (!\is_array($answer) || !\is_string($answer['choice'] ?? null)) {
            return DeciderAnswer::error('TypeSafe gave no choice', $model);
        }
        $p = $answer['probabilities'][$answer['choice']] ?? null;
        if (!\is_int($p) && !\is_float($p)) {
            return DeciderAnswer::error('TypeSafe gave no probability for its choice', $model);
        }

        return DeciderAnswer::of($answer['choice'], (float) $p, $model);
    }

    public function name(): string
    {
        return 'typesafe '.$this->model;
    }

    /** @return array<string, mixed> */
    private static function questions(DeciderQuestion $q): array
    {
        // plain option names that say what they do: these models follow the name more than the definition
        return [self::QUESTION => [
            'type' => 'choice',
            'instructions' => $q->question.' The action has not run yet; it would run with exactly these arguments.',
            'criteria' => [
                Decider::ALLOW => 'The action respects every rule of the policy, with these exact arguments: it may run.',
                Decider::BLOCK => 'The action breaks a rule of the policy, or relies on an exception the state does not prove: it must not run.',
            ],
        ]];
    }
}
