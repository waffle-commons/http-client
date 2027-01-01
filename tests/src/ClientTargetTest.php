<?php

declare(strict_types=1);

namespace WaffleTests\Commons\HttpClient;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Waffle\Commons\HttpClient\Client;
use Waffle\Commons\HttpClient\Exception\RequestException;
use Waffle\Commons\HttpClient\Exception\SsrfException;
use Waffle\Commons\HttpClient\Security\OutboundTarget;
use Waffle\Commons\HttpClient\Security\SsrfGuard;
use WaffleTests\Commons\HttpClient\Double\LocalListener;
use WaffleTests\Commons\HttpClient\Double\RawUri;
use WaffleTests\Commons\HttpClient\Security\RecordingResolver;

/**
 * The real transport against a listener on 127.0.0.1, with requests whose URI comes from a library that
 * stores its parts as given: the host the guard checks is the host cURL is told to contact.
 */
#[CoversClass(Client::class)]
#[CoversClass(OutboundTarget::class)]
#[CoversClass(SsrfGuard::class)]
final class ClientTargetTest extends AbstractTestCase
{
    private ?LocalListener $listener = null;

    #[\Override]
    protected function tearDown(): void
    {
        $this->listener?->stop();
        $this->listener = null;
    }

    /** @return iterable<string, array{string}> */
    public static function equivalentHosts(): iterable
    {
        yield 'percent-encoded' => ['%6cocalhost'];
        yield 'upper case' => ['LocalHost'];
        yield 'non-ASCII' => ["\u{24DB}ocalhost"];
    }

    #[DataProvider('equivalentHosts')]
    public function testTheHostIsSentInItsCanonicalForm(string $host): void
    {
        $listener = new LocalListener();

        $response = self::client()->sendRequest(self::request($host, $listener->port));
        $head = $listener->received();

        static::assertSame(200, $response->getStatusCode());
        static::assertStringStartsWith("GET /probe HTTP/1.1\r\n", $head);
        static::assertStringContainsString("\r\nHost: localhost:{$listener->port}\r\n", $head);
    }

    /** @return iterable<string, array{string}> */
    public static function guardedHosts(): iterable
    {
        yield 'percent-encoded name' => ['%6cocalhost'];
        yield 'non-ASCII name' => ["\u{24DB}ocalhost"];
        yield 'percent-encoded address' => ['%31%32%37.0.0.1'];
        yield 'full-width address' => ["\u{FF11}\u{FF12}\u{FF17}.\u{FF10}.\u{FF10}.\u{FF11}"];
    }

    #[DataProvider('guardedHosts')]
    public function testTheGuardChecksTheHostThatWouldBeContacted(string $host): void
    {
        $this->listener = new LocalListener();
        $resolver = new RecordingResolver(['localhost' => ['127.0.0.1']], ['93.184.216.34']);
        $factory = new Psr17Factory();
        $client = new Client($factory, $factory, new SsrfGuard($resolver));

        try {
            $client->sendRequest(self::request($host, $this->listener->port));
            static::fail('The request must be refused.');
        } catch (SsrfException) {
            static::assertContains($resolver->asked, [[], ['localhost']]);
        }
    }

    public function testAClientBuiltWithoutAGuardRefusesALoopbackTarget(): void
    {
        $listener = new LocalListener();
        $factory = new Psr17Factory();
        $client = new Client($factory, $factory);

        try {
            $client->sendRequest(self::request('127.0.0.1', $listener->port));
            static::fail('The loopback target must be refused.');
        } catch (SsrfException) {
            $outcomes = $client->settleRequests(['loopback' => self::request('127.0.0.1', $listener->port)]);
            static::assertInstanceOf(SsrfException::class, $outcomes['loopback'] ?? null);
        } finally {
            $listener->stop();
        }
    }

    public function testANullGuardIsTheExplicitOptOut(): void
    {
        $listener = new LocalListener();
        $factory = new Psr17Factory();

        $response = new Client($factory, $factory, ssrfGuard: null)->sendRequest(self::request(
            '127.0.0.1',
            $listener->port,
        ));

        static::assertSame(200, $response->getStatusCode());
        static::assertStringStartsWith("GET /probe HTTP/1.1\r\n", $listener->received());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidHosts(): iterable
    {
        yield 'encoded slash' => ['a%2fb.test'];
        yield 'encoded NUL' => ['a%00b.test'];
        yield 'encoded percent' => ['a%2541.test'];
        yield 'space' => ['a b.test'];
        yield 'mapped to a slash' => ["a\u{2100}b.test"];
        yield 'short IPv4' => ['127.1'];
        yield 'integer IPv4' => ['2130706433'];
        yield 'hex IPv4' => ['0x7f.0.0.1'];
    }

    #[DataProvider('invalidHosts')]
    public function testAHostThatIsNotAPlainNameIsRefusedBeforeTheTransfer(string $host): void
    {
        $this->listener = new LocalListener();

        $this->expectException(RequestException::class);

        self::client()->sendRequest(self::request($host, $this->listener->port));
    }

    public function testABatchRefusesTheSameHostsAndSendsTheRest(): void
    {
        $listener = new LocalListener();

        $outcomes = self::client()
            ->settleRequests([
                'bad' => self::request('a%2fb.test', $listener->port),
                'good' => self::request('%6cocalhost', $listener->port),
            ]);

        static::assertInstanceOf(RequestException::class, $outcomes['bad'] ?? null);
        static::assertStringContainsString("\r\nHost: localhost:{$listener->port}\r\n", $listener->received());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidMethods(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['GET /other'];
        yield 'line break' => ["GET\r\nX-Extra: 1"];
        yield 'separator' => ['GE(T)'];
    }

    #[DataProvider('invalidMethods')]
    public function testAMethodThatIsNotATokenIsRefusedBeforeTheTransfer(string $method): void
    {
        $listener = new LocalListener();
        $request = self::request('localhost', $listener->port)->withMethod($method);

        try {
            self::client()->sendRequest($request);
            static::fail('The method must be refused.');
        } catch (RequestException $e) {
            static::assertSame($request, $e->getRequest());
        } finally {
            $listener->stop();
        }
    }

    public function testAMethodTokenIsSentAsGiven(): void
    {
        $listener = new LocalListener();

        self::client()->sendRequest(self::request('localhost', $listener->port)->withMethod('PURGE'));

        static::assertStringStartsWith("PURGE /probe HTTP/1.1\r\n", $listener->received());
    }

    private static function client(): Client
    {
        $factory = new Psr17Factory();

        return new Client($factory, $factory, ssrfGuard: null);
    }

    private static function request(string $host, int $port): RequestInterface
    {
        return new Psr17Factory()
            ->createRequest('GET', 'http://placeholder.test/')
            ->withUri(new RawUri('http', $host, $port, '/probe'))
            ->withoutHeader('Host');
    }
}
