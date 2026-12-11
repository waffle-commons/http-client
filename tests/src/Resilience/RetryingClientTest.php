<?php

declare(strict_types=1);

namespace WaffleTests\Commons\HttpClient\Resilience;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Contracts\HttpClient\RetryPolicy;
use Waffle\Commons\HttpClient\Exception\CircuitOpenException;
use Waffle\Commons\HttpClient\Exception\NetworkException;
use Waffle\Commons\HttpClient\Exception\RequestException;
use Waffle\Commons\HttpClient\Resilience\CircuitBreakerClient;
use Waffle\Commons\HttpClient\Resilience\RetryingClient;
use WaffleTests\Commons\HttpClient\AbstractTestCase;

#[CoversClass(RetryingClient::class)]
final class RetryingClientTest extends AbstractTestCase
{
    /** @var list<int> */
    private array $waits = [];

    public function testASuccessIsReturnedWithoutWaiting(): void
    {
        $inner = new ScriptedClient([self::response(200)]);

        static::assertSame(200, $this->client($inner)->sendRequest(self::request())->getStatusCode());
        static::assertSame(1, $inner->calls);
        static::assertSame([], $this->waits);
    }

    public function testARetryableStatusIsRetried(): void
    {
        $inner = new ScriptedClient([self::response(503), self::response(200)]);

        static::assertSame(200, $this->client($inner)->sendRequest(self::request())->getStatusCode());
        static::assertSame(2, $inner->calls);
        static::assertCount(1, $this->waits);
        static::assertLessThanOrEqual(100, $this->waits[0] ?? -1);
    }

    public function testATransportFailureIsRetried(): void
    {
        $inner = new ScriptedClient([self::failure(), self::response(200)]);

        static::assertSame(200, $this->client($inner)->sendRequest(self::request())->getStatusCode());
        static::assertSame(2, $inner->calls);
    }

    public function testTheLastResponseIsReturnedOnceAttemptsRunOut(): void
    {
        $inner = new ScriptedClient([self::response(502), self::response(503), self::response(504)]);

        static::assertSame(504, $this->client($inner)->sendRequest(self::request())->getStatusCode());
        static::assertSame(3, $inner->calls);
    }

    public function testTheLastFailureIsThrownOnceAttemptsRunOut(): void
    {
        $inner = new ScriptedClient([self::failure(), self::failure(), self::failure()]);

        $this->expectException(NetworkException::class);

        try {
            $this->client($inner)->sendRequest(self::request());
        } finally {
            static::assertSame(3, $inner->calls);
        }
    }

    public function testANonIdempotentMethodIsNotRetried(): void
    {
        $inner = new ScriptedClient([self::response(503), self::response(200)]);

        static::assertSame(503, $this->client($inner)->sendRequest(self::request('POST'))->getStatusCode());
        static::assertSame(1, $inner->calls);
    }

    public function testANonIdempotentMethodIsRetriedWhenOptedIn(): void
    {
        $inner = new ScriptedClient([self::response(503), self::response(200)]);
        $client = $this->client($inner)->withPolicy(new RetryPolicy(3, 10, 100, 10_000, true));

        static::assertSame(200, $client->sendRequest(self::request('POST'))->getStatusCode());
    }

    public function testRetryAfterMayExceedTheBackoffCap(): void
    {
        $inner = new ScriptedClient([self::response(429)->withHeader('Retry-After', '2'), self::response(200)]);

        $this->client($inner)->sendRequest(self::request());

        static::assertSame([2000], $this->waits);
    }

    public function testNoWaitStartsThatWouldOverrunTheBudget(): void
    {
        $inner = new ScriptedClient([self::response(503)->withHeader('Retry-After', '60'), self::response(200)]);

        static::assertSame(503, $this->client($inner)->sendRequest(self::request())->getStatusCode());
        static::assertSame([], $this->waits);
    }

