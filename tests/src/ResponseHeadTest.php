<?php

declare(strict_types=1);

namespace WaffleTests\Commons\HttpClient;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\HttpClient\ResponseHead;

#[CoversClass(ResponseHead::class)]
final class ResponseHeadTest extends AbstractTestCase
{
    public function testTheLastStatusLineStartsAFreshHeaderMap(): void
    {
        $statusLine = '';
        /** @var array<string, list<string>> $headers */
        $headers = [];

        foreach ([
            "HTTP/1.1 100 Continue\r\n",
            "X-Early: 1\r\n",
            "\r\n",
            "HTTP/1.1 201 Created\r\n",
            "Set-Cookie: a=1\r\n",
            "set-cookie:  b=2 \r\n",
            "not a header\r\n",
            "\r\n",
        ] as $line) {
            static::assertSame(strlen($line), ResponseHead::capture($line, $statusLine, $headers));
        }

        static::assertSame('HTTP/1.1 201 Created', $statusLine);
        static::assertSame(['set-cookie' => ['a=1', 'b=2']], $headers);
    }

    public function testTheResponseCarriesTheHeadAndTheRewoundBody(): void
    {
        $factory = new Psr17Factory();
        $body = $factory->createStream('payload');

        $response = ResponseHead::build($factory, 'HTTP/2 404 Not Found', ['x-a' => ['1', '2']], $body);

        static::assertSame(404, $response->getStatusCode());
        static::assertSame('Not Found', $response->getReasonPhrase());
        static::assertSame('2', $response->getProtocolVersion());
        static::assertSame(['1', '2'], $response->getHeader('x-a'));
        static::assertSame('payload', $response->getBody()->getContents());
    }

    public function testAStatusLineWithoutAProtocolDefaultsTo11(): void
    {
        $factory = new Psr17Factory();

        $response = ResponseHead::build($factory, 'garbage 200', [], $factory->createStream(''));

        static::assertSame('1.1', $response->getProtocolVersion());
        static::assertSame(200, $response->getStatusCode());
    }
}
