<?php

declare(strict_types=1);

namespace WaffleTests\Commons\HttpClient\Security;

use Waffle\Commons\HttpClient\Security\HostResolverInterface;

/**
 * A resolver with fixed answers that records every name it is asked: a name outside the map resolves to
 * `$otherwise`.
 */
final class RecordingResolver implements HostResolverInterface
{
    /** @var list<string> */
    public private(set) array $asked = [];

    /**
     * @param array<string, list<string>> $answers
     * @param list<string>                $otherwise
     */
    public function __construct(
        private readonly array $answers = [],
        private readonly array $otherwise = [],
    ) {}

    #[\Override]
    public function resolve(string $host): array
    {
        $this->asked[] = $host;

        return $this->answers[$host] ?? $this->otherwise;
    }
}