    /** @return iterable<string, array{string}> */
    public static function hugeRetryAfters(): iterable
    {
        yield 'past the integer range once in milliseconds' => ['9300000000000000'];
        yield 'twenty digits' => ['99999999999999999999'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hugeRetryAfters')]
    public function testAHugeRetryAfterIsAWaitBeyondTheBudget(string $seconds): void
    {
        $single = new ScriptedClient([self::response(503)->withHeader('Retry-After', $seconds), self::response(200)]);
        $batch = new ScriptedSettlingClient([
            'https://a.example.com/' => [self::response(503)->withHeader('Retry-After', $seconds), self::response(200)],
        ]);

        static::assertSame(503, $this->client($single)->sendRequest(self::request())->getStatusCode());
        static::assertSame(
            ['a' => 503],
            self::summary($this->client($batch)->settleRequests(['a' => self::requestTo('https://a.example.com/')])),
        );
        static::assertSame([], $this->waits);
    }

    public function testTheLargestBudgetIsAccepted(): void
    {
        $policy = new RetryPolicy(budgetMs: RetryPolicy::MAX_BUDGET_MS);

        static::assertSame(
            200,
            new RetryingClient(new ScriptedClient([self::response(200)]), $policy)
                ->withPolicy($policy)
                ->sendRequest(self::request())
                ->getStatusCode(),
        );
    }

    /** @deprecated since 0.1.0-beta8: tests the deprecated one-day ceiling (B15); removed with it in 1.0.0-RC1 */
    #[IgnoreDeprecations]
    public function testTheOneDayCeilingIsDeprecatedForThePolicyOne(): void
    {
        // D-112: RetryPolicy caps a budget at 120 000 ms, so the client's own one-day check could never fire.
        $this->expectUserDeprecationMessageMatches('/RetryingClient::MAX_BUDGET_MS is deprecated since 0\.1\.0-beta8/');

        static::assertSame(86_400_000, RetryingClient::MAX_BUDGET_MS);
    }

    public function testAFailureIsThrownWhenTheBudgetLeavesNoRoom(): void
    {
        // The first attempt alone outlasts the 1 ms budget, so no wait fits and its failure is thrown as is.
        $inner = new class(self::failure()) implements ClientInterface {
            public int $calls = 0;

            public function __construct(
                private readonly NetworkException $failure,
            ) {}

            #[\Override]
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->calls++;
                usleep(3_000);

                throw $this->failure;
            }
        };
        $client = $this->client($inner)->withPolicy(new RetryPolicy(3, 1, 1, 1));

        try {
            $client->sendRequest(self::request());
            static::fail('The failure was not thrown.');
        } catch (NetworkException $failure) {
            static::assertSame('Connection reset', $failure->getMessage());
        }

        static::assertSame(1, $inner->calls);
        static::assertSame([], $this->waits);
    }

    public function testABatchRetriesOnlyWhatFailedAndKeepsItsKeyOrder(): void
    {
        $inner = new ScriptedSettlingClient([
            'https://a.example.com/' => [self::response(503), self::response(200)],
            'https://b.example.com/' => [self::response(200)],
            'https://c.example.com/' => [self::failure(), self::response(201)],
        ]);

        $outcomes = $this->client($inner)->settleRequests([
            'a' => self::requestTo('https://a.example.com/'),
            'b' => self::requestTo('https://b.example.com/'),
            'c' => self::requestTo('https://c.example.com/'),
        ]);

        static::assertSame(['a' => 200, 'b' => 200, 'c' => 201], self::summary($outcomes));
        static::assertSame(
            [
                ['https://a.example.com/', 'https://b.example.com/', 'https://c.example.com/'],
                ['https://a.example.com/', 'https://c.example.com/'],
            ],
            $inner->batches,
        );
        static::assertCount(1, $this->waits);
        static::assertLessThanOrEqual(10, $this->waits[0] ?? -1);
    }

    public function testAWaveWaitsForTheLongestDelayItCarries(): void
    {
        $inner = new ScriptedSettlingClient([
            'https://a.example.com/' => [self::response(429)->withHeader('Retry-After', '2'), self::response(200)],
            'https://b.example.com/' => [self::response(503), self::response(200)],
        ]);

        $this->client($inner)->settleRequests([
            self::requestTo('https://a.example.com/'),
            self::requestTo('https://b.example.com/'),
        ]);

        static::assertSame([2000], $this->waits);
    }

    public function testEachRequestOfABatchKeepsItsOwnAttempts(): void
    {
        $inner = new ScriptedSettlingClient([
            'https://a.example.com/' => [self::response(503), self::response(503), self::response(504)],
            'https://b.example.com/' => [self::response(503)],
        ]);

        $outcomes = $this->client($inner)->settleRequests([
            'get' => self::requestTo('https://a.example.com/'),
            'post' => self::requestTo('https://b.example.com/', 'POST'),
        ]);

        static::assertSame(['get' => 504, 'post' => 503], self::summary($outcomes));
        // The first wave goes out as a batch; a lone retry goes through sendRequest().
        static::assertSame([['https://a.example.com/', 'https://b.example.com/']], $inner->batches);
        static::assertSame(['https://a.example.com/', 'https://a.example.com/'], $inner->sent);
    }

    public function testNoWaveStartsThatWouldOverrunTheBudget(): void
    {
        $inner = new ScriptedSettlingClient([
            'https://a.example.com/' => [self::response(503)->withHeader('Retry-After', '60'), self::response(200)],
            'https://b.example.com/' => [self::response(200)],
        ]);

        $outcomes = $this->client($inner)->settleRequests([
            'a' => self::requestTo('https://a.example.com/'),
            'b' => self::requestTo('https://b.example.com/'),
        ]);

        static::assertSame(['a' => 503, 'b' => 200], self::summary($outcomes));
        static::assertSame([], $this->waits);
    }

    public function testARefusedOrForgottenRequestIsNeverRetried(): void
    {
        $storage = new RecordingCircuitStorage(['https://b.example.com:443']);
        $inner = new ScriptedSettlingClient([
            'https://a.example.com/' => [self::response(503), self::response(200)],
            'https://c.example.com/' => [self::response(200)],
        ], forget: ['d']);

        $outcomes = $this->client(new CircuitBreakerClient($inner, $storage))->settleRequests([
            'a' => self::requestTo('https://a.example.com/'),
            'b' => self::requestTo('https://b.example.com/'),
            'c' => self::requestTo('https://c.example.com/'),
            'd' => self::requestTo('https://d.example.com/'),
        ]);

        static::assertSame(
            [
                'a' => 200,
                'b' => CircuitOpenException::class,
                'c' => 200,
                'd' => RequestException::class,
            ],
            self::summary($outcomes),
        );
        // Every attempt asks the breaker again, the retry of `a` included.
        static::assertSame(
            [
                'https://a.example.com:443',
                'https://b.example.com:443',
                'https://c.example.com:443',
                'https://d.example.com:443',
                'https://a.example.com:443',
            ],
            $storage->acquired,
        );
    }

    public function testAFailFastBatchThrowsTheFirstFinalFailure(): void
    {
        $failure = self::failure();
        $inner = new ScriptedSettlingClient([
            'https://a.example.com/' => [self::response(200)],
            'https://b.example.com/' => [$failure, $failure, $failure],
        ]);

        try {
            $this->client($inner)->sendRequests([
                self::requestTo('https://a.example.com/'),
                self::requestTo('https://b.example.com/'),
            ]);
            static::fail('The failure that outlived its retries must fail the batch.');
        } catch (NetworkException $e) {
            static::assertSame($failure, $e);
        }
    }

    public function testAFailFastBatchReturnsEveryResponseOnceRetried(): void
    {
        $inner = new ScriptedSettlingClient([
            'https://a.example.com/' => [self::response(502), self::response(200)],
            'https://b.example.com/' => [self::response(204)],
        ]);

        $responses = $this->client($inner)->sendRequests([
            'a' => self::requestTo('https://a.example.com/'),
            'b' => self::requestTo('https://b.example.com/'),
        ]);

        static::assertSame(['a' => 200, 'b' => 204], self::summary($responses));
    }

    public function testAPromiseRetriesOnceItIsWaitedOn(): void
    {
        $inner = new ScriptedClient([self::response(503), self::response(200)]);

        $promise = $this->client($inner)->promise(self::request());
        $callsBeforeWait = $inner->calls;

        static::assertSame(200, $promise->wait()->getStatusCode());
        static::assertSame(0, $callsBeforeWait);
        static::assertSame(2, $inner->calls);
    }

    private function client(ClientInterface $inner): RetryingClient
    {
        return new RetryingClient($inner, new RetryPolicy(3, 10, 100, 10_000), function (int $ms): void {
            $this->waits[] = $ms;
        });
    }

    /**
     * Each outcome as its status code, or as the class of the exception it failed with, keyed like the batch.
     *
     * @param array<array-key, ResponseInterface|ClientExceptionInterface> $outcomes
     *
     * @return array<array-key, int|string>
     */
    private static function summary(array $outcomes): array
    {
        $summary = [];
        foreach ($outcomes as $key => $outcome) {
            $summary[$key] = $outcome instanceof ResponseInterface ? $outcome->getStatusCode() : $outcome::class;
        }

        return $summary;
    }

    private static function request(string $method = 'GET'): RequestInterface
    {
        return new Psr17Factory()->createRequest($method, 'https://api.example.com/orders');
    }

    private static function requestTo(string $uri, string $method = 'GET'): RequestInterface
    {
        return new Psr17Factory()->createRequest($method, $uri);
    }

    private static function response(int $status): ResponseInterface
    {
        return new Psr17Factory()->createResponse($status);
    }

    private static function failure(): NetworkException
    {
        return new NetworkException(self::request(), 'Connection reset');
    }
}
