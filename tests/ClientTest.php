<?php

declare(strict_types=1);

namespace Bugstack\Tests;

use Bugstack\Client;
use Bugstack\RequestInfo;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    /** @param array<string, mixed> $extra */
    private function client(Recording $t, array $extra = []): Client
    {
        return new Client($extra + ['api_key' => 'bsk_test', 'transport' => $t, 'send_at_once' => false], []);
    }

    private function thrown(): \Throwable
    {
        try {
            $o = null;
            $o->total();
        } catch (\Throwable $e) {
            return $e;
        }
        throw new \LogicException('unreachable');
    }

    public function testSendsTheErrorInTheIngestShape(): void
    {
        $t = new Recording();
        $c = $this->client($t, ['environment' => 'staging', 'release' => 'abc123']);
        self::assertTrue($c->capture($this->thrown(), new RequestInfo('/api/orders/{id}', 'GET', 500)));
        $c->flush();
        $p = $t->last();
        self::assertSame('Error', $p['error']['name']);
        self::assertStringStartsWith('Error: Call to a member function total() on null in ' . __FILE__ . ':', $p['error']['stackTrace']);
        self::assertStringContainsString('Stack trace:', $p['error']['stackTrace']);
        self::assertSame('php', $p['environment']['language']);
        self::assertSame('staging', $p['environment']['environment']);
        self::assertSame(['route' => '/api/orders/{id}', 'method' => 'GET', 'statusCode' => 500], $p['request']);
        self::assertSame(['release' => 'abc123'], $p['metadata']);
        self::assertArrayNotHasKey('file', $p['error']);
        self::assertArrayNotHasKey('function', $p['error']);
    }

    public function testTheStackNeverCarriesArgumentValues(): void
    {
        $secret = static function (string $password): void {
            throw new \RuntimeException('login failed', 0, new \LogicException('inner'));
        };
        try {
            $secret('hunter2-password');
        } catch (\Throwable $e) {
            $text = Client::stackText($e);
        }
        self::assertStringNotContainsString('hunter2', $text);
        self::assertMatchesRegularExpression('/^RuntimeException: login failed in .+ClientTest\.php:\d+\nStack trace:\n#0 .+ClientTest\.php\(\d+\): .+\(\)$/m', $text);
        self::assertStringContainsString("\n\nPrevious: LogicException: inner in ", $text);
    }

    public function testDoesNothingWithoutAnApiKey(): void
    {
        $t = new Recording();
        $c = new Client(['transport' => $t], []);
        self::assertFalse($c->capture($this->thrown()));
        $c->flush();
        self::assertSame(0, $t->calls);
    }

    public function testReadsTheKeyAndSettingsFromTheEnvironment(): void
    {
        $c = new Client([], [
            'BUGSTACK_API_KEY' => 'bsk_env',
            'BUGSTACK_ENDPOINT' => 'http://localhost:9/ingest',
            'BUGSTACK_ENVIRONMENT' => 'dev',
            'BUGSTACK_RELEASE' => 'r1',
        ]);
        self::assertTrue($c->enabled);
        self::assertSame('bsk_env', $c->apiKey);
        self::assertSame('http://localhost:9/ingest', $c->endpoint);
        self::assertSame('dev', $c->environment);
        self::assertSame('r1', $c->release);
    }

    public function testSendsARepeatOnceInsideTheDedupWindow(): void
    {
        $t = new Recording();
        $c = $this->client($t);
        $e = $this->thrown();
        self::assertTrue($c->capture($e));
        self::assertFalse($c->capture($e));
        $c->flush();
        self::assertCount(1, $t->sent);
    }

    public function testBeforeSendCanEditOrDrop(): void
    {
        $t = new Recording();
        $c = $this->client($t, ['dedup_window' => 0, 'before_send' => static function ($ev) {
            if (\str_contains($ev->message, 'drop')) {
                return null;
            }
            $ev->message = 'scrubbed';
            $ev->metadata['tenant'] = 't-1';
            return $ev;
        }]);
        self::assertFalse($c->capture(new \RuntimeException('please drop me')));
        self::assertTrue($c->capture(new \RuntimeException('card 4111')));
        $c->flush();
        self::assertCount(1, $t->sent);
        self::assertSame('scrubbed', $t->last()['error']['message']);
        self::assertSame('t-1', $t->last()['metadata']['tenant']);
    }

    public function testRetriesAServerErrorOnceAndGivesUpOnARefusal(): void
    {
        $retry = new Recording([503, 202]);
        $c = $this->client($retry);
        $c->capture($this->thrown());
        $c->flush();
        self::assertSame(2, $retry->calls);

        $refused = new Recording([401]);
        $r = $this->client($refused);
        $r->capture($this->thrown());
        $r->flush();
        self::assertSame(1, $refused->calls);
    }

    public function testARequestErrorIsSentOnlyIfTheResponseEndsInA5xx(): void
    {
        $status = 404;
        $t = new Recording();
        $c = $this->client($t, ['response_status' => static function () use (&$status) {
            return $status;
        }, 'dedup_window' => 0]);
        $c->capture(new \RuntimeException('mapped to a 404'), new RequestInfo('/api/x', 'GET', 500), true);
        $c->flush();
        self::assertCount(0, $t->sent);

        $status = 503;
        $c->capture(new \RuntimeException('a real failure'), new RequestInfo('/api/x', 'GET', 500), true);
        $c->flush();
        self::assertCount(1, $t->sent);
        self::assertSame(503, $t->last()['request']['statusCode']);

        $status = false; // no status known (the command line): sent
        $c->capture(new \RuntimeException('no status'), new RequestInfo('/api/x', 'GET', 500), true);
        $c->flush();
        self::assertCount(2, $t->sent);
    }

    public function testOnTheCommandLineAnErrorIsSentAtOnce(): void
    {
        $t = new Recording();
        $c = new Client(['api_key' => 'bsk_test', 'transport' => $t, 'send_at_once' => true], []);
        $c->capture($this->thrown());
        self::assertCount(1, $t->sent);
    }

    public function testNeverThrowsIntoTheApplication(): void
    {
        $broken = new class implements \Bugstack\Transport {
            public function send(string $json): int
            {
                throw new \RuntimeException('connection refused');
            }
        };
        $c = new Client(['api_key' => 'bsk_test', 'transport' => $broken, 'send_at_once' => false], []);
        self::assertTrue($c->capture($this->thrown()));
        $c->flush();
        $hook = $this->client(new Recording(), ['before_send' => static fn () => throw new \LogicException('hook bug')]);
        self::assertFalse($hook->capture($this->thrown()));
    }

    public function testNamesAMessagelessExceptionByItsClassAndCapsTheMessage(): void
    {
        $t = new Recording();
        $c = $this->client($t, ['dedup_window' => 0]);
        $c->capture(new \DomainException());
        $c->capture(new \RuntimeException(\str_repeat('x', 20000)));
        $c->flush();
        self::assertSame('DomainException', \json_decode($t->sent[0], true)['error']['message']);
        self::assertSame(Client::MAX_MESSAGE, \strlen($t->last()['error']['message']));
    }
}
