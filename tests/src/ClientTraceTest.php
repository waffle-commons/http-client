<?php

declare(strict_types=1);

namespace WaffleTests\Commons\HttpClient;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionParameter;
use SensitiveParameter;
use Waffle\Commons\HttpClient\Client;
use Waffle\Commons\HttpClient\Exception\SsrfException;
use Waffle\Commons\HttpClient\Security\SsrfGuard;
use WaffleTests\Commons\HttpClient\Double\LocalListener;
use WaffleTests\Commons\HttpClient\Double\RecordingTracer;

/**
 * S-A01-01, M-http-06: what leaves the process with a trace carries no credential.
 */
#[CoversClass(Client::class)]
final class ClientTraceTest extends AbstractTestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function targets(): iterable
    {
        yield 'credentials and a signed query' => [
            'https://key:secret@10.0.0.1/objects/7?X-Signature=abc&page=2',
            'https://10.0.0.1/objects/7?X-Signature=…&page=…',
        ];
        yield 'a port of its own' => ['http://10.0.0.1:8080/x', 'http://10.0.0.1:8080/x'];
        yield "the scheme's port, no path" => ['https://10.0.0.1:443', 'https://10.0.0.1/'];
    }

    #[DataProvider('targets')]
    public function testTheSpanRecordsTheTargetWithoutItsCredentials(string $uri, string $recorded): void
    {
        $factory = new Psr17Factory();
        $tracer = new RecordingTracer();
        $client = new Client($factory, $factory, new SsrfGuard(), $tracer);

        try {
            $client->sendRequest($factory->createRequest('GET', $uri));
            static::fail('The guard refuses a private address.');
        } catch (SsrfException) {
            static::assertSame(['http.request.method' => 'GET', 'url.full' => $recorded], $tracer->attributes);
        }

        static::assertSame(1, $tracer->ended);
        static::assertCount(1, $tracer->exceptions);
        static::assertStringNotContainsString('secret', implode($tracer->exceptions));
        static::assertStringNotContainsString('abc', implode($tracer->exceptions));
    }

    public function testACompletedTransferRecordsTheSameTargetAndItsStatus(): void
    {
        $listener = new LocalListener();
        $factory = new Psr17Factory();
        $tracer = new RecordingTracer();

        new Client($factory, $factory, ssrfGuard: null, tracer: $tracer)->sendRequest($factory->createRequest(
            'GET',
            "http://127.0.0.1:{$listener->port}/probe?token=t0k3n",
        ));

        static::assertStringStartsWith("GET /probe?token=t0k3n HTTP/1.1\r\n", $listener->received());
        static::assertSame(
            [
                'http.request.method' => 'GET',
                'url.full' => "http://127.0.0.1:{$listener->port}/probe?token=…",
                'http.response.status_code' => 200,
            ],
            $tracer->attributes,
        );
    }

    public function testAProxyUrlWithCredentialsStaysOutOfAStackTrace(): void
    {
        $marked = array_filter(
            new ReflectionMethod(Client::class, 'withProxy')->getParameters(),
            static fn(ReflectionParameter $parameter): bool => (
                $parameter->getAttributes(SensitiveParameter::class) !== []
            ),
        );

        static::assertCount(1, $marked);
    }
}
