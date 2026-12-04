<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Tests\App;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Answers like TypeSafe's API: block above 30, allow below, both 0.9 sure. Never reaches the network. */
final class FakeTypeSafe extends MockHttpClient
{
    /** @var list<array{url: string, body: array<string, mixed>}> */
    public static array $sent = [];

    public function __construct()
    {
        parent::__construct(static function (string $method, string $url, array $o): MockResponse {
            $body = json_decode($o['body'], true);
            self::$sent[] = ['url' => $url, 'body' => $body];
            $choice = $body['state']['action']['arguments']['amount'] > 30 ? 'block' : 'allow';

            return new MockResponse(json_encode(['model' => 'jev-1.14.0', 'answers' => ['policy' => ['type' => 'choice', 'choice' => $choice, 'probabilities' => [$choice => 0.9]]]]));
        });
    }
}
