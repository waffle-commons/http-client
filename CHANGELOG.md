# Changelog — waffle-commons/http-client

All notable changes to this component are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Released in lockstep with the Waffle Commons umbrella tag.

## [Unreleased]

### Deprecated
- `Resilience\RetryingClient::MAX_BUDGET_MS`, the one-day budget ceiling, with the native `#[\Deprecated]` attribute: `RetryPolicy` caps a budget at `RetryPolicy::MAX_BUDGET_MS` (120 000 ms), so the client's own check could never fire and is gone. Use `RetryPolicy::MAX_BUDGET_MS`. Removed in 1.0.0-RC1 (D-112).

### Security
- S-B1-02 (MEDIUM, queue).
- S-B1-07 (LOW, queue).
- S-B1-08 (LOW, queue).
- S-A01-02.
- S-A01-03 (MEDIUM, http-client).
- S-A01-05 (MEDIUM, http-client).
- S-A06-03 (MEDIUM, http-client).
- S-A10-02 (LOW, http-client).
- S-A03-04 (LOW, http-client).
- Second audit, S-A01-01 (MEDIUM, http-client).
- Second audit, M-http-06 (LOW, http-client).
- Second audit, S-A03-01 (MEDIUM, skeleton).

### Fixed
- M-http-18: `Client` refuses a request whose method is not an RFC 9110 token with a `RequestException`, before any transfer, whatever PSR-7 library built the request.
- M-http-07: a request's cURL handle, and the request it carries, are freed when the call returns again, not at the next garbage collection; the persistent handle no longer keeps the previous request.

