<?php

declare(strict_types=1);

namespace Waffle\Commons\HttpClient\Security;

use Psr\Http\Message\RequestInterface;
use Waffle\Commons\HttpClient\Exception\NetworkException;
use Waffle\Commons\HttpClient\Exception\RequestException;
use Waffle\Commons\HttpClient\Exception\SsrfException;
use Waffle\Commons\Utils\Assert;

/**
 * Server-Side Request Forgery guard (SEC-02).
 *
 * For every outbound request the guard resolves the target host, asserts that
 * EVERY resolved address is publicly routable (no loopback / RFC 1918 / RFC
 * 4193 / link-local / CGNAT / multicast / reserved range — see
 * {@see Assert::isPublicIp()}), and returns `CURLOPT_RESOLVE` pinning entries
 * so the transport reuses the exact vetted IPs.
 *
 * Pinning closes the TOCTOU / DNS-rebinding window: validating an address and
 * then letting cURL resolve again could connect to a different (internal) IP
 * on the second lookup. Pre-populating cURL's DNS cache guarantees the
 * connection targets the address we validated — and no other. If ANY resolved
 * address is non-public the whole request is refused (fail-closed), defeating
 * a rebinding record that mixes a public and a private answer.
 *
 * Because the guard is meant to be wired on by DEFAULT, an explicit allow-list
 * lets an application keep talking to known internal hosts (a legacy backend, a
 * sidecar) without dropping the protection for everything else. An entry matches
 * either by exact host name (case-insensitive) or, for a literal-IP target, by a
 * CIDR range; a match bypasses the public-IP assertion and the pinning step,
 * deferring to cURL's normal resolution for that one trusted host.
 *
 * Stateless across requests (FrankenPHP rule): the resolver and allow-list are
 * injected and the guard holds no per-request state.
 */
final readonly class SsrfGuard
{
    /**
     * @param list<string> $allowedHosts Trusted internal targets exempt from the
     *        public-IP assertion: exact host names and/or CIDR ranges (e.g.
     *        `['legacy-backend', '10.0.0.0/8']`). Empty keeps the guard strict.
     */
    public function __construct(
        private HostResolverInterface $resolver = new SystemHostResolver(),
        private array $allowedHosts = [],
    ) {}

    /**
     * The host is read in its canonical form ({@see OutboundTarget}): the name checked, the name resolved and
     * the name pinned are the one the client hands to cURL. Pass the target the client builds its URL from;
     * without one, the guard builds it from the request.
     *
     * @return list<string> `CURLOPT_RESOLVE` entries (`host:port:ip[,ip...]`).
     *         Empty for a literal-IP host — there is no DNS step to pin and the
     *         literal has already been validated.
     *
     * @throws SsrfException When the host is missing or resolves to a non-public
     *         address: a refusal.
     * @throws RequestException When the host has no canonical form.
     * @throws NetworkException When the host does not resolve: a transport
     *         failure, as cURL reports it for a host it resolves itself, so the
     *         retry policy retries it and the circuit breaker counts it.
     */
    public function resolvePins(RequestInterface $request, ?OutboundTarget $target = null): array
    {
        if ($request->getUri()->getHost() === '') {
            throw new SsrfException($request, 'Refusing an outbound request with no host.');
        }

        $target ??= OutboundTarget::of($request);
        $host = $target->host;

        if ($this->isAllowlisted($target->bareHost, $target->isLiteral)) {
            return [];
        }

        $addresses = $target->isLiteral ? [$target->bareHost] : $this->resolver->resolve($host);
        if ($addresses === []) {
            // Nothing to vet and nothing is sent: an outage of the name, not a refusal.
            throw new NetworkException(
                $request,
                sprintf('Host "%s" could not be resolved.', $host),
                CURLE_COULDNT_RESOLVE_HOST,
            );
        }

        foreach ($addresses as $address) {
            if (!Assert::isPublicIp($address)) {
                throw new SsrfException($request, sprintf(
                    'Host "%s" resolves to the non-public address %s; refusing (SSRF).',
                    $host,
                    $address,
                ));
            }
        }

        if ($target->isLiteral) {
            return [];
        }

        return [sprintf('%s:%d:%s', $host, $target->port, implode(',', $addresses))];
    }

    /**
     * Whether the target is an explicitly trusted internal host exempt from the
     * public-IP assertion (exact host-name match, or a literal IP inside a
     * configured CIDR range).
     */
    private function isAllowlisted(string $bareHost, bool $isLiteral): bool
    {
        foreach ($this->allowedHosts as $entry) {
            if (strcasecmp($bareHost, $entry) === 0) {
                return true;
            }

            if ($isLiteral && str_contains($entry, '/') && Assert::ipInCidr($bareHost, $entry)) {
                return true;
            }
        }

        return false;
    }
}
