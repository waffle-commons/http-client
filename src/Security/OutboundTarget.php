<?php

declare(strict_types=1);

namespace Waffle\Commons\HttpClient\Security;

use Psr\Http\Message\RequestInterface;
use Waffle\Commons\HttpClient\Exception\RequestException;
use Waffle\Commons\Utils\Http\DefaultPort;

/**
 * The target of one outbound request, with its host in one canonical form.
 *
 * The SSRF guard's check, its DNS lookups, the `CURLOPT_RESOLVE` pin and the URL handed to cURL all read the
 * host from here, so they all name the same host whatever `UriInterface` the request carries. A registered
 * name is percent-decoded once, converted to ASCII (UTS #46, non-transitional) when it holds non-ASCII
 * characters, and lowercased; after that it must be a plain DNS name or a dotted-quad IPv4 address. A
 * bracketed host must be an IPv6 address, with an optional RFC 6874 zone. Any other host is refused.
 *
 * The URL is rebuilt from the URI's parts around that host: the user-info, path and query are
 * percent-encoded where they hold a character their component does not allow, and the fragment, which is
 * never sent, is dropped.
 *
 * @internal
 */
final readonly class OutboundTarget
{
    /** Characters that may not appear in a registered name once it is decoded. */
    private const string FORBIDDEN = '~[\x00-\x20\x7F%/\\\\?#@:\[\]]~';

    /** A host name as it is handed to cURL: lowercase ASCII letters, digits, `.`, `-` and `_`. */
    private const string NAME = '~^[a-z0-9._-]+$~D';

    /** A last label that reads as a number: cURL would take the whole host for an IPv4 address. */
    private const string NUMERIC_TAIL = '~(?:^|\.)(?:0x[0-9a-f]*|[0-9]+)\.?$~D';

    private const string NON_ASCII = '~[\x80-\xFF]~';

    private const string SCHEME = '~^[a-z][a-z0-9+.-]*$~D';

    private const string ZONE = '~^[A-Za-z0-9._\~-]+$~D';

    /** A stray `%`, or a character outside the user-info set (RFC 3986 §3.2.1). */
    private const string USER_INFO_ESCAPE = "~%(?![0-9A-Fa-f]{2})|[^A-Za-z0-9\\-._\\~!$&'()*+,;=:%]~";

    /** A stray `%`, or a character outside the path set (RFC 3986 §3.3). */
    private const string PATH_ESCAPE = "~%(?![0-9A-Fa-f]{2})|[^A-Za-z0-9\\-._\\~!$&'()*+,;=:@/%]~";

    /** A stray `%`, or a character outside the query set (RFC 3986 §3.4). */
    private const string QUERY_ESCAPE = "~%(?![0-9A-Fa-f]{2})|[^A-Za-z0-9\\-._\\~!$&'()*+,;=:@/?%]~";

    /**
     * @param string $host     The host as it appears in the URL and the pin (brackets kept for IPv6).
     * @param string $bareHost The host without brackets or zone: what the guard checks and allow-lists.
     * @param bool   $isLiteral Whether the host is an IP address (no DNS step).
     * @param int    $port     The port contacted (the scheme's default when the URI has none).
     * @param string $url      The URL handed to cURL.
     */
    private function __construct(
        public string $host,
        public string $bareHost,
        public bool $isLiteral,
        public int $port,
        public string $url,
    ) {}

    /**
     * @param bool|null $idn Whether non-ASCII names are converted (the default: when ext-intl is loaded).
     *
     * @throws RequestException When the scheme or the host cannot be handed to cURL as it is checked.
     */
    public static function of(RequestInterface $request, ?bool $idn = null): self
    {
        $uri = $request->getUri();

        $scheme = strtolower($uri->getScheme());
        if ($scheme !== '' && preg_match(self::SCHEME, $scheme) !== 1) {
            throw new RequestException($request, 'The request URI has an invalid scheme.');
        }

        [$host, $bareHost, $isLiteral] = self::host($request, $uri->getHost(), $idn ?? function_exists('idn_to_ascii'));

        $authority = $host;
        $userInfo = $uri->getUserInfo();
        if ($userInfo !== '') {
            $authority = self::escape(self::USER_INFO_ESCAPE, $userInfo) . '@' . $authority;
        }

        $port = $uri->getPort();
        if ($port !== null) {
            $authority .= ':' . $port;
        }

        $path = self::escape(self::PATH_ESCAPE, $uri->getPath());
        if ($path !== '' && !str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        $query = self::escape(self::QUERY_ESCAPE, $uri->getQuery());

        $url = ($scheme !== '' ? $scheme . ':' : '') . '//' . $authority . $path . ($query !== '' ? '?' . $query : '');

        return new self($host, $bareHost, $isLiteral, $port ?? self::defaultPort($scheme), $url);
    }

    /**
     * The port a URI without one contacts: 443 for `https`, 80 otherwise (the client speaks only http and
     * https, and a URI without a scheme goes out as http). The scheme is compared case-insensitively.
     */
    public static function defaultPort(string $scheme): int
    {
        return DefaultPort::web($scheme) ?? DefaultPort::HTTP;
    }

    /**
     * @return array{0: string, 1: string, 2: bool} The host, the bare host, and whether it is an IP address.
     *
     * @throws RequestException
     */
    private static function host(RequestInterface $request, string $host, bool $idn): array
    {
        if ($host === '') {
            return ['', '', false];
        }

        if (str_starts_with($host, '[') || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return self::ipv6($request, $host);
        }

        $name = rawurldecode($host);
        if (preg_match(self::FORBIDDEN, $name) === 1) {
            throw self::invalidHost($request);
        }

        if (preg_match(self::NON_ASCII, $name) === 1) {
            $ascii = $idn ? idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) : false;
            if ($ascii === false) {
                throw self::invalidHost($request);
            }

            $name = $ascii;
        }

        $name = strtolower($name);
        if (preg_match(self::NAME, $name) !== 1) {
            throw self::invalidHost($request);
        }

        $isLiteral = filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        if (!$isLiteral && preg_match(self::NUMERIC_TAIL, $name) === 1) {
            throw self::invalidHost($request);
        }

        return [$name, $name, $isLiteral];
    }

    /**
     * @return array{0: string, 1: string, 2: bool}
     *
     * @throws RequestException
     */
    private static function ipv6(RequestInterface $request, string $host): array
    {
        $inner = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;

        $zone = '';
        $separator = strpos($inner, '%25');
        if ($separator !== false) {
            $zone = substr($inner, $separator + 3);
            $inner = substr($inner, 0, $separator);
            if (preg_match(self::ZONE, $zone) !== 1) {
                throw self::invalidHost($request);
            }
        }

        $inner = strtolower($inner);
        if (filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            throw self::invalidHost($request);
        }

        return ['[' . $inner . ($zone !== '' ? '%25' . $zone : '') . ']', $inner, true];
    }

    private static function escape(string $pattern, string $value): string
    {
        return (string) preg_replace_callback(
            $pattern,
            static fn(array $match): string => rawurlencode($match[0] ?? ''),
            $value,
        );
    }

    private static function invalidHost(RequestInterface $request): RequestException
    {
        return new RequestException($request, 'The request URI has an invalid host.');
    }
}
