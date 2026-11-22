<?php

declare(strict_types=1);

namespace WaffleTests\Commons\HttpClient;

use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\RequestInterface;
use Waffle\Commons\HttpClient\Client;
use Waffle\Commons\HttpClient\ResponseHead;
use Waffle\Commons\HttpClient\Transfer;
use WaffleTests\Commons\HttpClient\Double\LocalListener;
use WeakReference;

/**
 * No transfer outlives its call: the per-request handles, and what they hold (the request, the capture
 * buffers), are freed when the call returns, without the cycle collector. A resident worker must not keep
 * a request alive until the next garbage collection, nor until the next call on the persistent handle.
 */
#[CoversClass(Client::class)]
#[CoversClass(Transfer::class)]
#[CoversClass(ResponseHead::class)]
final class ClientLifetimeTest extends AbstractTestCase
{
    public function testABatchLeavesNoTransferBehind(): void
    {
        self::assertReleased(static fn(Client $client, RequestInterface $request) => $client->sendRequests([
            'a' => $request,
        ]));
    }

    public function testASettledBatchLeavesNoTransferBehind(): void
    {
        self::assertReleased(static fn(Client $client, RequestInterface $request) => $client->settleRequests([
            'a' => $request,
        ]));
    }

    public function testAWaitedPromiseLeavesNoTransferBehind(): void
    {
        self::assertReleased(
            static fn(Client $client, RequestInterface $request) => $client->promise($request)->wait(),
        );
    }

    public function testThePersistentHandleDoesNotKeepThePreviousRequest(): void
    {
        self::assertReleased(static fn(Client $client, RequestInterface $request) => $client->sendRequest($request));
    }

    /**
     * Send one request to a local listener with the cycle collector off, then drop it: nothing may still
     * reference it while the client itself stays alive.
     *
     * @param Closure(Client, RequestInterface): (object|array<array-key, object>) $send
     */
    private static function assertReleased(Closure $send): void
    {
        $factory = new Psr17Factory();
        $client = new Client($factory, $factory, ssrfGuard: null);
        $listener = new LocalListener();

        $wasEnabled = gc_enabled();
        gc_disable();
        try {
            $request = $factory->createRequest('GET', 'http://127.0.0.1:' . $listener->port . '/');
            $reference = WeakReference::create($request);

            $send($client, $request);
            unset($request);

            static::assertNull($reference->get(), 'The request outlived the call.');
        } finally {
            if ($wasEnabled) {
                gc_enable();
            }
            $listener->received();
        }

        // The client is still alive here: what it keeps is not the request.
        static::assertInstanceOf(Client::class, $client);
    }
}
