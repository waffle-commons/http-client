<?php

declare(strict_types=1);

namespace WaffleTests\Commons\HttpClient;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\HttpClient\Exception\NetworkException;
use Waffle\Commons\HttpClient\Exception\RequestException;
use Waffle\Commons\HttpClient\TransferErrors;

#[CoversClass(TransferErrors::class)]
final class TransferErrorsTest extends AbstractTestCase
{
    public function testATransportCodeIsANetworkFailure(): void
    {
        $request = new Psr17Factory()->createRequest('GET', 'https://example.com/');

        $error = TransferErrors::ofCurl($request, CURLE_OPERATION_TIMEOUTED, 'Timed out');

        static::assertInstanceOf(NetworkException::class, $error);
        static::assertSame(CURLE_OPERATION_TIMEOUTED, $error->getCode());
        static::assertSame('Timed out', $error->getMessage());
        static::assertSame($request, $error->getRequest());
    }

    public function testAnyOtherCodeIsARequestFailureNamedByItsCode(): void
    {
        $request = new Psr17Factory()->createRequest('GET', 'https://example.com/');

        $error = TransferErrors::ofCurl($request, CURLE_URL_MALFORMAT, '');

        static::assertInstanceOf(RequestException::class, $error);
        static::assertSame('cURL error #' . CURLE_URL_MALFORMAT, $error->getMessage());
    }

    public function testABrokenMultiLoopIsANetworkFailure(): void
    {
        $request = new Psr17Factory()->createRequest('GET', 'https://example.com/');

        $error = TransferErrors::ofMulti($request, CURLM_OUT_OF_MEMORY);

        static::assertSame(CURLE_RECV_ERROR, $error->getCode());
        static::assertNotSame('', $error->getMessage());
    }
}
