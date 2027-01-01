<?php

declare(strict_types=1);

namespace WaffleTests\Commons\HttpClient\Double;

use Throwable;
use Waffle\Commons\Contracts\Telemetry\Enum\SpanKind;
use Waffle\Commons\Contracts\Telemetry\Enum\SpanStatus;
use Waffle\Commons\Contracts\Telemetry\NullTracer;
use Waffle\Commons\Contracts\Telemetry\SpanContextInterface;
use Waffle\Commons\Contracts\Telemetry\SpanInterface;
use Waffle\Commons\Contracts\Telemetry\TracerInterface;

/**
 * A tracer that is its own, only span: it keeps what an exporter would send away.
 */
final class RecordingTracer implements TracerInterface, SpanInterface
{
    /** @var array<string, string|int|float|bool> */
    public private(set) array $attributes = [];

    /** @var list<string> */
    public private(set) array $exceptions = [];

    public private(set) int $ended = 0;

    #[\Override]
    public function startSpan(
        string $name,
        SpanKind $kind = SpanKind::Internal,
        ?SpanContextInterface $parent = null,
    ): SpanInterface {
        return $this;
    }

    #[\Override]
    public function currentContext(): ?SpanContextInterface
    {
        return null;
    }

    #[\Override]
    public function setAttribute(string $key, string|int|float|bool $value): void
    {
        $this->attributes[$key] = $value;
    }

    #[\Override]
    public function recordException(Throwable $exception): void
    {
        $this->exceptions[] = $exception->getMessage();
    }

    #[\Override]
    public function setStatus(SpanStatus $status): void {}

    #[\Override]
    public function context(): SpanContextInterface
    {
        return new NullTracer()
            ->startSpan('none')
            ->context();
    }

    #[\Override]
    public function end(): void
    {
        $this->ended++;
    }
}
