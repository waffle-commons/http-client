<?php

declare(strict_types=1);

namespace Waffle\Commons\HttpClient\Resilience;

use Closure;
use InvalidArgumentException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Waffle\Commons\Contracts\HttpClient\PromiseInterface;
use Waffle\Commons\Contracts\HttpClient\RetryPolicy;
use Waffle\Commons\Contracts\HttpClient\SettlingClientInterface;

/**
 * Bounded retries around any PSR-18 client ([NET-02], RFC-024 §3.1, §3.3). Stateless.
 *
 * A transport failure or a `429`/`502`/`503`/`504` is retried with exponential backoff and full jitter, for
 * idempotent methods only unless the policy opts in. A numeric `Retry-After` may exceed the backoff cap; no
 * wait starts that would overrun the policy's budget, and the last response or failure is returned then.
 * Every attempt goes through the inner client again — its SSRF guard and, when the inner client is a
 * {@see CircuitBreakerClient}, its breaker, whose refusal is never retried.
 *
 * A concurrent batch retries in waves: each request keeps its own attempts, backoff, `Retry-After` and
 * budget, and the requests to retry go out again together once the longest of their waits has passed. A
 * promise runs the retries when it is waited on.
 */
final readonly class RetryingClient implements ClientInterface, SettlingClientInterface
{
    /** The longest retry budget a policy may carry here: one day, in milliseconds. */
    public const int MAX_BUDGET_MS = 86_400_000;

    private const array IDEMPOTENT = ['GET', 'HEAD', 'OPTIONS', 'PUT', 'DELETE'];

    /**
     * @param (Closure(int): void)|null $sleep Waits the given milliseconds; `usleep` when null.
     *
     * @throws InvalidArgumentException When the policy's budget exceeds {@see self::MAX_BUDGET_MS}.
     */
    public function __construct(
        private ClientInterface $inner,
        private RetryPolicy $policy = new RetryPolicy(),
        private ?Closure $sleep = null,
    ) {
        self::assertBounded($policy);
    }

    /**
     * A copy with another policy: the per-request override is an immutable wither.
     *
     * @throws InvalidArgumentException When the policy's budget exceeds {@see self::MAX_BUDGET_MS}.
     */
    public function withPolicy(RetryPolicy $policy): self
    {
        self::assertBounded($policy);

        return clone($this, ['policy' => $policy]);
    }

    /** A bounded budget keeps every wait computed from it within the integer range. */
    private static function assertBounded(RetryPolicy $policy): void
    {
        if ($policy->budgetMs > self::MAX_BUDGET_MS) {
            throw new InvalidArgumentException('A retry budget is at most one day (86400000 ms).');
        }
    }

    #[\Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $started = hrtime(true);
        $attempts = $this->attemptsFor($request);

        for ($attempt = 1; $attempt < $attempts; $attempt++) {
            $outcome = Settlement::one($this->inner, $request);
            $delay = $this->delayAfter($outcome, $attempt, $started);
            if ($delay === null) {
                return Settlement::unwrap($outcome);
            }

            $this->wait($delay);
        }

        // The last allowed attempt: its response or its failure is final.
        return $this->inner->sendRequest($request);
    }

    /**
     * @param array<array-key, RequestInterface> $requests
     *
     * @return array<array-key, ResponseInterface>
     *
     * @throws ClientExceptionInterface The first failure in key order, once every request has settled.
     */
    #[\Override]
    public function sendRequests(array $requests): array
    {
        return Settlement::responsesOrThrow($this->settleRequests($requests));
    }

    /**
     * @param array<array-key, RequestInterface> $requests
     *
     * @return array<array-key, ResponseInterface|ClientExceptionInterface>
     */
    #[\Override]
    public function settleRequests(array $requests): array
    {
        $started = hrtime(true);
        $outcomes = [];
        $pending = $requests;

        for ($attempt = 1; $pending !== []; $attempt++) {
            $settled = Settlement::through($this->inner, $pending);
            $retries = [];
            $wait = 0;
            foreach ($pending as $key => $request) {
                // The first wave fixes the batch's key order; a retry overwrites its slot in place.
                $outcome = $settled[$key] ?? Settlement::unsettled($request);
                $outcomes[$key] = $outcome;

                $delay = $attempt < $this->attemptsFor($request)
                    ? $this->delayAfter($outcome, $attempt, $started)
                    : null;
                if ($delay !== null) {
                    $retries[$key] = $request;
                    $wait = max($wait, $delay);
                }
            }

            if ($retries !== []) {
                $this->wait($wait);
            }

            $pending = $retries;
        }

        return $outcomes;
    }

    #[\Override]
    public function promise(RequestInterface $request): PromiseInterface
    {
        return Settlement::deferred($this, $request);
    }

    private function attemptsFor(RequestInterface $request): int
    {
        $retryable =
            $this->policy->retryNonIdempotent || in_array(strtoupper($request->getMethod()), self::IDEMPOTENT, true);

        return $retryable ? $this->policy->maxAttempts : 1;
    }

    /** The wait before `$outcome` is retried, or null when it is final. */
    private function delayAfter(
        ResponseInterface|ClientExceptionInterface $outcome,
        int $attempt,
        int|float $started,
    ): ?int {
        if ($outcome instanceof NetworkExceptionInterface) {
            $delay = $this->backoff($attempt);
        } elseif (
            $outcome instanceof ResponseInterface
            && in_array($outcome->getStatusCode(), RetryPolicy::RETRYABLE_STATUSES, true)
        ) {
            $delay = $this->retryAfterMs($outcome) ?? $this->backoff($attempt);
        } else {
            return null;
        }

        return $this->overruns($started, $delay) ? null : $delay;
    }

    /**
     * A full-jitter wait in [0, min(cap, base × 2^(attempt − 1))]. `$attempt` runs from 1 to 9 (it stays below
     * `maxAttempts`, at most 10), so the shift stays an `int`, where `2 **` is typed `int|float`.
     */
    private function backoff(int $attempt): int
    {
        $ceiling = min($this->policy->maxDelayMs, $this->policy->baseDelayMs * (1 << ($attempt - 1)));

        return mt_rand(0, $ceiling);
    }

    private function overruns(int|float $started, int $delayMs): bool
    {
        return (((hrtime(true) - $started) / 1_000_000) + $delayMs) > $this->policy->budgetMs;
    }

    private function wait(int $milliseconds): void
    {
        if ($this->sleep !== null) {
            ($this->sleep)($milliseconds);

            return;
        }

        if ($milliseconds < 1) {
            return;
        }

        usleep($milliseconds * 1000);
    }

    /**
     * The numeric `Retry-After` in milliseconds. The seconds are clamped to one past the budget before they are
     * converted, so a huge value is a wait the budget refuses rather than an integer overflow.
     */
    private function retryAfterMs(ResponseInterface $response): ?int
    {
        $value = $response->getHeaderLine('Retry-After');
        if ($value === '' || !ctype_digit($value)) {
            return null;
        }

        $ceiling = intdiv($this->policy->budgetMs, 1000) + 1;
        $digits = ltrim($value, '0');
        $seconds = strlen($digits) > strlen((string) $ceiling) ? $ceiling : min((int) $digits, $ceiling);

        return $seconds * 1000;
    }
}
