<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Vigie;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Talks to VIGIE, the control room where each service decides its own held calls
 * (its API under /api/v1, one token per agent). Any failure is a VigieUnavailable:
 * the stores above decide what that means (the stops fail closed).
 */
final class VigieClient
{
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $url,
        private readonly string $token,
        private readonly float $timeout = 5.0,
    ) {
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>|null the decoded answer; null for 404 and 204
     */
    public function request(string $method, string $path, ?array $body = null): ?array
    {
        if ('' === trim($this->url) || '' === trim($this->token)) {
            throw new VigieUnavailable('VIGIE is not configured (tool_guard.vigie.url and token).');
        }
        try {
            $response = $this->http->request($method, rtrim($this->url, '/').$path, array_filter([
                'headers' => ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'],
                'json' => $body,
                'timeout' => $this->timeout,
                'max_duration' => $this->timeout * 2,
            ], static fn ($v) => null !== $v));
            $status = $response->getStatusCode();
            if (404 === $status || 204 === $status) {
                return null;
            }
            if ($status >= 300) {
                throw new VigieUnavailable(sprintf('VIGIE answered %d to %s %s.', $status, $method, $path));
            }

            return $response->toArray(false);
        } catch (ExceptionInterface $e) {
            throw new VigieUnavailable(sprintf('VIGIE cannot be reached (%s %s): %s', $method, $path, $e->getMessage()), 0, $e);
        }
    }
}
