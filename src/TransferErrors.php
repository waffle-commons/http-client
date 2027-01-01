<?php

declare(strict_types=1);

namespace Waffle\Commons\HttpClient;

use Psr\Http\Message\RequestInterface;
use Waffle\Commons\HttpClient\Exception\HttpClientException;
use Waffle\Commons\HttpClient\Exception\NetworkException;
use Waffle\Commons\HttpClient\Exception\RequestException;

/**
 * How {@see Client} maps a failed transfer to a PSR-18 exception: a transport failure (DNS, connect or read
 * timeout, TLS, reset) is a {@see NetworkException}, which the retry policy retries and the circuit breaker
 * counts; any other cURL failure is a {@see RequestException}.
 *
 * Stateless: functions of their arguments.
 *
 * @internal
 */
final class TransferErrors
{
    /** The cURL codes that mean the transport failed, not the request. */
    private const array NETWORK_ERRNOS = [
        CURLE_COULDNT_RESOLVE_PROXY,
        CURLE_COULDNT_RESOLVE_HOST,
        CURLE_COULDNT_CONNECT,
        CURLE_OPERATION_TIMEOUTED,
        CURLE_SSL_CONNECT_ERROR,
        CURLE_GOT_NOTHING,
        CURLE_SEND_ERROR,
        CURLE_RECV_ERROR,
        CURLE_PARTIAL_FILE,
    ];

    /** The exception for a transfer that ended with cURL code `$errno`. */
    public static function ofCurl(RequestInterface $request, int $errno, string $message): HttpClientException
    {
        $description = $message !== '' ? $message : 'cURL error #' . $errno;

        if (in_array($errno, self::NETWORK_ERRNOS, true)) {
            return new NetworkException($request, $description, $errno);
        }

        return new RequestException($request, $description, $errno);
    }

    /**
     * The exception for a non-OK `curl_multi_exec()` terminal status. A `CURLM_*` code means the multi loop
     * itself broke down (out of memory, bad handle, internal error): there is no usable per-handle result,
     * so every transfer of the batch fails as a {@see NetworkException} rather than being read as if it had
     * completed (ASYNC02-01).
     */
    public static function ofMulti(RequestInterface $request, int $status): NetworkException
    {
        $message = curl_multi_strerror($status) ?? 'cURL multi handle failure #' . $status;

        return new NetworkException($request, $message, CURLE_RECV_ERROR);
    }
}
