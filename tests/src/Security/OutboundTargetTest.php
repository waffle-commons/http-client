<?php

declare(strict_types=1);

namespace WaffleTests\Commons\HttpClient\Security;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Waffle\Commons\HttpClient\Exception\RequestException;
use Waffle\Commons\HttpClient\Security\OutboundTarget;
use Waffle\Commons\HttpClient\Security\SsrfGuard;
use WaffleTests\Commons\HttpClient\Double\RawUri;

#[CoversClass(OutboundTarget::class)]
#[CoversClass(SsrfGuard::class)]
final class OutboundTargetTest extends TestCase
{
    /** @return iterable<string, array{RawUri, string, string, bool, int, string}> */
    public static function targets(): iterable
    {
        yield 'plain name' => [
            new RawUri('https', 'api.example.com', null, '/v1', 'a=1'),
            'api.example.com',
            'api.example.com',
            false,
            443,
            'https://api.example.com/v1?a=1',
        ];
        yield 'decoded and lowercased' => [
            new RawUri('HTTP', 'Api.%45xample.com', 8080, ''),
            'api.example.com',
            'api.example.com',
            false,
            8080,
            'http://api.example.com:8080',
        ];
        yield 'IDN' => [
            new RawUri('http', "b\u{00FC}cher.example"),
            'xn--bcher-kva.example',
            'xn--bcher-kva.example',
            false,
            80,
            'http://xn--bcher-kva.example/',
        ];
        yield 'IPv4' => [
            new RawUri('http', '93.184.216.34'),
            '93.184.216.34',
            '93.184.216.34',
            true,
            80,
            'http://93.184.216.34/',
        ];
        yield 'IPv6' => [
            new RawUri('http', '[2606:4700::1111]'),
            '[2606:4700::1111]',
            '2606:4700::1111',
            true,
            80,
            'http://[2606:4700::1111]/',
        ];
        yield 'IPv6, no brackets' => [
            new RawUri('http', '2606:4700::AB'),
            '[2606:4700::ab]',
            '2606:4700::ab',
            true,
            80,
            'http://[2606:4700::ab]/',
        ];
        yield 'IPv6 with zone' => [
            new RawUri('http', '[FE80::1%25Eth0]'),
            '[fe80::1%25Eth0]',
            'fe80::1',
            true,
            80,
            'http://[fe80::1%25Eth0]/',
        ];
        yield 'no host' => [new RawUri('file', '', null, '/etc/hosts'), '', '', false, 80, 'file:///etc/hosts'];
        yield 'no scheme' => [new RawUri('', 'a.example'), 'a.example', 'a.example', false, 80, '//a.example/'];
        yield 'parts encoded, fragment dropped' => [
            new RawUri('http', 'a.example', null, 'x y/%zz/%41', 'q=a b#c', 'u@v:p/w', 'frag'),
            'a.example',
            'a.example',
            false,
            80,
            'http://u%40v:p%2Fw@a.example/x%20y/%25zz/%41?q=a%20b%23c',
        ];
    }

    #[DataProvider('targets')]
    public function testTheTargetIsBuiltAroundTheCanonicalHost(
        RawUri $uri,
        string $host,
        string $bareHost,
        bool $isLiteral,
        int $port,
        string $url,
    ): void {
        $target = OutboundTarget::of(self::request($uri));

        static::assertSame($host, $target->host);
        static::assertSame($bareHost, $target->bareHost);
        static::assertSame($isLiteral, $target->isLiteral);
        static::assertSame($port, $target->port);
        static::assertSame($url, $target->url);
    }

    /** @return iterable<string, array{RawUri}> */
    public static function refused(): iterable
    {
        yield 'scheme' => [new RawUri('ht tp', 'a.example')];
        yield 'encoded colon' => [new RawUri('http', 'a%3a1.example')];
        yield 'encoded at' => [new RawUri('http', 'a%40b.example')];
        yield 'control byte' => [new RawUri('http', "a\tb.example")];
        yield 'not a DNS name' => [new RawUri('http', 'a!b.example')];
        yield 'invalid IDN' => [new RawUri('http', "\u{0378}.example")];
        yield 'octal IPv4' => [new RawUri('http', '0177.0.0.1')];
        yield 'trailing-dot IPv4' => [new RawUri('http', '127.0.0.1.')];
        yield 'bracketed name' => [new RawUri('http', '[a.example]')];
        yield 'open bracket' => [new RawUri('http', '[::1')];
        yield 'bad zone' => [new RawUri('http', '[fe80::1%25a/b]')];
    }

    #[DataProvider('refused')]
    public function testAHostWithoutACanonicalFormIsRefused(RawUri $uri): void
    {
        $request = self::request($uri);

        try {
            OutboundTarget::of($request);
            static::fail('The target must be refused.');
        } catch (RequestException $e) {
            static::assertSame($request, $e->getRequest());
        }
    }

    public function testTheDefaultPortFollowsTheScheme(): void
    {
        static::assertSame(443, OutboundTarget::defaultPort('https'));
        static::assertSame(443, OutboundTarget::defaultPort('HTTPS'));
        static::assertSame(80, OutboundTarget::defaultPort('http'));
        static::assertSame(80, OutboundTarget::defaultPort(''));
        // M-http-20: the client speaks only http and https, so any other scheme goes out on 80, not its own port.
        static::assertSame(80, OutboundTarget::defaultPort('ftp'));
    }

    public function testANonAsciiNameIsRefusedWithoutIdnSupport(): void
    {
        $this->expectException(RequestException::class);

        OutboundTarget::of(self::request(new RawUri('http', "b\u{00FC}cher.example")), false);
    }

    public function testTheGuardResolvesAndPinsTheCanonicalHost(): void
    {
        $resolver = new RecordingResolver(['api.example.com' => ['93.184.216.34']]);
        $request = self::request(new RawUri('https', 'API.%65xample.com'));

        static::assertSame(['api.example.com:443:93.184.216.34'], new SsrfGuard($resolver)->resolvePins($request));
        static::assertSame(['api.example.com'], $resolver->asked);
    }

    public function testTheGuardAllowListsTheCanonicalHost(): void
    {
        $resolver = new RecordingResolver();
        $request = self::request(new RawUri('http', 'legacy%2dbackend'));

        static::assertSame([], new SsrfGuard($resolver, ['legacy-backend'])->resolvePins($request));
        static::assertSame([], $resolver->asked);
    }

    private static function request(RawUri $uri): RequestInterface
    {
        return new Psr17Factory()
            ->createRequest('GET', 'http://placeholder.test/')
            ->withUri($uri);
    }
}