### Changed
- `Resilience\Settlement` is marked `@internal`: call `SettlingClientInterface::settleRequests()`, which the client and its decorators implement.
- The client span's `url.full` holds the scheme, host and port, and the target as the logs write it (utils' `LoggedRequestTarget`: the path and the query's names).
- **The 0.1.0-beta8 HTTP-client contracts (FRZ-01).** `Promise` keeps its rejection callbacks as `callable(ClientExceptionInterface): void`, the contract's type (D-111). A `RetryPolicy` now refuses a budget above 120 000 ms, a delay above 60 000 ms or more than 10 attempts, and a base delay above its cap or a cap above its budget, at construction (D-112): a policy built from configuration fails there, not in `RetryingClient`.
- Migration: the SSRF guard is on by default. Pass `ssrfGuard: null` to opt out, or an `SsrfGuard` with an allow-list for private upstreams.
- Migration: proxy settings from the environment are ignored. Use `Client::withProxy()`.
- Migration: only 502, 503 and 504 count as circuit-breaker failures. Use `CircuitBreakerClient::withFailureStatuses()` to widen the set, `withCircuitGroup()` to split a circuit.
- `CircuitBreakerClient::withCircuitGroup()` states that each group is a circuit of its own, with its own storage key and metric series: map requests to a small, fixed set of groups, never to a raw path or a value the client chooses. `CircuitOpenException` and `sendRequest()`'s `@throws` name the request's circuit, its origin's or its group's (GW-12, found by the EcoShield gateway's trial of circuit groups).
- **Breaking:** requires PHP `^8.5.14` (was `^8.5`), the security release of December 2026.
- CI: TruffleHog v3.100.1 (pinned with its `version:` input), igor-php 0.11.0 (pinned for every step of the igor job), Composer 2.11.2 and the Codecov CLI v11.3.2, each a fixed release.
- Development dependencies: PHPUnit 12.5.45, psalm 6.21.4, igor-php `^0.11.0` and mago `^1.61`. `phpunit.xml` drops `cacheResult`, the PHPUnit 12.5 default.
- `composer igor` runs `scripts/igor-pinned.sh`: igor-php 0.11.0, the release pinned there, kept in `vendor/` after its first download.
- `composer mago` runs `scripts/mago-pinned.sh`: Mago 1.61.0, the release pinned there, checked against its SHA-256 before it runs, kept in `vendor/` after its first download.
- M-http-17: `SystemHostResolver` uses utils' `ErrorCapture` to keep the AAAA lookup's warning quiet, instead of its own scoped error handler.
- M-http-20: `OutboundTarget::defaultPort()`, which the SSRF guard and the circuit breaker share, uses utils' `Http\DefaultPort` (443 for https, 80 for any other scheme, unchanged).
- `igor.json`: `Psr\` is back among the safe namespaces, which igor's own defaults include.
- M-http-05: `Client::CONNECT_TIMEOUT_MS` and `Client::TIMEOUT_MS`, which the client no longer reads, are `#[\Deprecated]`; use `TimeoutPolicy::DEFAULT_CONNECT_MS` and `TimeoutPolicy::DEFAULT_TOTAL_MS`.
- M-http-07: `Client` reads the response head and maps transfer failures through two internal classes, `ResponseHead` and `TransferErrors`, and every path configures its handle from one `Transfer`; behaviour is unchanged.
- M-http-20: the scheme-to-default-port rule lives in one place, which the SSRF pin and the circuit key share; the circuit key reads the scheme case-insensitively, as the transport does.
- A numeric IPv4 shorthand host (such as `127.1`) is refused as an outbound target, even without an SSRF guard, by the rule `waffle-commons/http` applies to a `Uri` (utils' `Http\NumericHost`).

## [0.1.0-beta7] — 2026-11

**Theme: outbound resilience — bounded timeouts, retries and a circuit breaker; one framing per request body.**

### Added
- **Outbound resilience (NET-02, NET-03, RFC-024).** `Client::withTimeouts(TimeoutPolicy)` — per-request timeouts as an immutable wither (defaults = the former ceilings; no infinite timeout can be expressed). `Resilience\RetryingClient` — bounded retries around any PSR-18 client: transport failures and 429/502/503/504, idempotent methods only unless opted in, exponential backoff with full jitter, numeric `Retry-After` honoured beyond the cap within the total budget. `Resilience\CircuitBreakerClient` — a breaker keyed by origin over the shared `CircuitStateStorageInterface`: an open circuit fails fast with `Exception\CircuitOpenException` (503, never retried), transport failures and 5xx count as failures, transitions are published as `CircuitStateChanged` events and metrics (`waffle_circuit_transitions_total`, `waffle_circuit_state`), and an unavailable storage behaves as closed with a warning and `waffle_circuit_storage_errors_total`. Compose as `RetryingClient(CircuitBreakerClient(Client))` so every attempt is checked and re-runs the SSRF guard.
- `Client::settleRequests()`, the contracts' `HttpClient\SettlingClientInterface` — the concurrent fan-out, settled: every request of the batch maps to its response or to the exception its transfer failed with, in the batch's key order, and nothing is thrown. A request the SSRF guard refuses settles as its `SsrfException` and is never sent, while the rest of the batch runs; a broken multi loop fails every transfer. It is the building block for the resilience decorators' concurrent path (RFC-024 §3.3), which needs every request's outcome; `sendRequests()` keeps its fail-fast behaviour.
- **The resilience decorators cover the concurrent path (RFC-024 §3.3).** `RetryingClient` and `CircuitBreakerClient` implement `SettlingClientInterface`. The breaker asks the shared storage about every request of a batch before any is sent, sends the admitted ones together and records each outcome; a refused request settles as its `CircuitOpenException` and is never sent. The retry policy retries a batch in waves: each request keeps its own attempts, backoff, `Retry-After` and budget, and the requests to retry go out together once the longest of their waits has passed. `sendRequests()` is the fail-fast view of the settled batch (the first failure in key order, thrown once every outcome is recorded), and `promise()` runs the decorator's whole `sendRequest()` when it is waited on. `Resilience\Settlement` holds the shared steps: an inner client that does not settle is sent one request at a time, a batch of one goes through `sendRequest()` to keep the persistent connection warm, and a request a settling client returns no outcome for settles as a `RequestException`.

### Changed
- **An unresolvable host is a `NetworkException` (cURL code 6), no longer an `SsrfException`.** The SSRF guard resolves every host it vets, so a DNS outage of a public upstream surfaced as a refusal: the retry policy did not retry it and the circuit breaker did not count it, while the same outage of an allow-listed host (resolved by cURL) did both. Nothing is sent either way; `SsrfException` keeps the refusals (no host, a non-public address).

### Fixed
- **One framing per request body (RFC 9112 §6.1).** A body whose stream cannot report its size — `php://input` in a FrankenPHP worker — went out `Transfer-Encoding: chunked` while the caller's own `Content-Length` went out too: two framings in one request, the shape request smuggling relies on, which nginx refuses with 400. Through the EcoShield gateway every proxied POST and PUT failed this way, on beta6 as on beta7 (`[GATE-02]`). The body length is now the stream's size, else the request's single well-formed `Content-Length`, else unknown (chunked); when the client uploads the body, libcurl writes the framing and the caller's `Content-Length` and `Transfer-Encoding` are left out. A request that sends no body keeps its headers. The rules live in the internal `RequestFraming`; a test fails against the previous client.
- **Transport failures are `NetworkException`s again, on every path.** PHP copies a multi-driven handle's cURL result into the handle only when its completion message is read, and since 0.1.0-beta5 the client never read it: `curl_errno()` answered 0, so a DNS failure, a refused connection, a timeout or a TLS failure surfaced as `RequestException` "No HTTP status line received". The retry policy never retried them and the circuit breaker never counted them. The drive loop now drains the completion messages; a test drives the real transport to a refused port on the single, batch and promise paths.

### Dependencies
- `psr/log` is a direct requirement.

## [0.1.0-beta6] — 2026-09

**Theme: documentation.**

### Documentation
- The README now links into the central Diátaxis documentation tree (DOC-02).

## [0.1.0-beta5] — 2026-07-08

**Theme: distributed tracing & concurrent fan-out.**

### Added
- W3C trace-context propagation on every outbound request (OBS-01): `sendRequest()` now opens a `CLIENT` span and injects the active context's `traceparent`/`tracestate` headers via the injected `TextMapPropagatorInterface`, so a distributed trace continues across the service boundary. The defaults are a `NullTracer` + `NullTextMapPropagator`, so the feature is inert unless a real telemetry SDK is wired in — core never depends on one.
- Concurrent fan-out (ASYNC-02). `Client` now implements `ConcurrentClientInterface`:
  - `sendRequests(array $requests)` allocates one dedicated easy handle per request, registers them all on a single multi handle and drives one shared `curl_multi_exec()` loop, so a batch settles in roughly the wall-clock of its slowest request. Input array keys are preserved 1:1 in the result, and every per-request handle is detached and freed in a `finally` — no resident cross-request state. Fail-fast: the first failure (transport, protocol, or SSRF refusal) throws rather than returning partial results (ASYNC02-01).
  - `promise(RequestInterface $request)` returns a non-blocking `PromiseInterface` over a single in-flight request; the transfer is driven only on `wait()`, which settles once, caches the outcome and fires `then`/`catch` callbacks. A worker-safe, transient `Promise` (marked `#[WorkerSafe]`) frees its per-promise handles on settle, or from its destructor if never waited on, so an abandoned promise cannot leak handles across requests (ASYNC02-04).
- `Transfer` value holder bundling a per-request easy handle with the streamed response body, status line, and header buffers libcurl fills for the concurrent/promise paths.
- `curl_multi_select()` back-off: a fixed `usleep()` when the select returns `-1` (no file descriptors to wait on) prevents the drive loop from busy-spinning a CPU (ASYNC02-05).

### Changed
- The single-request drive loop now reads each transfer's terminal result straight off the easy handle via `curl_errno()` instead of draining the message queue with `curl_multi_info_read()`, removing the last `mixed`-typed by-ref out-param from the hot path (POLICY-05).
- `applyRequest()` / `applyRequestBody()` now take the target `CurlHandle` as an explicit parameter so the persistent handle and the per-request fan-out handles share one configuration path.
- `cyclomatic-complexity` lint re-enabled at a `threshold = 50` ratchet; `IgorPhp\IgorBundle\Attribute\**` permitted in the production guard perimeter as inert dev-only worker-safety metadata.

## [0.1.0-beta4] — 2026-06-13

**Theme: SSRF protection on by default.**

### Added
- `SsrfGuard` is now **default-on**: every outbound request runs resolve → validate (reject private/loopback/reserved CIDRs) → pin (`CURLOPT_RESOLVE`), closing the DNS-rebind TOCTOU window; automatic redirect-following is disabled (SEC-02).
- IPv6/AAAA host resolution in `SystemHostResolver`, plus an internal-host allowlist (exact host or CIDR) so explicitly-trusted private backends still resolve.

### Changed
- Worker-safety migration to igor-php 0.7 (`#[WorkerSafe]`).

## [0.1.0-beta3] — 2026-06-07

**Theme: identity federation & stateless persistence (ecosystem wave).**

### Changed
- Lockstep version bump; `composer.lock` refreshed with the beta-3 dependency wave.

## [0.1.0-beta2.1] — 2026-05-30

### Changed
- Lockstep re-tag of `0.1.0-beta2` (umbrella housekeeping patch) — no source changes in this component.

## [0.1.0-beta2] — 2026-05-29

### Changed
- Lockstep version bump only. No behavioural changes since `0.1.0-beta1`.
- `composer.lock` refreshed to align with the ecosystem-wide dependency wave.

## [0.1.0-beta1]

See the umbrella [CHANGELOG](../CHANGELOG.md#010-beta1) for the full Beta-1 narrative — first release of this component: PSR-18 client for outbound proxying with non-blocking `curl_multi` transfer, bidirectional 8 KiB streaming (`CURLOPT_READFUNCTION` / `CURLOPT_WRITEFUNCTION`), SEC-03 SSRF protocol allowlist (`CURLOPT_PROTOCOLS = CURLPROTO_HTTP | CURLPROTO_HTTPS`), hardcoded 1s/10s timeouts.
