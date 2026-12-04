<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Tests;

use Acencyril\ToolGuardBundle\Decider\DeciderQuestion;
use Acencyril\ToolGuardBundle\Decider\TypeSafeDecider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** TypeSafe's Jev, against a mock HTTP client: no real call is ever made. */
final class TypeSafeDeciderTest extends TestCase
{
    private static function question(): DeciderQuestion
    {
        return new DeciderQuestion('refund', ['orderId' => 'A-1', 'amount' => 20], ['Refunds only for a damaged order.'], 'Does this refund respect the refund policy?', 'alice');
    }

    private static function answer(string $choice, float $p): MockResponse
    {
        return new MockResponse(json_encode(['model' => 'jev-1.14.0', 'answers' => ['policy' => [
            'type' => 'choice', 'choice' => $choice, 'probabilities' => ['allow' => 'allow' === $choice ? $p : 1 - $p, 'block' => 'block' === $choice ? $p : 1 - $p],
        ]], 'usage' => ['input_tokens' => 412, 'output_tokens' => 0]]));
    }

    public function testItAsksOneClosedQuestionAndReadsTheChoiceAndItsProbability(): void
    {
        $sent = [];
        $http = new MockHttpClient(function (string $method, string $url, array $o) use (&$sent) {
            $sent[] = [$method, $url, $o];

            return self::answer('block', 0.87);
        });
        $a = (new TypeSafeDecider($http, 'ts_secret', timeout: 2.0))->decide(self::question());

        self::assertSame('block', $a->choice);
        self::assertSame(0.87, $a->probability);
        self::assertSame('jev-1.14.0', $a->model);
        [$method, $url, $o] = $sent[0];
        self::assertSame('POST', $method);
        self::assertSame('https://api.typesafe.ai/v1/systemone', $url);
        self::assertContains('Authorization: Bearer ts_secret', $o['headers']);
        self::assertSame(2.0, $o['timeout']);
        self::assertSame(2.0, $o['max_duration']);
        $body = json_decode($o['body'], true);
        self::assertSame('jev-1.14.0', $body['model']);
        self::assertSame(['tool' => 'refund', 'arguments' => ['orderId' => 'A-1', 'amount' => 20]], $body['state']['action']);
        self::assertSame(['Refunds only for a damaged order.'], $body['state']['policy']);
        self::assertSame(['user' => 'alice'], $body['state']['caller']);
        self::assertSame('choice', $body['questions']['policy']['type']);
        self::assertSame(['allow', 'block'], array_keys($body['questions']['policy']['criteria']));
        self::assertStringStartsWith('Does this refund respect the refund policy?', $body['questions']['policy']['instructions']);
    }

    public function testEveryFailureIsAnErrorNeverAnAllow(): void
    {
        $cases = [
            'HTTP 500' => new MockResponse('{"error":"down"}', ['http_code' => 500]),
            'HTTP 401' => new MockResponse('{"error":"bad key"}', ['http_code' => 401]),
            'not JSON' => new MockResponse('<html>'),
            'no choice' => new MockResponse('{"answers":{}}'),
            'unknown option' => new MockResponse('{"answers":{"policy":{"choice":"maybe","probabilities":{"maybe":0.9}}}}'),
            'no probability' => new MockResponse('{"answers":{"policy":{"choice":"allow","probabilities":{}}}}'),
        ];
        foreach ($cases as $name => $response) {
            $a = (new TypeSafeDecider(new MockHttpClient($response), 'ts_secret'))->decide(self::question());
            self::assertTrue($a->failed(), $name);
            self::assertNull($a->choice, $name);
        }
    }

    public function testATimeoutIsAnErrorAndTheKeyNeverShows(): void
    {
        $http = new MockHttpClient(static fn () => throw new TransportException('Idle timeout reached for "https://api.typesafe.ai" with key ts_secret.'));
        $a = (new TypeSafeDecider($http, 'ts_secret'))->decide(self::question());
        self::assertTrue($a->failed());
        self::assertStringContainsString('timeout', (string) $a->error);
        self::assertStringNotContainsString('ts_secret', (string) $a->error);
    }

    public function testWithoutAKeyNothingIsSent(): void
    {
        $http = new MockHttpClient(static fn () => throw new \LogicException('no request may be sent'));
        $a = (new TypeSafeDecider($http, ''))->decide(self::question());
        self::assertTrue($a->failed());
        self::assertStringContainsString('no TypeSafe API key', (string) $a->error);
        self::assertSame('typesafe jev-1.14.0', (new TypeSafeDecider($http, null))->name());
    }
}
