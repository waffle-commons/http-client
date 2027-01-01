<?php

declare(strict_types=1);

namespace Waffle\Commons\HttpClient;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * How {@see Client} reads a response head: the header lines libcurl hands over one at a time, then the
 * PSR-7 response built from the final status line, the collected headers and the streamed body.
 *
 * A status line resets the headers, so only the last response of the exchange (after a `100 Continue`, say)
 * is kept. Header names are lowercased; a line without a colon is ignored.
 *
 * Stateless: functions of their arguments; the capture buffers belong to the caller's transfer.
 *
 * @internal
 */
final class ResponseHead
{
    /**
     * Take one header line from libcurl's header callback into `$statusLine` and `$headers`.
     *
     * @param array<string, list<string>> $headers
     *
     * @return int The bytes consumed: the whole line, as libcurl expects.
     */
    public static function capture(string $line, string &$statusLine, array &$headers): int
    {
        $length = strlen($line);
        $trimmed = rtrim($line, "\r\n");

        if ($trimmed === '') {
            return $length;
        }

        if (str_starts_with($trimmed, 'HTTP/')) {
            $statusLine = $trimmed;
            $headers = [];
            return $length;
        }

        $colon = strpos($trimmed, ':');
        if ($colon === false) {
            return $length;
        }

        $name = strtolower(mb_trim(substr($trimmed, 0, $colon)));
        $value = mb_trim(substr($trimmed, $colon + 1));

        $headers[$name] ??= [];
        $headers[$name][] = $value;

        return $length;
    }

    /**
     * The response for a captured head, its body rewound.
     *
     * @param array<string, list<string>> $headers
     */
    public static function build(
        ResponseFactoryInterface $responseFactory,
        string $statusLine,
        array $headers,
        StreamInterface $body,
    ): ResponseInterface {
        [$protocolVersion, $statusCode, $reason] = self::parseStatusLine($statusLine);

        $response = $responseFactory->createResponse($statusCode, $reason)->withProtocolVersion($protocolVersion);

        foreach ($headers as $name => $values) {
            foreach ($values as $value) {
                $response = $response->withAddedHeader($name, $value);
            }
        }

        $body->rewind();

        return $response->withBody($body);
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    private static function parseStatusLine(string $line): array
    {
        $parts = explode(' ', $line, 3);
        $protocol = $parts[0];
        $version = str_starts_with($protocol, 'HTTP/') ? substr($protocol, 5) : '1.1';
        $code = (int) ($parts[1] ?? 0);
        $reason = $parts[2] ?? '';

        return [$version, $code, $reason];
    }
}
