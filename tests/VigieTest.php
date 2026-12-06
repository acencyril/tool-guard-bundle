<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Tests;

use Acencyril\ToolGuardBundle\Approval\Approval;
use Acencyril\ToolGuardBundle\Approval\Approver;
use Acencyril\ToolGuardBundle\Approval\FilesystemApprovalStore;
use Acencyril\ToolGuardBundle\Decision;
use Acencyril\ToolGuardBundle\Guard;
use Acencyril\ToolGuardBundle\Invocation;
use Acencyril\ToolGuardBundle\Journal\JsonlJournal;
use Acencyril\ToolGuardBundle\Tests\Fixtures\Auth;
use Acencyril\ToolGuardBundle\Tests\Fixtures\ShopTools;
use Acencyril\ToolGuardBundle\Vigie\VigieApprovalStore;
use Acencyril\ToolGuardBundle\Vigie\VigieClient;
use Acencyril\ToolGuardBundle\Vigie\VigieJournal;
use Acencyril\ToolGuardBundle\Vigie\VigieStopStore;
use Acencyril\ToolGuardBundle\Vigie\VigieUnavailable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Held calls decided in VIGIE, stops pressed in VIGIE, journal sent to VIGIE. VIGIE is faked here. */
final class VigieTest extends TestCase
{
    private string $dir;
    /** @var array<string, array<string, mixed>> VIGIE's approvals, by id */
    private array $remote = [];
    /** @var list<array<string, mixed>> */
    private array $remoteStops = [];
    /** @var list<array<string, mixed>> */
    private array $remoteJournal = [];
    private bool $down = false;
    /** @var list<string> */
    private array $requests = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/tg-vigie-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function testAHeldCallWaitsInVigieAndRunsOnceItsServiceApproved(): void
    {
        [$guard, $store, $approver] = $this->wire();

        $d = $guard->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 180]));
        self::assertSame(Decision::PENDING, $d->verdict);
        $id = $d->approvalId;
        self::assertSame('pending', $this->remote[$id]['status'], 'VIGIE has it');
        self::assertSame('Bearer vg_test_token_0123456789', $this->requests[0] ?? null);
        self::assertSame(['orderId' => 'A-1', 'amount' => 180], $this->remote[$id]['arguments']);

        // nothing runs while VIGIE says pending
        self::assertSame(Approval::PENDING, $store->get($id)->status);

        // a person of the right service approves in VIGIE
        $this->remote[$id] = ['status' => 'approved', 'decidedBy' => 'sophie@acme.test', 'decidedAt' => '2026-12-07T10:05:00Z', 'queued' => true] + $this->remote[$id];
        $a = $store->get($id);
        self::assertSame([Approval::APPROVED, true, 'sophie@acme.test'], [$a->status, $a->queued, $a->decidedBy]);

        $ran = $approver->runApproved($id);
        self::assertSame('Refunded 180.00 € on A-1', $ran->result);
        self::assertFalse($ran->queued);
        self::assertSame(['Refunded 180.00 € on A-1', false], [$this->remote[$id]['result'], $this->remote[$id]['queued']], 'the result went back to VIGIE');

        $this->expectException(\LogicException::class);
        $approver->runApproved($id); // once
    }

    public function testARejectionInVigieNeverRuns(): void
    {
        [$guard, $store, $approver] = $this->wire();
        $id = $guard->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 180]))->approvalId;
        $this->remote[$id] = ['status' => 'rejected', 'decidedBy' => 'VIGIE', 'decidedAt' => '2026-12-07T11:00:00Z'] + $this->remote[$id];

        self::assertSame([], array_map(static fn (Approval $a) => $a->id, $store->all(Approval::PENDING)));
        self::assertSame(Approval::REJECTED, $store->all(Approval::REJECTED)[0]->status);
        $this->expectException(\LogicException::class);
        $approver->runApproved($id);
    }

    public function testAStopPressedInVigieRefusesAndVigieDownRefusesEverything(): void
    {
        [$guard] = $this->wire();
        self::assertTrue($guard->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 20]))->allowed());

        $this->remoteStops = [['scope' => 'agents', 'target' => null, 'by' => 'ines@acme.test', 'reason' => 'odd refunds', 'at' => '2026-12-07T10:00:00Z']];
        [$guard] = $this->wire(); // the stop list is kept a few seconds: a new store reads it now
        $d = $guard->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 20]));
        self::assertSame(Decision::DENY, $d->verdict);
        self::assertStringContainsString('ines@acme.test', $d->reason);

        $this->remoteStops = [];
        $this->down = true;
        [$guard] = $this->wire();
        self::assertSame(Decision::DENY, $guard->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 20]))->verdict, 'fail closed');
    }

    public function testANewHeldCallVigieCannotTakeIsNotHeldHereEither(): void
    {
        [, $store] = $this->wire();
        $this->down = true;
        $a = Approval::for(self::call('refund', ['orderId' => 'A-1', 'amount' => 180]), 'above 50');
        try {
            $store->save($a);
            self::fail('expected VigieUnavailable');
        } catch (VigieUnavailable) {
        }
        self::assertNull($store->get($a->id));
    }

    public function testTheJournalGoesToVigieAndStaysLocal(): void
    {
        [$guard] = $this->wire();
        $guard->decide(self::call('refund', ['orderId' => 'A-1', 'amount' => 20]));
        self::assertSame('refund', $this->remoteJournal[0]['tool'] ?? null);

        $this->down = true;
        [$guard, , , $journal] = $this->wire();
        $guard->decide(self::call('refund', ['orderId' => 'A-2', 'amount' => 20]));
        self::assertSame('refund', $journal->latest(1)[0]['tool'], 'VIGIE down: the call is still journaled here');
    }

    /** @return array{Guard, VigieApprovalStore, Approver, VigieJournal} */
    private function wire(): array
    {
        $client = new VigieClient(new MockHttpClient(fn (string $method, string $url, array $options) => $this->vigie($method, $url, $options)), 'https://vigie.test/api/v1', 'vg_test_token_0123456789');
        $store = new VigieApprovalStore(new FilesystemApprovalStore($this->dir.'/approvals'), $client);
        $journal = new VigieJournal(new JsonlJournal($this->dir.'/journal.jsonl'), $client);
        $stops = new VigieStopStore($client);
        $guard = new Guard($store, $journal, new Auth(), new ArrayAdapter(), null, 3, null, Guard::ENFORCE, null, [], false, $stops);
        $tools = new ShopTools();
        $approver = new Approver($store, new ServiceLocator([ShopTools::class => static fn () => $tools]), $journal, null, null, false, $stops);

        return [$guard, $store, $approver, $journal];
    }

    /** @param array<string, mixed> $options */
    private function vigie(string $method, string $url, array $options): MockResponse
    {
        if ($this->down) {
            return new MockResponse('', ['error' => 'connection refused']);
        }
        foreach ($options['normalized_headers']['authorization'] ?? [] as $h) {
            $this->requests[] = substr($h, \strlen('Authorization: '));
        }
        $path = substr((string) parse_url($url, \PHP_URL_PATH), \strlen('/api/v1'));
        $body = isset($options['body']) && \is_string($options['body']) && '' !== $options['body'] ? json_decode($options['body'], true) : null;
        $json = static fn ($d, int $code = 200) => new MockResponse(json_encode($d), ['http_code' => $code]);

        if ('/stops' === $path) {
            return $json($this->remoteStops);
        }
        if ('/journal' === $path) {
            $this->remoteJournal[] = $body;

            return new MockResponse('', ['http_code' => 204]);
        }
        if ('/approvals' === $path) {
            return $json(array_values($this->remote));
        }
        $id = substr($path, \strlen('/approvals/'));
        if ('GET' === $method) {
            return isset($this->remote[$id]) ? $json($this->remote[$id]) : $json(['error' => 'not found'], 404);
        }
        // PUT, as VIGIE does it: a new request starts pending; a pending one is changed only by a person
        if (!isset($this->remote[$id])) {
            $this->remote[$id] = ['status' => 'pending', 'decidedBy' => null, 'decidedAt' => null, 'result' => null, 'queued' => false] + $body;

            return $json($this->remote[$id], 201);
        }
        if ('pending' !== $this->remote[$id]['status']) {
            $this->remote[$id]['result'] = $body['result'] ?? null;
            $this->remote[$id]['queued'] = true === ($body['queued'] ?? false);
            if ('failed' === ($body['status'] ?? null)) {
                $this->remote[$id]['status'] = 'failed';
            }
        }

        return $json($this->remote[$id]);
    }

    private static function call(string $tool, array $args): Invocation
    {
        return new Invocation(Invocation::AGENT, $tool, ShopTools::class, $tool, $args, 'alice');
    }
}
